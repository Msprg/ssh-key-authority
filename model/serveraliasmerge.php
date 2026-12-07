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
 * Turns a server entry into an alias of another entry ("Add as alias of ..." on the server page).
 *
 * Two entries for one machine cannot both be synced: each sync owns the whole key directory and removes the
 * files it does not know, so the sync refuses both ("Multiple hosts with same IP address" / "... same host
 * key"). The way out is one entry that knows both names. This class moves what the entry that goes (the
 * duplicate) holds to the entry that stays (the keeper), records the name of the duplicate as an alias of
 * the keeper and removes the duplicate:
 *
 * - An account that only the duplicate has moves as it is. It keeps its identity (entity), so its access
 *   rules in both directions, group memberships, keys, leaders and log move with it.
 * - An account that both have is combined into the account of the keeper: rules, memberships, leaders and
 *   keys that the keeper's account lacks are moved to it, with who granted them and when, and with their
 *   options. Where both have a rule for the same source, the rule of the keeper stays as it is.
 * - Leaders, notes and the log of the duplicate go to the keeper. Settings are those of the keeper.
 *
 * plan() says what execute() would do and changes nothing; the page shows it before anybody confirms.
 * execute() does all of it in one transaction, or nothing.
 */
class ServerAliasMerge {
	/** @var Server the entry that becomes an alias and goes */
	private $duplicate;
	/** @var Server the entry that stays */
	private $keeper;
	private $database;

	public function __construct(Server $duplicate, Server $keeper) {
		global $database;
		if(is_null($duplicate->id) || is_null($keeper->id)) throw new InvalidArgumentException('Both servers must be in the directory');
		if($duplicate->id == $keeper->id) throw new InvalidArgumentException('A server cannot be an alias of itself');
		$this->duplicate = $duplicate;
		$this->keeper = $keeper;
		$this->database = $database;
	}

	/**
	 * @return array[] rows of a query
	 */
	private function rows(string $sql, string $types = '', array $params = array()): array {
		$stmt = $this->database->prepare($sql);
		if($types !== '') $stmt->bind_param($types, ...$params);
		$stmt->execute();
		$result = $stmt->get_result();
		$rows = array();
		while($row = $result->fetch_assoc()) $rows[] = $row;
		$stmt->close();
		return $rows;
	}

	/**
	 * @return int number of rows changed
	 */
	private function run(string $sql, string $types = '', array $params = array()): int {
		$stmt = $this->database->prepare($sql);
		if($types !== '') $stmt->bind_param($types, ...$params);
		$stmt->execute();
		$affected = $stmt->affected_rows;
		$stmt->close();
		return $affected;
	}

	/**
	 * @return array[] accounts of a server by name: entity_id, name, active, sync_status. All of them, also
	 * inactive ones and ones that were only proposed in an access request.
	 */
	private function accounts(Server $server): array {
		$accounts = array();
		foreach($this->rows("SELECT entity_id, name, active, sync_status FROM server_account WHERE server_id = ? ORDER BY name", 'd', array($server->id)) as $row) {
			$accounts[$row['name']] = $row;
		}
		return $accounts;
	}

	/**
	 * Whether an account is in effect: it exists for the sync (not removed, not merely asked for in an access
	 * request). The same test as account_gets_keyfile() in keyfile_common.php.
	 */
	private static function live(array $account): bool {
		return $account['active'] && $account['sync_status'] != 'proposed';
	}

