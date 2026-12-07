#!/usr/bin/php
<?php
##
## Copyright 2021 Leitwerk AG
##
## Licensed under the Apache License, Version 2.0 (the "License");
## you may not use this file except in compliance with the License.
## You may obtain a copy of the License at
##
## http://www.apache.org/licenses/LICENSE-2.0
##
## Unless required by applicable law or agreed to in writing, software
## distributed under the License is distributed on an "AS IS" BASIS,
## WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
## See the License for the specific language governing permissions and
## limitations under the License.
##

chdir(__DIR__);
require('../core.php');
require('ssh.php');
$active_user = User::get_keys_sync_user();

/** Seconds after which the facts collected from a target server are collected again */
const HOST_FACTS_MAX_AGE = 900;
/** Seconds after which a server the scan cannot reach, but whose sync status shows no failure, gets another sync */
const SYNC_NUDGE_INTERVAL = 6 * 3600;
/** A server that takes longer than this many seconds gets its duration printed to the log */
const SLOW_SERVER_SECONDS = 5;
/** Width of the column external_key.type (migrations/014.php) */
const MAX_KEY_TYPE_LENGTH = 64;
/** How many account names a collected message lists before it says "and N more" */
const MAX_LISTED_ACCOUNTS = 10;

$run_started = microtime(true);
echo "===========================================\n";
echo "Supervision run started at " . date('c') . "\n";

$keys_in_db = ExternalKey::list_external_keys();

// Associative array that maps key contents (base64 strings) to a list of ExternalKey objects.
$keys_in_db_assoc = [];
foreach ($keys_in_db as $key) {
	$keys_in_db_assoc[$key->keydata] = $key;
}

