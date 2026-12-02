<?php
##
## Copyright 2013-2017 Opera Software AS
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
$sync_status = $this->get('sync_status');
$last_sync = $this->get('last_sync');
$pending = $this->get('pending');
$accounts = $this->get('accounts');
$json = new StdClass;
$json->sync_status = $sync_status;
// What the server page shows: the colour follows the status, the text is that of the last status change
// in the log. A server without such an entry gets the status itself as text.
switch($sync_status) {
case 'sync success': $json->sync_class = 'success'; break;
case 'sync failure': $json->sync_class = 'danger'; break;
case 'sync warning':
case 'not synced yet':
default: $json->sync_class = 'warning'; break;
}
$json->message = ucfirst((string)$sync_status);
$json->last_sync = null;
if(!is_null($last_sync)) {
	$last_sync_details = json_decode($last_sync->details);
	if(isset($last_sync_details->value)) {
		$json->last_sync = new StdClass;
		$json->last_sync->date = $last_sync->date;
		$json->last_sync->details = $last_sync_details->value;
		$json->message = $last_sync_details->value;
	}
}
// What the "Explain" button on the server page shows for this message
$json->explanation = SyncStatusExplanation::explain($this->get('server'), $json->message, $sync_status, $this->get('active_user'));
$json->accounts = array();
foreach($accounts as $account) {
	$jsa = new StdClass;
	$jsa->name = $account->name;
	$jsa->sync_status = $account->sync_status;
	$jsa->pending = $account->sync_is_pending();
	$json->accounts[] = $jsa;
}
$json->pending = $pending;
// Lets the page say why a pending sync does not start
$json->daemon_warning = SyncDaemonStatus::warning();
out(json_encode($json), ESC_NONE);
