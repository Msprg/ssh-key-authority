<?php
##
## Read-only diagnostics for an SSH Key Authority installation.
##
## Usage:
##   php scripts/collect_diagnostics.php [--probe] [/path/to/ska] > ska-diag.txt
##   docker exec -i <container> php -- --probe /srv/keys < scripts/collect_diagnostics.php > ska-diag.txt
##
## The script stands alone (it does not load the application, so it also runs against older releases).
## It only runs SELECT statements and reads files; nothing is written, synced or changed.
## It never prints passwords, the LDAP section of the configuration, private keys or public key material
## (host keys are shown as key type plus a short hash, which is enough to see which servers share one).
##
## --probe  additionally tries a plain TCP connection (3 s timeout, no SSH login) from this machine to
##          every managed server that is not "sync success", to tell an unreachable host from an SKA problem.
##

error_reporting(E_ALL);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$probe = false;
$base = null;
foreach(array_slice($argv, 1) as $arg) {
	if($arg === '--probe') $probe = true;
	elseif($arg !== '-' && $arg !== '--') $base = $arg;
}
if($base === null) $base = is_file(__DIR__.'/../core.php') ? dirname(__DIR__) : getcwd();
$base = rtrim($base, '/');

function section($title) {
	echo "\n\n===== {$title} =====\n";
}

function sh($cmd) {
	echo "\$ {$cmd}\n";
	$out = @shell_exec($cmd.' 2>&1');
	echo ($out === null || $out === false || $out === '') ? "(no output)\n" : rtrim($out)."\n";
}

function table(array $rows) {
	if(!$rows) { echo "(no rows)\n"; return; }
	$cols = array_keys($rows[0]);
	echo implode("\t", $cols)."\n";
	foreach($rows as $row) {
		echo implode("\t", array_map(function($v) {
			if($v === null) return 'NULL';
			return str_replace(array("\t", "\r", "\n"), array(' ', '', '\n'), (string)$v);
		}, $row))."\n";
	}
}

function query($db, $title, $sql) {
	echo "\n--- {$title}\n";
	try {
		$result = $db->query($sql);
		$rows = $result->fetch_all(MYSQLI_ASSOC);
		table($rows);
		return $rows;
	} catch(Throwable $e) {
		echo "QUERY FAILED: ".$e->getMessage()."\n";
		return array();
	}
}

function host_key_id($key) {
	if($key === null || $key === '') return '';
	$parts = preg_split('/\s+/', trim($key));
	return $parts[0].':'.substr(hash('sha256', trim($key)), 0, 12).(count($parts) > 1 ? '' : ':odd-format');
}

echo "SKA diagnostics, collected ".gmdate('Y-m-d H:i:s')." UTC\n";
echo "Installation: {$base}\n";

section('Environment');
echo 'PHP '.PHP_VERSION.' ('.PHP_SAPI.'), user '.(function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? posix_geteuid()) : get_current_user()).', host '.gethostname()."\n";
echo 'Extensions of interest: ';
foreach(array('mysqli', 'ldap', 'ssh2', 'pcntl', 'posix', 'mbstring', 'intl') as $ext) echo $ext.'='.(extension_loaded($ext) ? 'yes' : 'NO').' ';
echo "\n";
echo 'date.timezone='.ini_get('date.timezone').' memory_limit='.ini_get('memory_limit').' default_socket_timeout='.ini_get('default_socket_timeout')."\n";
echo 'In a container: '.((is_file('/.dockerenv') || is_file('/run/.containerenv')) ? 'yes' : 'no')."\n";
sh('cat '.escapeshellarg($base.'/VERSION'));
sh('cd '.escapeshellarg($base).' && git describe --tags --always --dirty');
sh('ssh -V');
sh('timeout --version | head -1');
sh('uname -a');
sh('uptime');
sh('df -h '.escapeshellarg($base).' /tmp /var/log | cat');