$servers = $server_dir->list_servers([], ['key_management' => ['keys']]);
$keys = [];
// Servers of this run's list whose keys could not be read this time (connection failed, scan aborted).
// Nothing is known about their keys now, which is not the same as "the keys are gone".
$unscanned_servers = [];
$skipped_servers = 0;
foreach ($servers as $listed_server) {
	$server_started = microtime(true);
	// The list was loaded at the start and a run takes minutes. Take the server as it is now, so that a
	// server that has been removed or is no longer managed in the meantime is left alone, and nothing is
	// decided on old values.
	try {
		$server = $server_dir->get_server_by_id($listed_server->id);
	} catch (ServerNotFoundException $e) {
		echo "===========================================\n";
		echo "Skipping {$listed_server->hostname}: it has been deleted since this run started\n";
		$skipped_servers++;
		continue;
	}
	if ($server->key_management != 'keys' || $server->deleted) {
		echo "===========================================\n";
		echo "Skipping {$server->hostname}: its keys are no longer managed\n";
		$skipped_servers++;
		continue;
	}
	$stored_error = $server->key_supervision_error;
	$ssh = null;
	$error_string = "";
	try {
		echo "===========================================\n";
		echo "Reading external ssh keys from {$server->hostname}\n";

		$ssh = $server->connect_ssh();
		$keys[$server->id] = read_server_keys($server, $error_string, $ssh, $keys_in_db_assoc);
	} catch (Throwable $e) {
		unset($keys[$server->id]);
		$unscanned_servers[$server->id] = true;
		// Whatever it was, the keys of this server were not looked at, and what was noted before the failure
		// (limits of a scan that did not finish) says nothing any more. The findings of the last scan that
		// got through stay: one failed connection must not put them aside and the next run bring them back.
		$stored_report = new SupervisionReport($stored_error);
		if ($ssh === null && $e instanceof SSHException) {
			// The connection did not come about. The message is the one the sync shows as its status, and
			// the marker tells the readers of this text (SupervisionReport) that nothing was looked at.
			$error_string = SupervisionReport::NOT_SCANNED . $e->getMessage() . "\n" . $stored_report->kept_text(false);
			// A sync runs only when something changes, so the status of this server may still say
			// "Synced successfully" from the time the connection worked. The sync connects in the same
			// way: have it try once, so that its status says what is the matter. A failing sync
			// schedules its own retries, which is why a server that is failing already is left alone.
			// Should the sync get through where the scan does not, its status stays as it is and the
			// next run would ask again: so ask when this failure is new, and after that only when
			// nothing has reached the server for hours (a sync that gets through notes the time).
			try {
				if ($server->sync_status != 'sync failure' && !$server->has_sync_request()) {
					$failure_is_new = !in_array($e->getMessage(), $stored_report->not_scanned, true);
					$facts = ServerHostFacts::load($server);
					if ($failure_is_new || $facts === null || $facts['age'] > SYNC_NUDGE_INTERVAL) {
						$server->sync_access();
						echo "Queued a sync, the sync status does not show the failure yet\n";
					}
				}
			} catch (Throwable $queue_error) {
				error_log("Could not queue a sync of {$server->hostname}: " . $queue_error->getMessage());
			}
		} else {
			// The server was reached and the scan broke off. Nothing else reports that (the sync may well
			// succeed), so it is a problem: shown as an error and passed on to monitoring. Where it came
			// from is of use to whoever has to find the cause.
			$error_string = SupervisionReport::SCAN_FAILED . $e->getMessage() . "\n" . $stored_report->kept_text(true);
			$cause = $e;
			while ($cause->getPrevious() !== null) $cause = $cause->getPrevious();
			error_log("Reading external keys of {$server->hostname} failed: " . get_class($e) . ": " . $e->getMessage() . " ({$e->getFile()}:{$e->getLine()})"
				. ($cause !== $e ? ", caused by " . get_class($cause) . ": " . $cause->getMessage() . " ({$cause->getFile()}:{$cause->getLine()})" : ""));
		}
		echo "Keys not read: " . $e->getMessage() . "\n";
	}
	if ($ssh !== null) {
		// The status file reports the result of this scan, so the object has to know it before the file
		// is written. It is stored only once, further down: a status file that cannot be written is part
		// of the stored text, and storing first the one and then the other made the text change twice on
		// every run.
		$server->key_supervision_error = ($error_string === "") ? null : $error_string;
		try {
			$status_file_error = $server->update_status_file($ssh);
			if ($status_file_error !== null) {
				$error_string .= $status_file_error . "\n";
			}
		} catch (Throwable $e) {
			// ignore - Monitoring will complain if status file is not updated
		}
	}
	// Empty error set is stored as null in database
	$supervision_error = ($error_string === "") ? null : $error_string;
	if ($supervision_error !== $stored_error) {
		$server->key_supervision_error = $supervision_error;
		try {
			$server->update();
		} catch (Exception $e) {
			// The entry went away while it was being scanned (it became an alias of another entry)
			echo "Result not stored: {$e->getMessage()}\n";
			unset($keys[$server->id]);
			$unscanned_servers[$server->id] = true;
			continue;
		}
	}
	if ($ssh !== null) {
		// Snapshot of sshd configuration and key directory for the "Troubleshoot access" tool. This script
		// runs every few minutes, so refresh only what has become stale; a sync always refreshes it.
		ServerHostFacts::collect_and_store($server, $ssh, 'supervision', HOST_FACTS_MAX_AGE);
	}
	$server_seconds = microtime(true) - $server_started;
	if ($server_seconds > SLOW_SERVER_SECONDS) {
		printf("Slow server: %s took %.1f s\n", $server->hostname, $server_seconds);
	}
}
$scan_seconds = microtime(true) - $run_started;

// Associative array that maps key contents (base64 strings) to a list of ExternalKey objects.
$found_keys = [];

foreach ($keys as $server_id => $entries) {
	foreach ($entries as $entry) {
		$key_content = $entry['key'];
		if (!isset($found_keys[$key_content])) {
			$found_keys[$key_content] = new ExternalKey(null, [
				'type' => $entry['type'],
				'keydata' => $key_content,
			]);
			$found_keys[$key_content]->occurrence = [];
		}
		$found_keys[$key_content]->occurrence[] = new ExternalKeyOccurrence(null, [
			'server' => $server_id,
			'account_name' => $entry['user'],
			'comment' => $entry['comment'],
		]);
	}
}

foreach ($found_keys as $keydata => $key) {
	// Look for keys that have been found but are not in the database
	if (!isset($keys_in_db_assoc[$keydata])) {
		$key->insert();
		sendmail_appeared_key($key);
	}
}