	/**
	 * Name an entity the way events do ("user:uid", "group:name", "account:name@host").
	 */
	private function participant($entity_id): string {
		$rows = $this->rows("
			SELECT user.uid, `group`.name AS group_name, server_account.name AS account_name, server.hostname
			FROM entity
			LEFT JOIN user ON user.entity_id = entity.id
			LEFT JOIN `group` ON `group`.entity_id = entity.id
			LEFT JOIN server_account ON server_account.entity_id = entity.id
			LEFT JOIN server ON server.id = server_account.server_id
			WHERE entity.id = ?", 'd', array($entity_id));
		if(empty($rows)) return 'unknown:'.$entity_id;
		$row = $rows[0];
		if(!is_null($row['uid'])) return 'user:'.$row['uid'];
		if(!is_null($row['group_name'])) return 'group:'.$row['group_name'];
		if(!is_null($row['account_name'])) return 'account:'.$row['account_name'].'@'.$row['hostname'];
		return 'unknown:'.$entity_id;
	}

	/**
	 * What combining an account of the duplicate into the account of the same name on the keeper moves.
	 *
	 * @return array with lists of what moves: 'rules_to' and 'rules_from' (access rows: id, other),
	 * 'groups' (group_member rows: id, group), 'leaders' (entity ids), 'keys' (public_key rows: id,
	 * fingerprint), the counts of what the keeper's account has already ('same_rules', 'same_keys') and
	 * 'same' (the entities on the other side of the rules that both have)
	 */
	private function combination($from_id, $to_id): array {
		$plan = array('rules_to' => array(), 'rules_from' => array(), 'groups' => array(), 'leaders' => array(), 'keys' => array(), 'same_rules' => 0, 'same_keys' => 0, 'own_rules' => 0, 'same' => array());
		// Rules that grant access to the account. A rule between the two accounts themselves has no place
		// on one account and is dropped.
		foreach($this->rows("
			SELECT a.id, a.source_entity_id AS other, (SELECT COUNT(*) FROM access k WHERE k.dest_entity_id = ? AND k.source_entity_id = a.source_entity_id) AS there
			FROM access a WHERE a.dest_entity_id = ?", 'dd', array($to_id, $from_id)) as $row) {
			if($row['other'] == $to_id || $row['other'] == $from_id) { $plan['own_rules']++; continue; }
			if($row['there'] > 0) { $plan['same_rules']++; $plan['same'][] = $row['other']; continue; }
			$plan['rules_to'][] = $row;
		}
		// Rules in which the account is the one that is granted access elsewhere
		foreach($this->rows("
			SELECT a.id, a.dest_entity_id AS other, (SELECT COUNT(*) FROM access k WHERE k.source_entity_id = ? AND k.dest_entity_id = a.dest_entity_id) AS there
			FROM access a WHERE a.source_entity_id = ?", 'dd', array($to_id, $from_id)) as $row) {
			if($row['other'] == $to_id || $row['other'] == $from_id) { $plan['own_rules']++; continue; }
			if($row['there'] > 0) { $plan['same_rules']++; $plan['same'][] = $row['other']; continue; }
			$plan['rules_from'][] = $row;
		}
		foreach($this->rows("
			SELECT m.id, m.`group` FROM group_member m
			WHERE m.entity_id = ? AND NOT EXISTS (SELECT 1 FROM group_member k WHERE k.entity_id = ? AND k.`group` = m.`group`)", 'dd', array($from_id, $to_id)) as $row) {
			$plan['groups'][] = $row;
		}
		foreach($this->rows("
			SELECT a.admin FROM entity_admin a
			WHERE a.entity_id = ? AND NOT EXISTS (SELECT 1 FROM entity_admin k WHERE k.entity_id = ? AND k.admin = a.admin)", 'dd', array($from_id, $to_id)) as $row) {
			$plan['leaders'][] = $row['admin'];
		}
		// Keys of the account itself. A key counts as the same by its content, whatever its comment says;
		// keys that were deleted move along as the history they are.
		foreach($this->rows("
			SELECT p.id, p.fingerprint_md5 AS fingerprint, p.deletion_date,
				(SELECT COUNT(*) FROM public_key k WHERE k.entity_id = ? AND k.type = p.type AND k.keydata = p.keydata AND (k.deletion_date IS NULL) = (p.deletion_date IS NULL)) AS there
			FROM public_key p WHERE p.entity_id = ?", 'dd', array($to_id, $from_id)) as $row) {
			if($row['there'] > 0) { $plan['same_keys']++; continue; }
			$plan['keys'][] = $row;
		}
		return $plan;
	}

	/**
	 * What execute() would do, for the confirmation page. Changes nothing.
	 *
	 * @return array with
	 *  'moved'     string[]  names of accounts that move as they are
	 *  'combined'  array[]   per account that both have: name, rules, groups, leaders, keys (counts of what
	 *                        moves), same_rules, same_keys (what the keeper has already), own_rules (rules between
	 *                        the two accounts themselves, which are dropped), reactivated
	 *                        (true if the account is not in effect on the keeper, removed or only asked
	 *                        for: it is in use on the machine, so it is made active)
	 *  'dropped'   string[]  names of accounts that both have and that are not in effect on the duplicate
	 *                        (removed there, or only asked for): nothing of them is taken over
	 *  'leaders'   string[]  leaders the keeper gets ("user:uid" / "group:name")
	 *  'notes'     int       notes that move
	 *  'aliases'   string[]  names the keeper gets: the hostname of the duplicate and its aliases
	 *  'settings'  array[]   settings in which the two differ: label, keeper, duplicate
	 *  'warnings'  string[]  what the person should know before confirming
	 */
	public function plan(): array {
		$plan = array('moved' => array(), 'combined' => array(), 'dropped' => array(), 'leaders' => array(), 'notes' => 0, 'aliases' => array(), 'settings' => array(), 'warnings' => array());
		$kept = $this->accounts($this->keeper);
		foreach($this->accounts($this->duplicate) as $name => $account) {
			if(!isset($kept[$name])) {
				if(self::live($account)) $plan['moved'][] = $name;
				continue;
			}
			if(!self::live($account)) {
				// Removed from the duplicate, or only asked for: what it still carries is not in effect
				// and must not come into effect by being moved
				$plan['dropped'][] = $name;
				continue;
			}
			$combination = $this->combination($account['entity_id'], $kept[$name]['entity_id']);
			$plan['combined'][] = array(
				'name' => $name,
				'rules' => count($combination['rules_to']) + count($combination['rules_from']),
				'groups' => count($combination['groups']),
				'leaders' => count($combination['leaders']),
				'keys' => count(array_filter($combination['keys'], function($key) { return is_null($key['deletion_date']); })),
				'same_rules' => $combination['same_rules'],
				'same_keys' => $combination['same_keys'],
				'own_rules' => $combination['own_rules'],
				'reactivated' => !self::live($kept[$name]),
			);
		}
		foreach($this->rows("
			SELECT d.entity_id FROM server_admin d
			WHERE d.server_id = ? AND NOT EXISTS (SELECT 1 FROM server_admin k WHERE k.server_id = ? AND k.entity_id = d.entity_id)", 'dd', array($this->duplicate->id, $this->keeper->id)) as $row) {
			$plan['leaders'][] = $this->participant($row['entity_id']);
		}
		$plan['notes'] = (int)$this->rows("SELECT COUNT(*) AS notes FROM server_note WHERE server_id = ?", 'd', array($this->duplicate->id))[0]['notes'];
		$plan['aliases'] = array_merge(array($this->duplicate->hostname), $this->duplicate->list_aliases());
		$labels = array('port' => 'SSH port', 'jumphosts' => 'Jumphosts', 'key_management' => 'Key management', 'authorization' => 'Accounts', 'key_scan' => 'Key supervision', 'custom_keys' => 'Custom keys', 'history_username_env_mode' => 'History username variable');
		foreach($labels as $field => $label) {
			if((string)$this->keeper->{$field} !== (string)$this->duplicate->{$field}) {
				$plan['settings'][] = array('label' => $label, 'keeper' => (string)$this->keeper->{$field}, 'duplicate' => (string)$this->duplicate->{$field});
			}
		}
		if($this->keeper->key_management == 'keys' && $this->duplicate->key_management != 'keys') {
			$plan['warnings'][] = "Keys on {$this->duplicate->hostname} are not managed by SSH Key Authority, so its accounts and access rules have no effect today. On {$this->keeper->hostname} they do: what is listed below starts to grant access with the next sync.";
		}
		if($this->keeper->key_management != 'keys' && $this->duplicate->key_management == 'keys') {
			$plan['warnings'][] = "Keys on {$this->duplicate->hostname} are managed by SSH Key Authority, those on {$this->keeper->hostname} are not. Afterwards there is only {$this->keeper->hostname}, and no keys are distributed to the machine until its key management is changed.";
		}
		$ldap_options = (int)$this->rows("SELECT COUNT(*) AS options FROM server_ldap_access_option WHERE server_id = ?", 'd', array($this->duplicate->id))[0]['options'];
		if($ldap_options > 0) {
			$plan['warnings'][] = "The access options for LDAP accounts that are set on {$this->duplicate->hostname} are not taken over; those of {$this->keeper->hostname} apply.";
		}
		foreach($plan['combined'] as $account) {
			if($account['reactivated']) {
				$plan['warnings'][] = "The account {$account['name']} is not in use on {$this->keeper->hostname} (it was removed there, or only asked for) but is in use on {$this->duplicate->hostname}. It is made active on {$this->keeper->hostname}, with the access rules it still has there.";
			}
		}
		return $plan;
	}

	/**
	 * Move everything to the keeper, make the names of the duplicate aliases of the keeper and remove the
	 * duplicate. Everything or nothing: on an error the transaction is rolled back and the error is thrown.
	 * A sync of the keeper is queued at the end.
	 *
	 * @return array the plan as it was carried out, see plan()
	 */
	public function execute(): array {
		global $server_dir, $deferred_syslog;
		// Events go to syslog when they are certain: after the commit, and not at all after a rollback
		$deferred_syslog = array();
		$touched = array();
		$plan = array();
		try {
		$server_dir->with_name_lock(function() use ($server_dir, &$plan, &$touched) {
		$this->database->begin_transaction();
		try {
			// Both rows are locked and read again: what the caller holds may be minutes old
			$locked = $this->rows("SELECT id, hostname, deleted FROM server WHERE id IN (?, ?) ORDER BY id FOR UPDATE", 'dd', array($this->duplicate->id, $this->keeper->id));
			if(count($locked) != 2) throw new ServerNotFoundException('One of the servers does not exist any more');
			foreach($locked as $row) {
				if($row['deleted']) throw new ServerNotFoundException('One of the servers does not exist any more');
			}
			$this->duplicate = $server_dir->get_server_by_id($this->duplicate->id);
			$this->keeper = $server_dir->get_server_by_id($this->keeper->id);
			if($this->duplicate->key_management == 'decommissioned' || $this->keeper->key_management == 'decommissioned') {
				// Combined with an entry in use, "remove all keys from this machine" would either be
				// carried out on it or be forgotten; the page asks for the key management to be changed first
				throw new InvalidArgumentException('A decommissioned server cannot be combined with another one');
			}
			$plan = $this->plan();
			$duplicate_name = $this->duplicate->hostname;
			$keeper_name = $this->keeper->hostname;
			$kept = $this->accounts($this->keeper);
			foreach($this->accounts($this->duplicate) as $name => $account) {
				if(isset($kept[$name])) {
					$this->combine_account($account, $kept[$name], $duplicate_name);
					$touched[] = $kept[$name]['entity_id'];
				} else {
					$this->move_account($account, $duplicate_name, $keeper_name);
					$touched[] = $account['entity_id'];
				}
			}
			foreach($this->rows("
				SELECT d.entity_id FROM server_admin d
				WHERE d.server_id = ? AND NOT EXISTS (SELECT 1 FROM server_admin k WHERE k.server_id = ? AND k.entity_id = d.entity_id)", 'dd', array($this->duplicate->id, $this->keeper->id)) as $row) {
				$this->run("INSERT INTO server_admin SET server_id = ?, entity_id = ?", 'dd', array($this->keeper->id, $row['entity_id']));
				$this->keeper->log(array('action' => 'Administrator add', 'value' => $this->participant($row['entity_id'])), LOG_WARNING);
			}
			$this->run("UPDATE server_note SET server_id = ? WHERE server_id = ?", 'dd', array($this->keeper->id, $this->duplicate->id));
			// The log of the duplicate goes on as part of the log of the keeper; the entry written below
			// says from when on the two are one
			$this->run("UPDATE server_event SET server_id = ? WHERE server_id = ?", 'dd', array($this->keeper->id, $this->duplicate->id));
			$this->run("UPDATE server_alias SET server_id = ? WHERE server_id = ?", 'dd', array($this->keeper->id, $this->duplicate->id));
			// Removing the entry takes along what belongs to the entry and not to the machine: pending sync
			// requests, collected facts, where external keys were seen and its LDAP access options
			$this->run("DELETE FROM server WHERE id = ?", 'd', array($this->duplicate->id));
			$this->run("INSERT INTO server_alias SET server_id = ?, hostname = ?", 'ds', array($this->keeper->id, $duplicate_name));
			$this->keeper->log(array(
				'action' => 'Alias add',
				'value' => $duplicate_name,
				'merged' => 'yes',
				'accounts_moved' => implode(' ', $plan['moved']),
				'accounts_combined' => implode(' ', array_map(function($account) { return $account['name']; }, $plan['combined'])),
			), LOG_WARNING);
			$this->database->commit();
		} catch(Throwable $e) {
			$this->database->rollback();
			throw $e;
		}
		});
		} catch(Throwable $e) {
			$deferred_syslog = null;
			throw $e;
		}
		$lines = $deferred_syslog;
		$deferred_syslog = null;
		foreach($lines as $line) keys_syslog($line[0], $line[1]);
		$this->keeper->sync_access();
		// The accounts that moved or took something over may be granted access elsewhere, by a rule of
		// their own or through a group: the key files there name them and carry their keys
		$seen = array();
		foreach($touched as $entity_id) {
			try {
				(new ServerAccount($entity_id))->sync_remote_access($seen);
			} catch(Throwable $e) {
				error_log("Could not queue the syncs that follow from combining servers: ".$e->getMessage());
			}
		}
		return $plan;
	}

	/**
	 * An account that only the duplicate has: it moves as it is.
	 */
	private function move_account(array $account, string $duplicate_name, string $keeper_name) {
		// What the sync said about it concerned the other entry
		$status = $account['sync_status'] == 'proposed' ? 'proposed' : 'not synced yet';
		$this->run("UPDATE server_account SET server_id = ?, sync_status = ? WHERE entity_id = ?", 'dsd', array($this->keeper->id, $status, $account['entity_id']));
		$moved = new ServerAccount($account['entity_id']);
		$moved->log(array('action' => 'Account move', 'value' => $duplicate_name, 'to' => $keeper_name), LOG_WARNING);
		if($account['active']) $this->keeper->log(array('action' => 'Account add', 'value' => $account['name']));
	}

	/**
	 * An account that both have: what the account of the keeper lacks is moved to it, then the account of
	 * the duplicate is removed.
	 */
	private function combine_account(array $from, array $to, string $duplicate_name) {
		$target = new ServerAccount($to['entity_id']);
		if(!self::live($from)) {
			// Not in effect on the duplicate: its rules, memberships, leaders and keys go with it. Open
			// requests and its log stay, on the account that remains.
			$this->run("UPDATE IGNORE access_request SET dest_entity_id = ? WHERE dest_entity_id = ? AND source_entity_id <> ?", 'ddd', array($to['entity_id'], $from['entity_id'], $to['entity_id']));
			$this->run("UPDATE entity_event SET entity_id = ? WHERE entity_id = ?", 'dd', array($to['entity_id'], $from['entity_id']));
			$target->log(array('action' => 'Account merge', 'value' => $duplicate_name, 'taken' => 'nothing'));
			$this->run("DELETE FROM entity WHERE id = ?", 'd', array($from['entity_id']));
			return;
		}
		$combination = $this->combination($from['entity_id'], $to['entity_id']);
		if(!self::live($to)) {
			// In use on the machine according to the entry that goes: left removed (or merely asked for)
			// here, the keys of that account would be taken off the machine with the next sync
			$this->run("UPDATE server_account SET active = 1, sync_status = 'not synced yet' WHERE entity_id = ?", 'd', array($to['entity_id']));
			if(!$to['active']) $this->keeper->log(array('action' => 'Account add', 'value' => $to['name']));
		}
		foreach($combination['rules_to'] as $rule) {
			$this->run("UPDATE access SET dest_entity_id = ? WHERE id = ?", 'dd', array($to['entity_id'], $rule['id']));
			$target->log(array('action' => 'Access add', 'value' => $this->participant($rule['other'])), LOG_WARNING);
		}
		foreach($combination['rules_from'] as $rule) {
			$this->run("UPDATE access SET source_entity_id = ? WHERE id = ?", 'dd', array($to['entity_id'], $rule['id']));
			$this->log_on_entity($rule['other'], array('action' => 'Access add', 'value' => "account:{$to['name']}@{$this->keeper->hostname}"));
		}
		foreach($combination['groups'] as $membership) {
			$this->run("UPDATE group_member SET entity_id = ? WHERE id = ?", 'dd', array($to['entity_id'], $membership['id']));
			$this->log_on_entity($membership['group'], array('action' => 'Member add', 'value' => "account:{$to['name']}@{$this->keeper->hostname}"));
		}
		foreach($combination['leaders'] as $leader) {
			$this->run("INSERT INTO entity_admin SET entity_id = ?, admin = ?", 'dd', array($to['entity_id'], $leader));
			$target->log(array('action' => 'Administrator add', 'value' => $this->participant($leader)), LOG_WARNING);
		}
		foreach($combination['keys'] as $key) {
			$this->run("UPDATE public_key SET entity_id = ? WHERE id = ?", 'dd', array($to['entity_id'], $key['id']));
			if(is_null($key['deletion_date'])) $target->log(array('action' => 'Pubkey add', 'value' => (string)$key['fingerprint']), LOG_WARNING);
		}
		// Requests that are still open: asked again of the account that stays, unless it has the same one
		$this->run("UPDATE IGNORE access_request SET dest_entity_id = ? WHERE dest_entity_id = ? AND source_entity_id <> ?", 'ddd', array($to['entity_id'], $from['entity_id'], $to['entity_id']));
		$this->run("UPDATE IGNORE access_request SET source_entity_id = ? WHERE source_entity_id = ? AND dest_entity_id <> ?", 'ddd', array($to['entity_id'], $from['entity_id'], $to['entity_id']));
		// The log of the account that goes is kept as part of the log of the one that stays
		$this->run("UPDATE entity_event SET entity_id = ? WHERE entity_id = ?", 'dd', array($to['entity_id'], $from['entity_id']));
		// A rule that both had stays as it is here; the one of the duplicate goes, with its options
		$target->log(array('action' => 'Account merge', 'value' => $duplicate_name, 'kept_own' => implode(' ', array_map(array($this, 'participant'), $combination['same']))), LOG_WARNING);
		// Removes the account with what was not moved: rules and memberships the other account has too
		$this->run("DELETE FROM entity WHERE id = ?", 'd', array($from['entity_id']));
	}

	/**
	 * Write an event to the log of a group or an account that an access rule or a membership points at.
	 */
	private function log_on_entity($entity_id, array $details) {
		$rows = $this->rows("
			SELECT (SELECT COUNT(*) FROM `group` WHERE entity_id = entity.id) AS is_group,
				(SELECT COUNT(*) FROM server_account WHERE entity_id = entity.id) AS is_account
			FROM entity WHERE id = ?", 'd', array($entity_id));
		if(empty($rows)) return;
		if($rows[0]['is_group']) {
			(new Group($entity_id))->log($details, LOG_WARNING);
		} elseif($rows[0]['is_account']) {
			(new ServerAccount($entity_id))->log($details, LOG_WARNING);
		}
	}
}
