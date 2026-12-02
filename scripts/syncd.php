#!/usr/bin/php
<?php
##
## Copyright 2013-2017 Opera Software AS
## Modifications Copyright 2021 Leitwerk AG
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

$options = getopt('', array('systemd', 'user:'));

/**
* Handle process control signals
*/
function sig_handler($signo) {
	global $signal;
	$signal = $signo;
}
/**
* Daemon log - write log message
*/
function dlog($txt) {
	global $options;
	if(isset($options['systemd'])) {
		echo "{$txt}\n";
	} else {
		echo date('c')." {$txt}\n";
	}
}

chdir(__DIR__);
error_reporting(E_ALL);
ini_set('display_errors', 1);
cli_set_process_title('keys-sync');

umask(027);

if(!isset($options['systemd'])) {
	$pidfile = '/var/run/keys-sync.pid';
	$lockfile = '/var/run/keys-sync.lock';
	$logfile = '/var/log/keys/sync.log';

	if(!isset($options['user'])) {
		fwrite(STDERR, "--user parameter must be provided");
		exit(1);
	}
	$username = $options['user'];

	if(posix_getuid() !== 0) {
		fwrite(STDERR, "This command must be run as root\n");
		exit(1);
	}
	if(!$user = posix_getpwnam($username)) {
		fwrite(STDERR, "Could not find $username user details\n");
		exit(1);
	}

	// Attempt to establish lock
	$lock = fopen($lockfile, 'w+');
	if(!flock($lock, LOCK_EX | LOCK_NB)) {
		fwrite(STDERR, "Could not establish lock, process already running?\n");
		exit(0);
	}
	// Fork process
	$pid = pcntl_fork();
	if($pid == -1) {
		// Something went wrong
		fwrite(STDERR, "Failed to fork\n");
		exit(1);
	} elseif($pid == 0) {
		// This is the child process
	} else {
		// This is the parent process
		// Write pidfile and exit
		$fh = fopen($pidfile, 'w');
		fwrite($fh, "$pid\n");
		fclose($fh);
		exit();
	}

	// We have now forked
	// Close STDIN/STDOUT/STDERR and redirect output to logfile
	fclose(STDIN);
	fclose(STDOUT);
	fclose(STDERR);
	$stdin = fopen('/dev/null', 'r');
	$stdout = fopen($logfile, 'a');
	$stderr = fopen('php://stdout', 'a');

	// Change user/group that we are running as
	posix_setgid($user['gid']);
	posix_setuid($user['uid']);
	if(!isset($options['systemd'])) {
		// Make the current process a session leader
		if(posix_setsid() == -1) {
			die("Could not detach from terminal.");
		}
	}
}

// Set up signal handling
declare(ticks = 1);
$signal = null;
pcntl_signal(SIGTERM, "sig_handler");
pcntl_signal(SIGINT, "sig_handler");

require('../core.php');
require('sync-common.php');
dlog("Daemon started");

$sync_procs = array();
// Server each running sync process works on, by the same keys as $sync_procs
$sync_servers = array();
define('MAX_PROCS', 20);
$active_user = User::get_keys_sync_user();

// Requests that a previous daemon had started when it was stopped would otherwise stay "in progress" for
// ever: never run again, shown as pending on the server page, and blocking new requests for that account
SyncDaemonStatus::heartbeat(true);
$last_heartbeat = time();
$recovered = $sync_request_dir->reset_in_progress();
if($recovered > 0) dlog("Picked up {$recovered} sync request(s) left in progress by a previous run");

// Primary loop
while(is_null($signal)) {
	try {
		if(time() - $last_heartbeat >= SyncDaemonStatus::HEARTBEAT_INTERVAL) {
			// The pages tell from this that the daemon is running. A note that cannot be written is tried
			// again later and must not keep the requests below from being run.
			$last_heartbeat = time();
			try {
				SyncDaemonStatus::heartbeat();
			} catch(mysqli_sql_exception $e) {
				if($e->getMessage() == 'MySQL server has gone away') throw $e;
				dlog("Could not note the sign of life: ".$e->getMessage());
			}
		}
		$reqs = $sync_request_dir->list_pending_sync_requests();
		$requests_per_server = array_count_values(array_map(function($req) { return $req->server_id; }, $reqs));
		// Servers whose requests were dealt with in this round, started or not
		$handled_servers = array();
		foreach($reqs as $req) {
			if(count($sync_procs) >= MAX_PROCS) break;
			// One sync per server at a time: two of them would write the same files and report over each
			// other. The request stays pending and is taken up when the running one has finished.
			if(in_array($req->server_id, $sync_servers) || isset($handled_servers[$req->server_id])) continue;
			$handled_servers[$req->server_id] = true;
			try {
				if($requests_per_server[$req->server_id] > 1) {
					// A change that concerns many accounts queues a request for each of them. Run one after
					// the other, each would connect on its own; one sync of the whole server does them all,
					// and it starts after every one of them was queued.
					// Widened first and the others removed after: whatever happens in between, a request that
					// covers them all is left.
					if(!is_null($req->account_name)) {
						$req->account_name = null;
						$req->update();
					}
					foreach($reqs as $other) {
						if($other->server_id == $req->server_id && $other->id != $req->id) {
							$sync_request_dir->delete_sync_request($other);
						}
					}
				}
				$req->set_in_progress();
			} catch(mysqli_sql_exception $e) {
				throw $e;
			} catch(Exception $e) {
				// Removed since it was listed, for instance by a sync that somebody ran by hand, or
				// together with its server. What is left for that server is seen in the next round.
				dlog("Sync request {$req->id} is gone, skipping");
				continue;
			}
			$args = array();
			$args[] = '--id';
			$args[] = $req->server_id;
			if(!is_null($req->account_name)) {
				$args[] = '--user';
				$args[] = $req->account_name;
			}
			dlog("Sync process spawning for: {$req->server_id}/{$req->account_name}");
			$sync_procs[] = new SyncProcess(__DIR__.'/sync.php', $args, $req);
			$sync_servers[array_key_last($sync_procs)] = $req->server_id;
		}
	} catch(mysqli_sql_exception $e) {
		if($e->getMessage() == 'MySQL server has gone away') {
			dlog("MySQL server has gone away");
			$connected = false;
			while(!$connected) {
				try {
					setup_database();
					$connected = true;
					dlog("MySQL connection re-established");
				} catch(mysqli_sql_exception $e2) {
					dlog("Attempt to reconnect failed: ".$e2->getMessage());
					sleep(5);
				}
			}
		} else {
			dlog("Database error: ".$e->getMessage());
		}
	}
	// Every process is looked at in passing. Waiting for one of them would keep requests that came in
	// meanwhile (somebody pressing "Sync now") from being started until the slowest sync has ended.
	foreach(array_keys($sync_procs) as $ref) {
		try {
			if(!$sync_procs[$ref]->poll()) continue;
			$sync_procs[$ref]->finish();
			dlog($sync_procs[$ref]->get_output());
		} catch(mysqli_sql_exception $e) {
			// Looked at again in the next round, with the connection that the code above re-establishes
			dlog("Could not finish sync process: ".$e->getMessage());
			continue;
		}
		unset($sync_procs[$ref]);
		unset($sync_servers[$ref]);
	}
	// Poll quickly while something is going on, so that a queued request starts within a moment
	usleep(empty($sync_procs) ? 1000000 : 250000);
}
dlog("Received exit signal");

if(!isset($options['systemd'])) {
	// Release lock
	flock($lock, LOCK_UN);
	fclose($lock);
}
