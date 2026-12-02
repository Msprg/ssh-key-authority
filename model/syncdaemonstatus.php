<?php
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

/**
* Tells whether the sync daemon (scripts/syncd.php) is alive.
*
* Nothing is synced while the daemon is not running, and without this the only sign of it is a status that
* says "Pending" for ever. The web process cannot look at the processes of the daemon (it may run as another
* user or in another container), so the daemon notes the time in the database every few seconds
* (table sync_daemon, one row) and the pages compare that with the time of the database.
*/
class SyncDaemonStatus {
	/** Seconds between two notes of the daemon */
	const HEARTBEAT_INTERVAL = 10;
	/** Seconds without a note after which the daemon counts as not running: a reconnect to the database or a
	* restart of the daemon must not raise the alarm */
	const STALE_AFTER = 120;

	private static $seconds_cache = false;

	/**
	* Called by the daemon: note that it is alive.
	* @param bool $started true when the daemon has just started
	*/
	public static function heartbeat($started = false) {
		global $database;
		if($started) {
			$stmt = $database->prepare("INSERT INTO sync_daemon (id, started, last_seen) VALUES (1, UTC_TIMESTAMP(), UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE started = UTC_TIMESTAMP(), last_seen = UTC_TIMESTAMP()");
		} else {
			$stmt = $database->prepare("INSERT INTO sync_daemon (id, started, last_seen) VALUES (1, UTC_TIMESTAMP(), UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_seen = UTC_TIMESTAMP()");
		}
		$stmt->execute();
		$stmt->close();
	}

	/**
	* @return int|null seconds since the daemon was last seen, null if that is not known (it never ran, or
	*                  the table cannot be read)
	*/
	public static function seconds_since_seen() {
		global $database;
		if(self::$seconds_cache !== false) return self::$seconds_cache;
		self::$seconds_cache = null;
		try {
			$stmt = $database->prepare("SELECT TIMESTAMPDIFF(SECOND, last_seen, UTC_TIMESTAMP()) FROM sync_daemon WHERE id = 1");
			$stmt->execute();
			$row = $stmt->get_result()->fetch_row();
			$stmt->close();
			if($row && !is_null($row[0])) self::$seconds_cache = (int)$row[0];
		} catch(mysqli_sql_exception $e) {
			// A page must not fail because of this
		}
		return self::$seconds_cache;
	}

	/**
	* @return bool false if the daemon has not been seen for too long
	*/
	public static function is_running() {
		$seconds = self::seconds_since_seen();
		return !is_null($seconds) && $seconds <= self::STALE_AFTER;
	}

	/**
	* @return string|null what to tell the reader of a page if the daemon is not running, as plain text
	*/
	public static function warning() {
		if(self::is_running()) return null;
		$seconds = self::seconds_since_seen();
		if(is_null($seconds)) {
			$since = 'It has not been seen since this version was installed.';
		} elseif($seconds < 7200) {
			$since = 'It was last seen '.max(1, (int)round($seconds / 60)).' minutes ago.';
		} elseif($seconds < 172800) {
			$since = 'It was last seen '.(int)round($seconds / 3600).' hours ago.';
		} else {
			$since = 'It was last seen '.(int)round($seconds / 86400).' days ago.';
		}
		return "The sync daemon of SSH Key Authority is not running. {$since} Until it runs again, no change is synced to any server and every sync stays pending.";
	}
}
