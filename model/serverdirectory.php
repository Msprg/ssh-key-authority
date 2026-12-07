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

/**
* Class for reading/writing to the list of Server objects in the database.
*/
class ServerDirectory extends DBDirectory {
	/**
	* Separates the leaders in the 'admins' field that list_servers() can include (ASCII unit separator).
	*/
	const ADMINS_SEPARATOR = "\x1f";

	/**
	* Take apart the 'admins' field that list_servers() adds to a server when asked to include 'admins'.
	* This is for showing the leaders in a list. It says nothing about who may manage the server.
	* @param string|null $admins value of the field
	* @return array of objects with the properties type ('user' or 'group'), name (uid or group name)
	* and active (false for a user that is no longer active)
	*/
	public static function parse_admins($admins) {
		$leaders = array();
		if(is_null($admins) || $admins === '') return $leaders;
		foreach(explode(self::ADMINS_SEPARATOR, $admins) as $admin) {
			if(strlen($admin) < 3 || $admin[1] != ':') continue;
			$leader = new StdClass;
			$leader->type = ($admin[0] == 'G' ? 'group' : 'user');
			$leader->name = substr($admin, 2);
			$leader->active = ($admin[0] != 'I');
			$leaders[] = $leader;
		}
		usort($leaders, function($a, $b) {
			// Leaders that can still act come first
			if($a->active != $b->active) return $a->active ? -1 : 1;
			return strnatcasecmp($a->name, $b->name);
		});
		return $leaders;
	}

	/**
	* Run something that claims a server name (a hostname or an alias) while nobody else can claim one.
	* That a name is the hostname of one entry or an alias of one, never both, spans two tables, so the
	* database cannot keep it; the check and the write have to happen under this lock.
	* @param callable $claim what to run
	* @return mixed what $claim returns
	*/
	public function with_name_lock(callable $claim) {
		$got = $this->database->query("SELECT GET_LOCK('ska_server_name', 15)")->fetch_row()[0];
		if($got != 1) throw new RuntimeException('Could not get the lock for server names');
		try {
			return $claim();
		} finally {
			$this->database->query("SELECT RELEASE_LOCK('ska_server_name')");
		}
	}

	/**
	* Create the new server in the database.
	* @param Server $server object to add
	* @throws ServerAlreadyExistsException if a server with that hostname already exists
	* @throws InvalidJumphostsException If the list of jumphosts is syntactically incorrect
	*/
	public function add_server(Server $server) {
		return $this->with_name_lock(function() use ($server) { $this->add_server_locked($server); });
	}

	private function add_server_locked(Server $server) {
		$hostname = $server->hostname;
		$port = $server->port;
		$key_scan = $server->key_scan;
		$jumphosts = $server->jumphosts;
		if (! Server::jumphosts_valid($jumphosts)) {
			throw new InvalidJumphostsException();
		}
		try {
			$known = $this->get_server_by_alias($hostname);
			// The machine is there already under another name; a second entry for it would collide
			throw new ServerAlreadyExistsException("Server {$hostname} already exists as an alias of {$known->hostname}");
		} catch(ServerNotFoundException $e) {
		}
		try {
			$stmt = $this->database->prepare("INSERT INTO server SET hostname = ?, port = ?, key_scan = ?, jumphosts = ?");
			$stmt->bind_param('sdss', $hostname, $port, $key_scan, $jumphosts);
			$stmt->execute();
			$server->id = $stmt->insert_id;
			$stmt->close();
			$server->log(array('action' => 'Server add'));
			$server->add_standard_accounts();
			$server->sync_access();
		} catch(mysqli_sql_exception $e) {
			if($e->getCode() == 1062) {
				// Duplicate entry
				throw new ServerAlreadyExistsException("Server {$server->hostname} already exists");
			} else {
				throw $e;
			}
		}
	}