foreach ($keys_in_db_assoc as $keydata => $key) {
	// What is known about a server that could not be read in this run stays as it is. Dropping it would
	// delete the key or its occurrences now and announce the key as new again (with a new "appeared" time)
	// as soon as the server answers. This is only for servers that were to be scanned in this run: the
	// occurrences on a server that is no longer in the list are removed like before.
	$current_occurrences = array_values(array_filter($key->occurrence, function($occurrence) use ($unscanned_servers) {
		return isset($unscanned_servers[$occurrence->server]);
	}));
	if (isset($found_keys[$key->keydata])) {
		// Keys are already known and also still in use - update occurrences
		$current_occurrences = array_merge($current_occurrences, $found_keys[$key->keydata]->occurrence);
	}
	if (empty($current_occurrences) && $key->status == 'new') {
		// Keys in state 'new' that are no longer on any system will be deleted
		$key->delete();
	} else {
		// For other keys not in state 'new' that are no longer on any system, occurrences will be deleted
		$key->update_occurrences($current_occurrences);
	}
}

printf(
	"===========================================\nSupervision run finished at %s: %d servers in %.1f s (%d scanned, %d not scanned, %d skipped), whole run %.1f s\n",
	date('c'),
	count($servers),
	$scan_seconds,
	count($keys),
	count($unscanned_servers),
	$skipped_servers,
	microtime(true) - $run_started
);

/**
 * Parse a line contained in /etc/passwd
 * This function returns an associative array that contains the following fields:
 * - user:   (string) username
 * - uid:    (string) numeric user id
 * - home:   (string) path of the user's home directory
 * - active: (bool) If the user account is enabled (has a valid shell)
 * @param string $line The line to parse
 * @return array Information about the given user entry or null if the entry is invalid
 */
function parse_user_entry(string $line) {
	// remove trailing line feed (or CR LF), if there is one
	$line = rtrim($line, "\r\n");

	$fields = explode(':', $line);
	if (count($fields) != 7) {
		return null;
	}

	$inactive_shells = [
		'/bin/false',
		'/bin/nologin',
		'/sbin/nologin',
		'/usr/bin/false',
		'/usr/bin/nologin',
		'/usr/sbin/nologin',
	];
	return [
		'user' => $fields[0],
		'uid' => $fields[2],
		'home' => $fields[5],
		'active' => !in_array($fields[6], $inactive_shells),
	];
}

/**
 * Read all public-keys of active accounts from the given server that are contained
 * either in ~/.ssh/authorized_keys or in ~/.ssh/authorized_keys2
 * Returns an array of associative arrays that contain the following fields:
 * - user:    (string) username of this key
 * - type:    (string) type part of a key entry, for example "ssh-rsa"
 * - key:     (string) base64 encoded key information
 * - comment: (string) comment field at the end of a key entry
 *
 * @param Server $server The server to read keys from
 * @param string &$error_string Reference to a string variable where error messages are appended
 * @param SSH $connection SSH connection instance to the server
 * @param array $keys_in_db_assoc Known keys, used to check if some keys need to be removed
 * @return array of ssh keys that are active on this server
 */
function read_server_keys(Server $server, string &$error_string, SSH $connection, $keys_in_db_assoc) {
	global $server_dir;

	if ($server->key_scan == 'off') {
		return [];
	}
	// Which files sshd reads keys from is decided the way sshd decides it (first value wins, Include in
	// place, Match blocks), per account. The check of earlier releases took the last AuthorizedKeysFile line
	// of all files, which disagreed with sshd as soon as two files set it.
	$sshd_config = ServerHostFacts::read_sshd_config($connection);
	$user_entries = $connection->file_get_lines("/etc/passwd");
	$user_entries = array_map('parse_user_entry', $user_entries);
	// Blank lines, comments and NIS entries ("+::::::") are not accounts: parse_user_entry() returns null
	$user_entries = array_filter($user_entries, function($entry) {
		return $entry !== null && $entry['active'];
	});

	$keys = [];
	// Files that exist but cannot be read: reason => list of account names
	$unreadable = [];
	// Accounts with a file that can be read but not written
	$unwritable = [];
	// What of the sshd configuration could not be read. With a gap there is no telling what sshd honours,
	// and the scan then reads the home key files of every account: a key that sshd ignores gets listed,
	// instead of a key that works going unseen.
	$gaps = SshdConfig::gaps($sshd_config);
	$path = '';
	try {
		foreach ($user_entries as $user) {
			if ($server->key_scan == 'full' || $user['user'] == 'root') {
				// The work spent on Match patterns is limited; the limit is meant per account here
				SshdConfig::reset_match_budget();
				$sshd_paths = SshdConfig::authorized_keys_paths($sshd_config, $user['user'], $user['home'], $user['uid']);
				$uncertain = !empty($gaps) || SshdConfig::match_budget_exceeded();
				foreach (['authorized_keys', 'authorized_keys2'] as $name) {
					$path = SshdConfig::normalize_path("{$user['home']}/.ssh/$name");
					if ($uncertain || sshd_reads_home_file($sshd_paths, $path, $name)) {
						add_entries($keys, $user['user'], $connection, $path, $error_string, $keys_in_db_assoc, $unreadable, $unwritable);
					}
				}
			}
		}
	} catch (Exception $e) {
		throw new Exception("Could not parse external keys in $path:\n  " . $e->getMessage(), 0, $e);
	}
	$error_string .= describe_unread_sshd_config($gaps);
	$error_string .= describe_unreadable_accounts($unreadable);
	$error_string .= describe_unwritable_accounts($unwritable);

	return $keys;
}

