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
* The actions of "Bulk action for servers": one operation applied to a list of servers.
*
* Every action goes through the same model methods as the page of a single server or account, so events,
* mails and syncs are the same as if the administrator had done it server by server. Each returns one result
* per server: array('server' => Server, 'outcome' => 'changed' | 'skipped' | 'failed', 'detail' => string).
*
* With $dry_run nothing is written and the results say what would happen; the confirmation page shows them.
* The real run decides again for each server, so what changed in between is reported as it is then.
*/
class ServerBulkAction {
	const CHANGED = 'changed';
	const SKIPPED = 'skipped';
	const FAILED = 'failed';

	/**
	* The key management modes a server can be set to, with the wording of the server settings
	*/
	const KEY_MANAGEMENT_MODES = array(
		'keys' => 'SSH keys managed and synced by SSH Key Authority',
		'none' => 'Disabled - server has no key management',
		'other' => 'Disabled - SSH keys managed by another system',
		'decommissioned' => 'Disabled - server has been decommissioned (remove all user access keys)',
	);

	private static function result(Server $server, string $outcome, string $detail): array {
		return array('server' => $server, 'outcome' => $outcome, 'detail' => $detail);
	}

	/**
	* Run one step for every server. A step that throws fails that server only; the others are still done.
	* @param array $servers Server objects
	* @param callable $step function(Server): array(outcome, detail)
	* @return array of results
	*/
	private static function each_server(array $servers, callable $step): array {
		$results = array();
		foreach($servers as $server) {
			try {
				list($outcome, $detail) = $step($server);
			} catch(Exception $e) {
				error_log("Bulk action failed for server {$server->hostname}: ".get_class($e).": ".$e->getMessage());
				$outcome = self::FAILED;
				$detail = $e instanceof AccountNameInvalid ? $e->getMessage() : 'An error occurred; see the error log';
			}
			$results[] = self::result($server, $outcome, $detail);
		}
		return $results;
	}

	/**
	* Queue a sync of each server, like "Sync now" on the server page.
	*/
	public static function sync(array $servers): array {
		return self::each_server($servers, function(Server $server) {
			if($server->key_management != 'keys') {
				return array(self::SKIPPED, 'Keys are not managed by SSH Key Authority');
			}
			if($server->sync_access()) {
				return array(self::CHANGED, 'Sync queued');
			}
			return array(self::SKIPPED, 'A sync is waiting to be run already');
		});
	}

	/**
	* Add a leader to each server. One mail lists the servers (sent by the caller).
	*/
	public static function add_leader(array $servers, Entity $entity): array {
		return self::each_server($servers, function(Server $server) use($entity) {
			if($server->add_admin($entity, false)) {
				return array(self::CHANGED, 'Leader added');
			}
			return array(self::SKIPPED, 'Is a leader already');
		});
	}

	/**
	* Remove a leader from each server.
	*/
	public static function delete_leader(array $servers, Entity $entity): array {
		return self::each_server($servers, function(Server $server) use($entity) {
			if($server->delete_admin($entity)) {
				return array(self::CHANGED, 'Leader removed');
			}
			return array(self::SKIPPED, 'Is not a leader');
		});
	}

	/**
	* Change settings of each server. Only the settings given are touched.
	* @param array $servers Server objects
	* @param array $settings any of 'key_management' (string), 'port' (int), 'jumphosts' (string, '' for none); validated by the caller
	* @param bool $dry_run true to only say what would change
	*/
	public static function change_settings(array $servers, array $settings, bool $dry_run = false): array {
		return self::each_server($servers, function(Server $server) use($settings, $dry_run) {
			$changes = array();
			$port_changed = false;
			if(isset($settings['key_management']) && $server->key_management != $settings['key_management']) {
				$changes[] = "key management: {$server->key_management} → {$settings['key_management']}";
				if(!$dry_run) $server->key_management = $settings['key_management'];
			}
			if(isset($settings['port']) && intval($server->port) !== $settings['port']) {
				$changes[] = "port: {$server->port} → {$settings['port']}";
				$port_changed = true;
				if(!$dry_run) $server->port = $settings['port'];
			}
			if(isset($settings['jumphosts']) && (string)$server->jumphosts !== $settings['jumphosts']) {
				$changes[] = 'jumphosts: '.($server->jumphosts == '' ? '(none)' : $server->jumphosts).' → '.($settings['jumphosts'] == '' ? '(none)' : $settings['jumphosts']);
				if(!$dry_run) $server->jumphosts = $settings['jumphosts'];
			}
			if(count($changes) == 0) {
				return array(self::SKIPPED, 'Has these settings already');
			}
			if(!$dry_run) {
				// Logs each setting and queues a sync where the change calls for one
				$server->update();
				if($port_changed && ($server->key_management == 'keys' || $server->key_management == 'decommissioned')) {
					// The sync is what finds out whether the server answers on the new port
					$server->sync_access();
				}
			}
			return array(self::CHANGED, implode('; ', $changes));
		});
	}