	/**
	* Get a server from the database by its ID.
	* @param int $id of server
	* @return Server with specified ID
	* @throws ServerNotFoundException if no server with that ID exists
	*/
	public function get_server_by_id($server_id) {
		$stmt = $this->database->prepare("SELECT * FROM server WHERE id = ?");
		$stmt->bind_param('d', $server_id);
		$stmt->execute();
		$result = $stmt->get_result();
		if($row = $result->fetch_assoc()) {
			$server = new Server($row['id'], $row);
		} else {
			throw new ServerNotFoundException('Server does not exist.');
		}
		$stmt->close();
		return $server;
	}

	/**
	* Get a server from the database by its hostname.
	* @param string $hostname of server
	* @return Server with specified hostname
	* @throws ServerNotFoundException if no server with that hostname exists
	*/
	public function get_server_by_hostname($hostname) {
		$stmt = $this->database->prepare("SELECT * FROM server WHERE hostname = ?");
		$stmt->bind_param('s', $hostname);
		$stmt->execute();
		$result = $stmt->get_result();
		if($row = $result->fetch_assoc()) {
			$server = new Server($row['id'], $row);
		} else {
			throw new ServerNotFoundException('Server does not exist');
		}
		$stmt->close();
		return $server;
	}

	/**
	* Get the server that has the given name as an alias.
	* @param string $hostname alias to look for
	* @return Server that is also known under this name
	* @throws ServerNotFoundException if no server has this alias
	*/
	public function get_server_by_alias($hostname) {
		$stmt = $this->database->prepare("SELECT server.* FROM server_alias INNER JOIN server ON server.id = server_alias.server_id WHERE server_alias.hostname = ?");
		$stmt->bind_param('s', $hostname);
		$stmt->execute();
		$result = $stmt->get_result();
		$row = $result->fetch_assoc();
		$stmt->close();
		if(!$row) throw new ServerNotFoundException('Server does not exist');
		return new Server($row['id'], $row);
	}

	/**
	* Get a server by any of its names: its hostname or one of its aliases. This is for names that people
	* type or that stand in an address; what identifies an entry is its hostname.
	* @param string $name hostname or alias
	* @return Server known under this name
	* @throws ServerNotFoundException if no server is known under this name
	*/
	public function get_server_by_name($name) {
		try {
			return $this->get_server_by_hostname($name);
		} catch(ServerNotFoundException $e) {
			return $this->get_server_by_alias($name);
		}
	}

	/**
	* Get a server from the database by its uuid.
	* @param string $uuid of server
	* @return Server with specified uuid
	* @throws ServerNotFoundException if no server with that uuid exists
	*/
	public function get_server_by_uuid($uuid) {
		$stmt = $this->database->prepare("SELECT * FROM server WHERE uuid = ?");
		$stmt->bind_param('s', $uuid);
		$stmt->execute();
		$result = $stmt->get_result();
		if($row = $result->fetch_assoc()) {
			$server = new Server($row['id'], $row);
		} else {
			throw new ServerNotFoundException('Server does not exist');
		}
		$stmt->close();
		return $server;
	}