/**
 * Name the accounts of a message: sorted, each once, and no more than MAX_LISTED_ACCOUNTS of them. The text
 * depends only on the names, so that it stays the same from run to run as long as nothing changes on the
 * server (every change of the stored text is logged as an event).
 *
 * @param array $accounts list of account names
 * @return array number of accounts, "account" or "accounts", the names as text
 */
function list_account_names(array $accounts): array {
	$accounts = array_values(array_unique($accounts));
	sort($accounts, SORT_STRING);
	$count = count($accounts);
	$listed = implode(", ", array_slice($accounts, 0, MAX_LISTED_ACCOUNTS));
	if ($count > MAX_LISTED_ACCOUNTS) {
		$listed .= " and " . ($count - MAX_LISTED_ACCOUNTS) . " more";
	}
	return [$count, $count == 1 ? "account" : "accounts", $listed];
}

/**
 * Say in one line per reason which accounts have authorized_keys files that could not be read. On a server
 * where the sync user may not look into any home directory this used to be two lines per account.
 * Missing permission is a limit of the scan and not an error (see SupervisionReport): the keys-sync user is
 * an ordinary user on most target servers and stays one.
 *
 * @param array $unreadable reason (as reported by the target server) => list of account names
 * @return string The messages, each terminated by a line feed; empty if there is nothing to report
 */
function describe_unreadable_accounts(array $unreadable): string {
	$messages = "";
	ksort($unreadable, SORT_STRING);
	foreach ($unreadable as $reason => $accounts) {
		list($count, $noun, $listed) = list_account_names($accounts);
		// Only missing permission is how the server is set up. Anything else (I/O error, stale NFS handle)
		// is a fault on the server and stays an error.
		$prefix = ($reason === "Permission denied") ? SupervisionReport::LIMITED . "cannot read" : "Cannot read";
		$reason = lcfirst($reason);
		$messages .= "$prefix ~/.ssh/authorized_keys of $count $noun ($reason), keys in there are not supervised: $listed\n";
	}
	return $messages;
}

/**
 * Say in one line which accounts have authorized_keys files that the keys-sync user can read but not write.
 * Nothing is wrong as long as none of the keys in there is denied; a denied key that cannot be removed is
 * reported as an error where it happens (add_entries()).
 *
 * @param array $unwritable list of account names
 * @return string The message, terminated by a line feed; empty if there is nothing to report
 */
function describe_unwritable_accounts(array $unwritable): string {
	if (empty($unwritable)) {
		return "";
	}
	list($count, $noun, $listed) = list_account_names($unwritable);
	return SupervisionReport::LIMITED . "the authorized_keys files of $count $noun are not writable for the keys-sync user, a denied key could not be removed from them: $listed\n";
}

/**
 * Whether sshd reads a key file in the home directory of an account.
 *
 * @param array $sshd_paths The files sshd reads for the account (SshdConfig::authorized_keys_paths())
 * @param string $path The file in the home directory as /etc/passwd names it, normalized
 * @param string $name "authorized_keys" or "authorized_keys2"
 */
