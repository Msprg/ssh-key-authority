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
 * What the supervision of external keys (scripts/supervise_external_keys.php) stored about a server, taken
 * apart by how much it matters. The stored text (server.key_supervision_error) is one finding per line, and a
 * line says by how it starts what kind of finding it is:
 *
 * - "Not scanned: ..." - the server could not be reached in the last run, so nothing on it was looked at.
 *   The sync connects in the same way, so its status usually says so already.
 * - "Limited: ..." - the scan ran, but the keys-sync user may not look at everything (home directories,
 *   sshd configuration). That is how the target server is set up and stays that way until somebody decides
 *   otherwise; it is not something that went wrong.
 * - anything else - a problem: something is wrong on the server or with the scan, and somebody should look.
 *
 * Only problems are shown as errors. On an installation where keys-sync is an ordinary user nearly every
 * server has a "Limited" line, and marking them all red buried the few servers that do need attention.
 */
class SupervisionReport {
	const NOT_SCANNED = 'Not scanned: ';
	const LIMITED = 'Limited: ';
	/** Start of the problem line for a scan that broke off on a server that was reached */
	const SCAN_FAILED = 'Scan failed: ';
	/** Start of the problem line for a status file that could not be written (Server::update_status_file()) */
	const STATUS_FILE_FAILED = 'Could not save status info in ';
	/** Start of what releases before 1.7 stored for any run that failed, a failed connection included */
	const LEGACY_FAILED = 'Exception while reading keys';

	/** @var string[] Lines that say what is wrong */
	public $problems = array();
	/** @var string[] Lines that say what the scan may not look at, without the prefix */
	public $limits = array();
	/** @var string[] Lines that say why the server was not scanned, without the prefix */
	public $not_scanned = array();
	/** @var bool Whether the text was written by a release that put findings in front of a "Not scanned" line */
	private $mixed_by_old_release = false;

	/**
	 * @param string|null $text The stored text (server.key_supervision_error), null if nothing is stored
	 */
	public function __construct($text) {
		if(is_null($text)) return;
		// The list the last line went to: an indented line continues the line before it
		$last = null;
		foreach(explode("\n", $text) as $line) {
			$line = rtrim($line, "\r");
			if(trim($line) === '') continue;
			if(!is_null($last) && ($line[0] === ' ' || $line[0] === "\t")) {
				$this->{$last}[count($this->{$last}) - 1] .= "\n".$line;
			} elseif(strncmp($line, self::NOT_SCANNED, strlen(self::NOT_SCANNED)) === 0) {
				// Since 1.7.3 this line comes first. 1.7.0 and 1.7.1 put it behind what a scan that
				// broke off had noted until then
				if(!is_null($last) && $last !== 'not_scanned') $this->mixed_by_old_release = true;
				$this->not_scanned[] = substr($line, strlen(self::NOT_SCANNED));
				$last = 'not_scanned';
			} elseif(strncmp($line, self::LIMITED, strlen(self::LIMITED)) === 0) {
				$this->limits[] = substr($line, strlen(self::LIMITED));
				$last = 'limits';
			} else {
				$this->problems[] = $line;
				$last = 'problems';
			}
		}
	}

	/**
	 * The report stored for a server, or an empty one if the keys of the server are not managed (what is
	 * stored then is left over from the time they were).
	 */
	public static function of_server(Server $server): SupervisionReport {
		return new SupervisionReport($server->key_management == 'keys' ? $server->key_supervision_error : null);
	}

	public function has_problems(): bool {
		return count($this->problems) > 0;
	}

	public function is_limited(): bool {
		return count($this->limits) > 0;
	}

	public function was_not_scanned(): bool {
		return count($this->not_scanned) > 0;
	}

	public function is_empty(): bool {
		return !$this->has_problems() && !$this->is_limited() && !$this->was_not_scanned();
	}