section('Processes');
sh("ps -eo pid,ppid,user,lstart,etime,args | grep -E 'syncd|sync\\.php|supervise_external|ldap_update|pubkey_update|supervisord|php-fpm: master|cron' | grep -v grep");
sh("ps -eo args | grep -c '[s]ync.php'");
sh('systemctl status keys-sync --no-pager -n 30');
sh('supervisorctl status');

section('Scheduling');
sh('cat /etc/cron.d/ska /etc/cron.d/keys-sync /etc/cron.d/php 2>/dev/null');
sh('ls -la /tmp/*.lock /run/ska /var/run/keys-sync* /run/keys-sync* 2>/dev/null');

section('Files and ownership (metadata only)');
sh('ls -la '.escapeshellarg($base.'/config'));
sh('ls -ld /var/log/ska /var/local/keys-sync /var/local/keys-sync/* 2>/dev/null | head -30');
sh('ls -la --time-style=long-iso /var/log/ska 2>/dev/null');
sh('ls -la ~keys-sync/.ssh 2>/dev/null; wc -l ~keys-sync/.ssh/known_hosts 2>/dev/null');

section('Configuration (non-secret sections only)');
$config = @parse_ini_file($base.'/config/config.ini', true);
if($config === false) {
	echo "Could not read {$base}/config/config.ini - is the path right, and is this run as a user that may read it?\n";
	exit(1);
}
foreach(array('general', 'security', 'monitoring', 'privacy', 'defaults', 'inventory') as $name) {
	if(!isset($config[$name])) { echo "[{$name}] (not set)\n"; continue; }
	echo "[{$name}]\n";
	foreach($config[$name] as $key => $value) {
		if(preg_match('/pass|secret|token|private/i', $key)) $value = '(hidden)';
		echo "  {$key} = ".(is_array($value) ? json_encode($value) : $value)."\n";
	}
}
echo 'Sections present: '.implode(', ', array_keys($config))."\n";
foreach(array('starttls', 'follow_referrals', 'indirect_group_memberships', 'user_id', 'user_active', 'group_member', 'group_member_value') as $key) {
	if(isset($config['ldap'][$key])) echo "  ldap.{$key} = ".$config['ldap'][$key]."\n";
}
echo '  email.enabled = '.(isset($config['email']['enabled']) ? $config['email']['enabled'] : '(not set)')."\n";

section('Database');
try {
	$db = new mysqli($config['database']['hostname'], $config['database']['username'], $config['database']['password'], $config['database']['database'], (int)($config['database']['port'] ?? 3306));
	$db->set_charset('utf8mb4');
} catch(Throwable $e) {
	echo "Could not connect to the database: ".$e->getMessage()."\n";
	exit(1);
}
query($db, 'Database server', "SELECT VERSION() AS version, @@sql_mode AS sql_mode, @@time_zone AS time_zone, UTC_TIMESTAMP() AS utc_now, NOW() AS local_now");
query($db, 'Sync daemon sign of life (releases after 1.6.1)', "SELECT started, last_seen, TIMESTAMPDIFF(SECOND, last_seen, UTC_TIMESTAMP()) AS seconds_ago FROM sync_daemon");
query($db, 'Migrations applied', "SELECT * FROM migration ORDER BY id");
query($db, 'Columns of server', "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'server' ORDER BY ORDINAL_POSITION");
query($db, 'Table sizes', "SELECT TABLE_NAME, TABLE_ROWS, ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 1) AS mb FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC");
query($db, 'Servers by management and status', "SELECT key_management, sync_status, COUNT(*) AS servers FROM server GROUP BY key_management, sync_status ORDER BY key_management, sync_status");
query($db, 'Accounts by status', "SELECT sa.sync_status, sa.active, COUNT(*) AS accounts FROM server_account sa GROUP BY sa.sync_status, sa.active");