	/**
	* List all servers in the database.
	* @param array $include list of extra data to include in response
	* @param array $filter list of field/value pairs to filter results on
	* @return array of Server objects
	*/
	public function list_servers($include = array(), $filter = array()) {
		$fields = array("server.*");
		$joins = array();
		$where = array('!server.deleted');
		$params = array();
		$types = '';
		
		foreach($filter as $field => $value) {
			if ($value !== null) {
				switch($field) {
				case 'hostname':
					// A server is found by any of its names
					$where[] = "server.hostname REGEXP ? OR EXISTS (SELECT 1 FROM server_alias WHERE server_alias.server_id = server.id AND server_alias.hostname REGEXP ?)";
					$params[] = $value;
					$params[] = $value;
					$types .= 'ss';
					break;
				case 'ip_address':
				case 'host_key':
				case 'jumphosts':
				case 'port':
					$where[] = "server.$field = ?";
					$params[] = $value;
					$types .= 's';
					break;
				case 'admin':
					$where[] = "admin_search.entity_id = ? OR admin_search_members.entity_id = ?";
					$params[] = intval($value);
					$params[] = intval($value);
					$types .= 'ii';
					$joins['adminsearch'] = "LEFT JOIN server_admin AS admin_search ON admin_search.server_id = server.id";
					$joins['adminsearchmembers'] = "LEFT JOIN group_member AS admin_search_members ON admin_search_members.group = admin_search.entity_id";
					break;
				case 'authorization':
				case 'key_management':
				case 'sync_status':
					// For IN clauses with arrays, we need to build placeholders dynamically
					$placeholders = str_repeat('?,', count($value) - 1) . '?';
					$where[] = "server.$field IN ($placeholders)";
					foreach($value as $v) {
						$params[] = $v;
						$types .= 's';
					}
					break;
				case 'key_supervision_error':
					if ($value == "not-null") {
						$where[] = "server.key_supervision_error IS NOT NULL";
					}
					break;
				}
			}
		}
		foreach($include as $inc) {
			switch($inc) {
			case 'pending_requests':
				$fields[] = "COUNT(DISTINCT access_request.source_entity_id) AS pending_requests";
				$joins['accounts'] = "LEFT JOIN server_account ON server_account.server_id = server.id";
				$joins['requests'] = "LEFT JOIN access_request ON access_request.dest_entity_id = server_account.entity_id";
				break;
			case 'aliases':
				// For display only: the other names of the server, separated by spaces (a name has none)
				$fields[] = "(SELECT GROUP_CONCAT(server_alias.hostname ORDER BY server_alias.hostname SEPARATOR ' ') FROM server_alias WHERE server_alias.server_id = server.id) AS aliases";
				break;
			case 'admins':
				// For display only, read with parse_admins(). A leader that is an inactive user is listed too
				// (type I): left out, the server would look as if nobody had been assigned to it. The names
				// are separated by a control character, since a group name may contain a comma.
				$separator = self::ADMINS_SEPARATOR;
				$fields[] = "GROUP_CONCAT(DISTINCT IF(user.uid IS NULL, CONCAT('G:', group.name), CONCAT(IF(user.active, 'U:', 'I:'), user.uid)) SEPARATOR '$separator') AS admins";
				$joins['admins'] = "LEFT JOIN server_admin ON server_admin.server_id = server.id";
				$joins['adminusers'] = "LEFT JOIN user ON user.entity_id = server_admin.entity_id";
				$joins['admingroups'] = "LEFT JOIN `group` ON group.entity_id = server_admin.entity_id";
				break;
			}
		}
		try {
			$stmt = $this->database->prepare("
				SELECT ".implode(", ", $fields)."
				FROM server ".implode(" ", $joins)."
				WHERE (".implode(") AND (", $where).")
				GROUP BY server.id
				ORDER BY server.hostname
			");
			
			// Bind parameters if we have any
			if (!empty($params)) {
				$stmt->bind_param($types, ...$params);
			}
		} catch(mysqli_sql_exception $e) {
			if($e->getCode() == 1139) {
				throw new ServerSearchInvalidRegexpException;
			} else {
				throw $e;
			}
		}

		$stmt->execute();
		$result = $stmt->get_result();
		$servers = array();
		while($row = $result->fetch_assoc()) {
			$servers[] = new Server($row['id'], $row);
		}
		$stmt->close();
		usort($servers, function($a, $b) {return strnatcasecmp($a->hostname, $b->hostname);});
		# Reverse domain level sort
		#usort($servers, function($a, $b) {return strnatcasecmp(implode('.', array_reverse(explode('.', $a->hostname))), implode('.', array_reverse(explode('.', $b->hostname))));});
		return $servers;
	}
}

class ServerNotFoundException extends Exception {}
class ServerAlreadyExistsException extends Exception {}
class ServerNameTakenException extends Exception {}
class InvalidJumphostsException extends Exception {}
class ServerSearchInvalidRegexpException extends Exception {}