function sshd_reads_home_file(array $sshd_paths, string $path, string $name): bool {
	if (in_array($path, $sshd_paths, true)) {
		return true;
	}
	// The configuration may name the same file by another path than /etc/passwd does (a home directory
	// behind a symbolic link or an automounter). A setting that points at a file of this name in a .ssh
	// directory is taken to mean the one in the home directory; at worst a file is read that sshd ignores.
	foreach ($sshd_paths as $sshd_path) {
		if (substr($sshd_path, -strlen("/.ssh/$name")) === "/.ssh/$name") {
			return true;
		}
	}
	return false;
}

/**
 * Say which parts of the sshd configuration could not be looked at and what the scan did instead. A file
 * that the keys-sync user may not read (mode 0600 is the default on RHEL-like systems) does not stop the
 * scan; it reads the home key files of every account then.
 *
 * @param array $gaps What is missing of the configuration (SshdConfig::gaps())
 * @return string The messages, each terminated by a line feed; empty if everything was read
 */
function describe_unread_sshd_config(array $gaps): string {
	if (empty($gaps)) {
		return "";
	}
	$consequence = ", so the scan cannot tell which key files sshd honours and reads ~/.ssh/authorized_keys of every account";
	// state => list of paths, or of "path (what is the matter)"
	$unread = ['unreadable' => [], 'missing' => [], 'other' => []];
	foreach ($gaps as $gap) {
		$state = $gap['status'];
		if ($state === 'unreadable' || $state === 'missing') {
			$unread[$state][$gap['path']] = true;
		} else {
			$unread['other']["{$gap['path']} ($state)"] = true;
		}
	}
	$messages = "";
	if (!empty($unread['unreadable'])) {
		$messages .= SupervisionReport::LIMITED . "the keys-sync user is not allowed to read " . implode(", ", array_keys($unread['unreadable'])) . "$consequence\n";
	}
	if (!empty($unread['missing'])) {
		$messages .= SupervisionReport::LIMITED . implode(", ", array_keys($unread['missing'])) . " does not exist or the keys-sync user cannot see it (some systems keep it in /usr/etc/ssh)$consequence\n";
	}
	if (!empty($unread['other'])) {
		$messages .= SupervisionReport::LIMITED . "part of the sshd configuration could not be taken into account: " . implode(", ", array_keys($unread['other'])) . "$consequence\n";
	}
	return $messages;
}

/**
 * Take an authorized_keys line apart the way sshd reads it: leading blanks are skipped, fields are separated
 * by spaces or tabs, a CR at the end (file edited on Windows) does not belong to the line.
 *
 * @param string $line One line of the file, without the line feed
 * @return array|string|null null for an empty line or a comment; for a key an associative array with the
 *                           fields type, key and comment; otherwise a string that says what is wrong with
 *                           the line (to be completed to "Line N in <file> <string>")
 */
function parse_authorized_keys_line(string $line) {
	$text = trim($line, " \t\r");
	if ($text === '' || $text[0] === '#') {
		return null;
	}
	// Optional options (no blanks outside of double quotes), key type, base64 key, optional comment.
	// "sk-" types are keys kept on a FIDO token.
	$pattern = '%^(?:(?:[^ \t"]|"(?:[^"\\\\]|\\\\+[^\\\\])*")+[ \t]+)?((?:sk-)?(?:ssh|ecdsa)-[^ \t]+)[ \t]+([a-zA-Z0-9+/=]+)(?:[ \t]+(.*))?$%';
	if (!preg_match($pattern, $text, $matches)) {
		return "has an invalid format.";
	}
	if (strlen($matches[1]) > MAX_KEY_TYPE_LENGTH) {
		// The type would not fit into the database. A shortened type would be a wrong one, so the key is
		// reported instead of recorded.
		$type = substr($matches[1], 0, 60);
		return "has a key of type $type, which is not supported: the key is not supervised.";
	}
	return [
		'type' => $matches[1],
		'key' => $matches[2],
		'comment' => $matches[3] ?? "",
	];
}

/**
 * Scan for keys that are contained in an authorized_keys file and add them to
 * the array of key entries.
 *
 * @param array $entries Reference to the array of entries to fill
 * @param string $user Username to add to the entries
 * @param SSH $ssh The ssh connection instance to the target server
 * @param string $filename Name of the authorized_keys file to scan (If it does not exist, it is ignored)
 * @param string &$error_string Reference to a string variable where error messages are appended
 * @param array $keys_in_db_assoc Known keys, used to check if some keys need to be removed
 * @param array &$unreadable Reference to an array (reason => list of account names) that collects the accounts
 *                           whose file exists but cannot be read
 * @param array &$unwritable Reference to a list of account names that collects the accounts whose file can be
 *                           read but not written
 */