	/**
	* Add a login account to each server.
	* @param array $servers Server objects
	* @param string $account_name name of the account
	*/
	public static function add_account(array $servers, string $account_name): array {
		return self::each_server($servers, function(Server $server) use($account_name) {
			$existing = self::find_account($server, $account_name);
			if(!is_null($existing) && $existing->active) {
				return array(self::SKIPPED, 'Has this account already');
			}
			$account = new ServerAccount;
			$account->name = $account_name;
			$server->add_account($account);
			return array(self::CHANGED, is_null($existing) ? 'Account added' : 'Account added again (it had been deleted)');
		});
	}

	/**
	* Grant a user or group access to the account of that name on each server.
	* @param array $servers Server objects
	* @param string $account_name name of the account access is granted to
	* @param Entity $entity User or Group that gets access
	* @param array $access_options AccessOption objects for the new rules
	* @param bool $create_account true to add the account to servers that do not have it
	* @param bool $dry_run true to only say what would change
	*/
	public static function grant_access(array $servers, string $account_name, Entity $entity, array $access_options, bool $create_account, bool $dry_run = false): array {
		return self::each_server($servers, function(Server $server) use($account_name, $entity, $access_options, $create_account, $dry_run) {
			$account = self::find_account($server, $account_name);
			$created = false;
			if(is_null($account) || !$account->active) {
				if(!$create_account) {
					return array(self::SKIPPED, 'Has no account '.$account_name);
				}
				$created = true;
				if(!$dry_run) {
					$account = new ServerAccount;
					$account->name = $account_name;
					$server->add_account($account);
				}
			}
			if(!$created || !$dry_run) {
				foreach($account->list_access() as $access) {
					if($access->source_entity_id == $entity->entity_id) {
						return array($created ? self::CHANGED : self::SKIPPED, $created ? 'Account added; it had this access rule already' : 'Has this access already');
					}
				}
			}
			if(!$dry_run) {
				$account->add_access($entity, $access_options);
			}
			return array(self::CHANGED, $created ? 'Account added and access granted' : 'Access granted');
		});
	}

	/**
	* Remove the direct access rule of an entity to the account of that name on each server.
	* @param array $servers Server objects
	* @param string $account_name name of the account
	* @param Entity $entity User, Group or ServerAccount whose rule is removed
	* @param bool $dry_run true to only say what would change
	*/
	public static function revoke_access(array $servers, string $account_name, Entity $entity, bool $dry_run = false): array {
		return self::each_server($servers, function(Server $server) use($account_name, $entity, $dry_run) {
			$account = self::find_account($server, $account_name);
			if(is_null($account) || !$account->active) {
				return array(self::SKIPPED, 'Has no account '.$account_name);
			}
			foreach($account->list_access() as $access) {
				if($access->source_entity_id == $entity->entity_id) {
					if(!$dry_run) $account->delete_access($access);
					return array(self::CHANGED, 'Access rule removed');
				}
			}
			return array(self::SKIPPED, 'Has no such access rule');
		});
	}

	/**
	* The direct access rules on the active accounts of the servers, one entry per source and account name.
	* These are the rules as stored, to pick one for removal: not who has access (groups are not expanded).
	* @param array $servers Server objects
	* @return array of array('entity' => Entity, 'account' => string, 'servers' => int)
	*/
	public static function list_access_rules(array $servers): array {
		$rules = array();
		foreach($servers as $server) {
			foreach($server->list_accounts() as $account) {
				foreach($account->list_access() as $access) {
					$key = $access->source_entity_id.'/'.$account->name;
					if(isset($rules[$key])) {
						$rules[$key]['servers']++;
					} else {
						$rules[$key] = array('entity' => $access->source_entity, 'account' => $account->name, 'servers' => 1);
					}
				}
			}
		}
		return array_values($rules);
	}

	/**
	* @return ServerAccount|null the account of that name, active or not, or null if the server never had one
	*/
	private static function find_account(Server $server, string $account_name) {
		try {
			return $server->get_account_by_name($account_name);
		} catch(ServerAccountNotFoundException $e) {
			return null;
		}
	}
}