section('Servers');
$servers = array();
try {
	$result = $db->query("
		SELECT s.*,
			(SELECT se.details FROM server_event se WHERE se.server_id = s.id AND se.details LIKE '{\"action\":\"Sync status change\"%' ORDER BY se.id DESC LIMIT 1) AS last_sync_event,
			(SELECT se.date FROM server_event se WHERE se.server_id = s.id AND se.details LIKE '{\"action\":\"Sync status change\"%' ORDER BY se.id DESC LIMIT 1) AS last_sync_event_date,
			(SELECT COUNT(*) FROM server_event se WHERE se.server_id = s.id AND se.details LIKE '{\"action\":\"Sync status change\"%' AND se.date > UTC_TIMESTAMP() - INTERVAL 7 DAY) AS sync_changes_7d
		FROM server s ORDER BY s.hostname");
	$servers = $result->fetch_all(MYSQLI_ASSOC);
} catch(Throwable $e) {
	echo "QUERY FAILED: ".$e->getMessage()."\n";
}
try {
	$facts_age = array();
	foreach($db->query("SELECT server_id, collected, LENGTH(facts) AS bytes FROM server_host_facts")->fetch_all(MYSQLI_ASSOC) as $row) $facts_age[$row['server_id']] = $row;
} catch(Throwable $e) {
	$facts_age = null;
}
$rows = array();
$by_address = array();
$by_key = array();
foreach($servers as $s) {
	$event = json_decode((string)$s['last_sync_event']);
	$resolved = gethostbyname($s['hostname']);
	$all = @gethostbynamel($s['hostname']);
	$key_id = host_key_id(isset($s['host_key']) ? $s['host_key'] : null);
	$row = array(
		'id' => $s['id'],
		'hostname' => $s['hostname'],
		'port' => isset($s['port']) ? $s['port'] : '',
		'jumphosts' => isset($s['jumphosts']) ? $s['jumphosts'] : '',
		'key_mgmt' => $s['key_management'],
		'auth' => $s['authorization'],
		'key_scan' => isset($s['key_scan']) ? $s['key_scan'] : '',
		'deleted' => isset($s['deleted']) ? $s['deleted'] : '',
		'sync_status' => $s['sync_status'],
		'last_sync_message' => is_object($event) && isset($event->value) ? $event->value : $s['last_sync_event'],
		'message_since_utc' => $s['last_sync_event_date'],
		'changes_7d' => $s['sync_changes_7d'],
		'stored_ip' => $s['ip_address'],
		'resolves_now' => $resolved === $s['hostname'] && !filter_var($resolved, FILTER_VALIDATE_IP) ? 'DOES-NOT-RESOLVE' : $resolved,
		'a_records' => is_array($all) ? count($all) : 0,
		'host_key' => $key_id,
		'supervision_error' => isset($s['key_supervision_error']) ? $s['key_supervision_error'] : '',
		'facts_collected_utc' => $facts_age === null ? 'n/a' : (isset($facts_age[$s['id']]) ? $facts_age[$s['id']]['collected'] : 'never'),
	);
	$rows[] = $row;
	if($s['key_management'] == 'keys') {
		if($s['ip_address'] != '') $by_address[$s['ip_address'].'|'.$row['port'].'|'.$row['jumphosts']][] = $row;
		if($key_id !== '') $by_key[$key_id][] = $row;
	}
}
table($rows);

section('Managed servers sharing stored IP + port + jumphosts (what the "same IP address" check compares)');
$found = false;
foreach($by_address as $address => $group) {
	if(count($group) < 2) continue;
	$found = true;
	echo "{$address}\n";
	foreach($group as $row) echo "    {$row['hostname']}  [{$row['sync_status']}: {$row['last_sync_message']}]  resolves now: {$row['resolves_now']}\n";
}
if(!$found) echo "(none)\n";

/**
 * What the stored supervision text of a server amounts to. Since 1.7.2 a line that starts with "Limited: " or
 * "Not scanned: " is not an error (this script does not load the application, so it sorts the lines itself).
 * Since 1.7.3 a run that did not reach the server keeps the findings of the last one that did, so a
 * "Not scanned" line can stand next to problems.
 * @return string 'ok', 'limited', 'not scanned', 'not scanned, problems kept' or 'error'
 */
function supervision_state($text) {
	$limited = false; $not_scanned = false; $problem = false;
	foreach(explode("\n", (string)$text) as $line) {
		if(trim($line) === '' || $line[0] === ' ' || $line[0] === "\t") continue;
		if(strncmp($line, 'Limited: ', 9) === 0) $limited = true;
		elseif(strncmp($line, 'Not scanned: ', 13) === 0) $not_scanned = true;
		else $problem = true;
	}
	if($not_scanned) return $problem ? 'not scanned, problems kept' : 'not scanned';
	return $problem ? 'error' : ($limited ? 'limited' : 'ok');
}

section('Managed servers sharing a host key (what the "same host key" check compares)');
$found = false;
foreach($by_key as $key_id => $group) {
	if(count($group) < 2) continue;
	$found = true;
	echo "{$key_id}\n";
	foreach($group as $row) echo "    {$row['hostname']}  ip {$row['stored_ip']}  [{$row['sync_status']}: {$row['last_sync_message']}, since {$row['message_since_utc']}]  supervision: ".supervision_state($row['supervision_error'])."\n";
}
if(!$found) echo "(none)\n";

section('Contradictions');
echo "\n--- Servers marked \"sync success\" that have a supervision error or were not scanned\n";
$states = array();
foreach($servers as $s) {
	if($s['key_management'] != 'keys') continue;
	$state = supervision_state(isset($s['key_supervision_error']) ? $s['key_supervision_error'] : '');
	$states[$state] = (isset($states[$state]) ? $states[$state] : 0) + 1;
	if($s['sync_status'] == 'sync success' && ($state != 'ok' && $state != 'limited')) {
		echo "{$s['hostname']}\t{$state}\t".str_replace("\n", ' | ', trim($s['key_supervision_error']))."\n";
	}
}
echo "\n--- Supervision state of managed servers\n";
foreach($states as $state => $count) echo "{$state}\t{$count}\n";
query($db, 'Account status compared with the status of its server', "SELECT s.sync_status AS server_status, sa.sync_status AS account_status, COUNT(*) AS accounts FROM server_account sa INNER JOIN server s ON s.id = sa.server_id WHERE s.key_management = 'keys' GROUP BY s.sync_status, sa.sync_status");
query($db, 'Servers that are not managed by keys but still carry a status or supervision error', "SELECT hostname, key_management, sync_status, LEFT(key_supervision_error, 120) AS supervision_error FROM server WHERE key_management <> 'keys' AND (sync_status <> 'not synced yet' OR key_supervision_error IS NOT NULL)");
query($db, 'Distinct last sync messages', "SELECT x.details, COUNT(*) AS servers FROM (SELECT (SELECT se.details FROM server_event se WHERE se.server_id = s.id AND se.details LIKE '{\"action\":\"Sync status change\"%' ORDER BY se.id DESC LIMIT 1) AS details FROM server s WHERE s.key_management = 'keys') x GROUP BY x.details ORDER BY servers DESC");
query($db, 'Distinct supervision errors (hostname removed)', "SELECT REPLACE(REPLACE(key_supervision_error, hostname, '<host>'), '\\n', ' | ') AS error, COUNT(*) AS servers FROM server WHERE key_supervision_error IS NOT NULL GROUP BY error ORDER BY servers DESC");

section('Sync queue');
query($db, 'Pending sync requests', "SELECT sr.*, s.hostname, s.key_management, s.sync_status FROM sync_request sr LEFT JOIN server s ON s.id = sr.server_id ORDER BY sr.id LIMIT 300");
query($db, 'Sync status changes per day, last 14 days', "SELECT DATE(date) AS day, COUNT(*) AS changes, COUNT(DISTINCT server_id) AS servers FROM server_event WHERE details LIKE '{\"action\":\"Sync status change\"%' AND date > UTC_TIMESTAMP() - INTERVAL 14 DAY GROUP BY day ORDER BY day");
query($db, 'Servers whose status flaps most, last 7 days', "SELECT s.hostname, COUNT(*) AS changes FROM server_event se INNER JOIN server s ON s.id = se.server_id WHERE se.details LIKE '{\"action\":\"Sync status change\"%' AND se.date > UTC_TIMESTAMP() - INTERVAL 7 DAY GROUP BY s.id ORDER BY changes DESC LIMIT 15");

section('Recent events of servers that are not "sync success" or have a supervision error (10 each)');
foreach($servers as $s) {
	if($s['key_management'] != 'keys') continue;
	if($s['sync_status'] == 'sync success' && in_array(supervision_state(isset($s['key_supervision_error']) ? $s['key_supervision_error'] : ''), array('ok', 'limited'))) continue;
	echo "\n# {$s['hostname']}\n";
	try {
		$stmt = $db->prepare("SELECT se.date, se.actor_id, LEFT(se.details, 400) AS details FROM server_event se WHERE se.server_id = ? ORDER BY se.id DESC LIMIT 10");
		$stmt->bind_param('i', $s['id']);
		$stmt->execute();
		foreach($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) echo "  {$row['date']}  actor {$row['actor_id']}  ".str_replace("\n", '\n', $row['details'])."\n";
		$stmt->close();
	} catch(Throwable $e) {
		echo "  QUERY FAILED: ".$e->getMessage()."\n";
	}
}

section('External keys');
query($db, 'External keys by status', "SELECT status, COUNT(*) AS `keys` FROM external_key GROUP BY status");
query($db, 'Occurrences per server (top 20)', "SELECT s.hostname, COUNT(*) AS occurrences, MAX(o.appeared) AS newest FROM external_key_occurrence o INNER JOIN server s ON s.id = o.server GROUP BY s.id ORDER BY occurrences DESC LIMIT 20");

if($probe) {
	section('TCP probe of managed servers that are not "sync success" (3 s timeout, no login)');
	foreach($rows as $row) {
		if($row['key_mgmt'] != 'keys' || $row['sync_status'] == 'sync success') continue;
		if($row['jumphosts'] !== '') { echo "{$row['hostname']}: skipped, reached through jumphosts ({$row['jumphosts']})\n"; continue; }
		$start = microtime(true);
		$errno = 0; $errstr = '';
		$socket = @fsockopen($row['hostname'], (int)$row['port'], $errno, $errstr, 3);
		$ms = round((microtime(true) - $start) * 1000);
		if($socket) {
			stream_set_timeout($socket, 3);
			$banner = trim((string)fgets($socket, 200));
			fclose($socket);
			echo "{$row['hostname']}:{$row['port']}  open after {$ms} ms, banner: ".preg_replace('/[^\x20-\x7e]/', '?', $banner)."  [SKA says: {$row['last_sync_message']}]\n";
		} else {
			echo "{$row['hostname']}:{$row['port']}  FAILED after {$ms} ms: {$errstr} ({$errno})  [SKA says: {$row['last_sync_message']}]\n";
		}
	}
}

section('Logs (last lines)');
foreach(array('/var/log/ska/ldap_update.log' => 40, '/var/log/ska/supervise_external_keys.log' => 150, '/var/log/ska/sync.log' => 150, '/var/log/keys/sync.log' => 150) as $file => $lines) {
	sh('tail -n '.$lines.' '.escapeshellarg($file));
}
sh("grep -hE 'PHP (Fatal|Warning|Deprecated|Notice)|Uncaught' /var/log/ska/*.log /var/log/php*-fpm.log /var/log/nginx/*error*.log 2>/dev/null | sed -E 's/^\\[[^]]*\\] *//; s/^[0-9\\/: ]+\\[error\\][^:]*: //' | cut -c1-300 | sort | uniq -c | sort -rn | head -40");
sh('journalctl -u keys-sync --no-pager -n 80 2>/dev/null');

echo "\n\n===== End of diagnostics =====\n";
