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
* Class for reading/writing to the list of SyncRequest objects in the database.
*/
class SyncRequestDirectory extends DBDirectory {
	/**
	* Store query as a prepared statement.
	*/
	private $sync_list_stmt;

	/**
	* Create the new sync request in the database.
	* @param SyncRequest $req object to add
	* @return bool true if a request was added, false if one that is waiting already covers it
	*/
	public function add_sync_request(SyncRequest $req) {
		if(is_null($req->account_name) && is_null($req->execution_time)) {
			// The unique key does not stop a second request for the whole server (the account name is NULL),
			// and every change of a rule or setting adds one. A request that is waiting to be run covers
			// this one. One that is being run does not: it may have read the data before this change. Nor
			// does one scheduled for later, which is the retry of a failed sync.
			$stmt = $this->database->prepare("SELECT id FROM sync_request WHERE server_id = ? AND account_name IS NULL AND processing = 0 AND execution_time IS NULL LIMIT 1");
			$stmt->bind_param('d', $req->server_id);
			$stmt->execute();
			$row = $stmt->get_result()->fetch_row();
			$stmt->close();
			if($row) {
				$req->id = $row[0];
				return false;
			}
		}
		$stmt = $this->database->prepare("INSERT IGNORE INTO sync_request SET server_id = ?, account_name = ?, execution_time = ?");
		$stmt->bind_param('dss', $req->server_id, $req->account_name, $req->execution_time);
		$stmt->execute();
		$inserted = $stmt->affected_rows > 0;
		$req->id = $stmt->insert_id;
		$stmt->close();
		if(!$inserted && !is_null($req->account_name)) {
			// There is a request for this account already. If it is being run (or has just ended), the sync may have read the
			// data before this change and the change would be lost; a sync of the whole server covers it.
			$stmt = $this->database->prepare("SELECT processing FROM sync_request WHERE server_id = ? AND account_name = ?");
			$stmt->bind_param('ds', $req->server_id, $req->account_name);
			$stmt->execute();
			$row = $stmt->get_result()->fetch_row();
			$stmt->close();
			if(!$row || $row[0]) {
				$whole_server = new SyncRequest;
				$whole_server->server_id = $req->server_id;
				return $this->add_sync_request($whole_server);
			}
		}
		return $inserted;
	}

	/**
	* Delete the sync request from the database.
	* @param SyncRequest $req object to delete
	*/
	public function delete_sync_request(SyncRequest $req) {
		$stmt = $this->database->prepare("DELETE FROM sync_request WHERE id = ?");
		$stmt->bind_param('s', $req->id);
		$stmt->execute();
		$stmt->close();
	}

	/**
	* Make the requests that are marked as being processed available again. Only for the start of the sync
	* daemon, when nothing can be processing them any more.
	* @return int number of requests concerned
	*/
	public function reset_in_progress() {
		$stmt = $this->database->prepare("UPDATE sync_request SET processing = 0 WHERE processing <> 0");
		$stmt->execute();
		$count = $stmt->affected_rows;
		$stmt->close();
		return $count;
	}

	/**
	* List the sync requests stored in the database that are not being processed yet.
	* @return array of SyncRequest objects
	*/
	public function list_pending_sync_requests() {
		if(!isset($this->sync_list_stmt)) {
			$this->sync_list_stmt = $this->database->prepare(
				"SELECT * FROM sync_request
				WHERE processing = 0
				AND (execution_time IS NULL OR execution_time <= ?)
				ORDER BY id"
			);
		}
		$curdate = date("Y-m-d H:i:s");
		$this->sync_list_stmt->bind_param("s", $curdate);
		$this->sync_list_stmt->execute();
		$result = $this->sync_list_stmt->get_result();
		$reqs = array();
		while($row = $result->fetch_assoc()) {
			$reqs[] = new SyncRequest($row['id'], $row);
		}
		return $reqs;
	}
}

class SyncRequestNotFoundException extends Exception {}