	/**
	 * The problems as one text, a line each, for the status file on the target server and for monitoring.
	 * Limits are left out: a check that warns about them would warn on every server for ever.
	 *
	 * @return string|null null if there is no problem
	 */
	public function problem_text() {
		return $this->has_problems() ? implode("\n", $this->problems)."\n" : null;
	}

	/**
	 * @return string|null The limits as one text, a line each; null if there are none
	 */
	public function limit_text() {
		return $this->is_limited() ? implode("\n", $this->limits)."\n" : null;
	}

	/**
	 * Whether keys in authorized_keys files of this server may have gone unseen: the server was not scanned,
	 * or some of the files could not be read.
	 */
	public function may_have_missed_keys(): bool {
		if($this->was_not_scanned()) return true;
		foreach($this->limits as $limit) {
			if(strncmp($limit, 'cannot read ', 12) === 0) return true;
		}
		// Problems that mean the same: a scan that broke off, files unreadable for another reason than
		// permissions, and the texts of older releases until the next run replaces them
		foreach($this->problems as $problem) {
			foreach(array(self::SCAN_FAILED, 'Cannot read ', 'Could not read ', 'Failed to check if ', 'Exception while reading keys') as $start) {
				if(strncmp($problem, $start, strlen($start)) === 0) return true;
			}
		}
		return false;
	}

	/**
	 * The findings of the scan, a line each as stored: problems first, then the limits. Why a server was not
	 * scanned is not among them: that is a state of the connection, which the sync status records.
	 *
	 * @return string[]
	 */
	public function findings(): array {
		$findings = $this->problems;
		foreach($this->limits as $limit) $findings[] = self::LIMITED.$limit;
		return $findings;
	}

	/**
	 * What a run that did not get through keeps of this report: the findings of the last scan that did, as
	 * stored text. They are the best that is known about the server until a scan succeeds again, and putting
	 * them aside for one failed connection made the stored text (and the log) flip back and forth.
	 *
	 * Lines that say how one run went are not findings of a scan and are left out: a status file that could
	 * not be written (the run that reaches the server writes it again and says so itself), what old releases
	 * stored for a failed run, and an earlier "Scan failed" line when this run reports a scan failure of its
	 * own. A run that did not even connect keeps that line: nothing has shown yet that the scan works again.
	 *
	 * @param bool $scan_failed_now Whether the run that asks reached the server and broke off
	 */
	public function kept_text(bool $scan_failed_now): string {
		// Text of 1.7.0/1.7.1 for a scan that did not finish: what stands in it is not the result of a scan
		if($this->mixed_by_old_release) return '';
		$kept = array();
		foreach($this->findings() as $finding) {
			$skip = array(self::STATUS_FILE_FAILED, self::LEGACY_FAILED);
			if($scan_failed_now) $skip[] = self::SCAN_FAILED;
			foreach($skip as $start) {
				if(strncmp($finding, $start, strlen($start)) === 0) continue 2;
			}
			$kept[$finding] = true;
		}
		return empty($kept) ? '' : implode("\n", array_keys($kept))."\n";
	}

	/**
	 * What changed between two stored texts, for the log: the findings that are new and the ones that are no
	 * longer reported. The order of the lines and "Not scanned" lines do not count.
	 *
	 * @param string|null $old
	 * @param string|null $new
	 * @return array{added: string[], removed: string[]}
	 */
	public static function changes($old, $new): array {
		$before = (new SupervisionReport($old))->findings();
		$after = (new SupervisionReport($new))->findings();
		return array(
			'added' => array_values(array_diff($after, $before)),
			'removed' => array_values(array_diff($before, $after)),
		);
	}

	/**
	 * Whether the pages should say next to the sync status that this server was not scanned. They should not
	 * when the sync fails too: both connect in the same way, so the sync status names the reason already.
	 *
	 * @param string $sync_status The sync status of the server
	 */
	public function not_scanned_is_news($sync_status): bool {
		return $this->was_not_scanned() && $sync_status !== 'sync failure';
	}
}