function add_entries(array &$entries, string $user, SSH $ssh, string $filename, string &$error_string, $keys_in_db_assoc, array &$unreadable, array &$unwritable) {
	try {
		$lines = $ssh->file_get_lines($filename);
	} catch (SSHException $e) {
		$reason = check_missing_file($ssh, $filename, $error_string);
		if ($reason !== null) {
			$unreadable[$reason][] = $user;
		}
		return;
	}
	// Use the 'test' shell command to check for writability.
	// The php function is_writable() produces wrong results when using facl.
	$shell_escaped_filename = escapeshellarg($filename);
	$output = $ssh->exec("test -w {$shell_escaped_filename}; echo $?");
	if ($output !== "0\n") {
		$unwritable[] = $user;
	}
	$file_modified = false;
	$new_filecontent = '';
	$removal_log = '';
	foreach ($lines as $index => $line) {
		// The number of the line in the file as it is on the server, also after a line has been dropped
		$line_num = $index + 1;
		$keep_line = true; // Set to false, if line needs to be deleted
		$parsed = parse_authorized_keys_line($line);
		if (is_array($parsed)) {
			$entry = ['user' => $user] + $parsed;
			if (isset($keys_in_db_assoc[$entry['key']]) && $keys_in_db_assoc[$entry['key']]->status == 'denied') {
				$keep_line = false;
				$removal_log .= date("c"). " $filename: Removed key with comment {$entry['comment']}\n";
			}
			$entries[] = $entry;
		} elseif (is_string($parsed)) {
			$error_string .= "Line $line_num in $filename $parsed\n";
		}
		if ($keep_line) {
			// The line goes back exactly as it was read (indentation, CR), only the parsing is tolerant
			$new_filecontent .= "$line\n";
		} else {
			$file_modified = true;
		}
	}
	if ($file_modified) {
		try {
			$ssh->file_put_contents($filename, $new_filecontent);
			echo $removal_log;
		} catch (SSHException $e) {
			$error_string .= "Removing 'denied' keys from $filename failed: {$e->getMessage()}\n";
		}
	}
}

/**
 * Check if the specified file is actually non-existent (in which case nothing happens)
 * If the file is instead not accessible, for example because of permissions, the reason is returned, so that
 * the caller can report all such accounts of a server in one message.
 * If the check itself fails, an error message will be appended to $error_string
 *
 * @param SSH $ssh The ssh connection instance to the target server
 * @param string $filename Name of the authorized_keys file to scan
 * @param string &$error_string Reference to a string variable where error messages are appended
 * @return string|null The reason why the file cannot be read as the target server reports it (like
 *                     "Permission denied"), null if the file does not exist or the check failed
 */
function check_missing_file(SSH $ssh, string $filename, string &$error_string) {
	try {
		$escaped_filename = escapeshellarg($filename);
		$stderr_output = $ssh->exec("LANG=en_US.UTF-8 head -c 0 $escaped_filename 2>&1");
		if (preg_match("%: ([^:]+)\n\$%", $stderr_output, $matches)) {
			$err = $matches[1];
			if ($err !== "No such file or directory") {
				return $err;
			}
		} else if ($stderr_output === "") {
			$error_string .= "Failed to check if $filename exists: Got no error message\n";
		} else {
			$error_string .= "Failed to check if $filename exists: $stderr_output";
		}
	} catch (SSHException $e) {
		$error_string .= "Failed to check if $filename exists: {$e->getMessage()}\n";
	}
	return null;
}

/**
 * Send an email to the serveraccount leaders and server leaders, informing about one new key.
 * @param ExternalKey $appeared_key
 */
function sendmail_appeared_key(ExternalKey $appeared_key)  {
	global $config, $server_dir;

	// Two-dimensional array of affected accounts:
	// First index: server id; Second index: account name; Value: the key comment
	$server_accounts = [];

	foreach ($appeared_key->occurrence as $occurrence) {
		if (!isset($server_accounts[$occurrence->server])) {
			$server_accounts[$occurrence->server] = [];
		}
		if (!isset($server_accounts[$occurrence->server][$occurrence->account_name])) {
			$server_accounts[$occurrence->server][$occurrence->account_name] = $occurrence->comment;
		}
	}

	$to = []; // associative arrays, mapping mail address to user name
	$cc = []; // Users may be added to both (to + cc), in this case they will only be mentioned in To, not in Cc.

	foreach ($server_accounts as $server_id => $account_names) {
		$server = $server_dir->get_server_by_id($server_id);
		$accounts = $server->list_accounts();
		$serveradmins_as_recipients = false;
		foreach ($accounts as $account) {
			$account_admins_informed = false;
			if (isset($account_names[$account->name])) {
				$account_admins = $account->list_admins();
				foreach ($account_admins as $account_admin) {
					$to[$account_admin->email] = $account_admin->name;
					$account_admins_informed = true;
				}
			}
			if (!$account_admins_informed) {
				$serveradmins_as_recipients = true;
			}
		}
		foreach ($server->list_effective_admins() as $server_admin) {
			if ($serveradmins_as_recipients) {
				$to[$server_admin->email] = $server_admin->name;
			} else {
				// If every affected account has own leaders, server leaders will only be mentioned in cc
				$cc[$server_admin->email] = $server_admin->name;
			}
		}
	}

	$email = new Email;
	foreach ($to as $rcpt_mail => $rcpt_name) {
		$email->add_recipient($rcpt_mail, $rcpt_name);
	}
	foreach ($cc as $cc_rcpt_mail => $cc_rcpt_name) {
		if (!isset($to[$cc_rcpt_mail])) {
			$email->add_cc($cc_rcpt_mail, $cc_rcpt_name);
		}
	}
	$email->add_cc($config['email']['report_address'], $config['email']['report_name']);

	// Create different mail layouts, depending on the number of servers / accounts
	$singleserver = count($server_accounts) == 1;
	$singleaccount = $singleserver && count(reset($server_accounts)) == 1;
	if ($singleserver) {
		$server_id = array_keys($server_accounts)[0];
		$server = $server_dir->get_server_by_id($server_id);
		$hostname = $server->hostname;
		if ($singleaccount) {
			$account_name = array_keys(reset($server_accounts))[0];
			$accounts_comments = reset($server_accounts);
			$comment = reset($accounts_comments);

			$email->subject = "New ssh key appeared on {$account_name}@{$hostname}";
			$email->body = "The following key was found on {$account_name}@{$hostname} during a server scan:\n";
			$email->body .= "{$appeared_key->type} {$appeared_key->keydata} {$comment}\n";
		} else {
			$email->subject = "New ssh key appeared on {$hostname}";
			$email->body = "The following key was found on {$hostname} during a server scan:\n";
			$email->body .= "{$appeared_key->type} {$appeared_key->keydata}\n\n";
			$email->body .= "The following accounts are affected:\n";
			$email->body .= accounts_and_comments_table(reset($server_accounts));
		}
	} else {
		$email->subject = "New ssh key appeared on multiple servers";
		$email->body = "The following key was found during a server scan:\n";
		$email->body .= "{$appeared_key->type} {$appeared_key->keydata}\n\n";
		$email->body .= "The following servers are affected:\n";
		foreach ($server_accounts as $server_id => $accounts) {
			$server = $server_dir->get_server_by_id($server_id);
			$hostname = $server->hostname;
			$email->body .= "\n{$hostname}:\n";
			$email->body .= accounts_and_comments_table($accounts);
		}
	}

	$email->send();
}

/**
 * Create a text-based table with server account names and ssh key comments.
 *
 * @param array $accounts Associative array mapping account names to key comments
 * @return string The resulting table as multi-line string
 */
function accounts_and_comments_table(array $accounts) {
	$account_header = "Account";
	$comment_header = "Key comment";
	$account_column_width = max(iconv_strlen($account_header), ...array_map('iconv_strlen', array_keys($accounts)));
	$comment_column_width = max(iconv_strlen($comment_header), ...array_map('iconv_strlen', array_values($accounts)));

	$row_format = " %-{$account_column_width}s|%-{$comment_column_width}s\n";
	// heading
	$output = sprintf($row_format, $account_header, $comment_header);
	// horizontal line
	$output .= sprintf(" %-'-{$account_column_width}s+%-'-{$comment_column_width}s\n", "", "");
	// data rows
	foreach ($accounts as $account => $comment) {
		$output .= sprintf($row_format, $account, $comment);
	}
	return $output;
}
