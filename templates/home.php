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
?>
<h1>Keys management</h1>
<p>Welcome to the SSH Key Authority server.</p>
<?php if(count($this->get('user_keys')) == 0) { ?>
<h2>Getting started</h2>
<p>To start using the key management system, you must first generate a "key pair".  The instructions for doing this vary based on your computer's Operating System (OS).</p>
<?php keygen_help('below') ?>
<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
	<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
	<div class="form-group">
		<label for="public_key">Public key</label>
		<textarea class="form-control" rows="4" id="add_public_key" name="add_public_key" required></textarea>
	</div>
	<div class="form-group"><button class="btn btn-primary btn-lg btn-block">Add public key</button></div>
</form>
<?php } else { ?>
<h2>Your public keys</h2>
<form method="post" action="<?php out($this->data->relative_request_url)?>">
	<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
	<div class="ska-scroll-container">
		<table class="table">
			<thead>
				<tr>
					<th>Type</th>
					<th class="fingerprint">Fingerprint</th>
					<th></th>
					<th>Creation Date</th>
					<th>Deletion Date</th>
					<th>Size</th>
					<th>Comment</th>
					<th>Actions</th>
				</tr>
			</thead>
			<tbody>
				<?php foreach($this->get('user_keys') as $key) { ?>
				<tr<?php if ($key->deletion_date !== null) { out(' class="deleted"', ESC_NONE); } ?>>
					<td><?php out($key->type) ?></td>
					<td>
						<a href="<?php outurl('/users/'.urlencode($this->get('uid')).'/pubkeys/'.urlencode($key->id).'#info')?>">
							<span class="fingerprint_md5"><?php out($key->fingerprint_md5) ?></span>
							<span class="fingerprint_sha256"><?php out($key->fingerprint_sha256) ?></span>
						</a>
					</td>
					<td>
						<?php if(count($key->list_signatures()) > 0) { ?><a href="<?php outurl('/users/'.urlencode($this->get('uid')).'/pubkeys/'.urlencode($key->id).'#sig')?>"><span class="glyphicon glyphicon-pencil" title="Signed key"></span></a><?php } ?>
						<?php if(count($key->list_destination_rules()) > 0) { ?><a href="<?php outurl('/users/'.urlencode($this->get('uid')).'/pubkeys/'.urlencode($key->id).'#dest')?>"><span class="glyphicon glyphicon-pushpin" title="Destination-restricted"></span></a><?php } ?>
					</td>
					<td><?php out($key->format_creation_date()) ?></td>
					<td><?php out($key->format_deletion_date()) ?></td>
					<td><?php out($key->keysize) ?></td>
					<td><?php out($key->comment) ?></td>
					<td>
						<?php if ($key->deletion_date !== null) { ?>
							<i class="glyphicon glyphicon-remove"></i> Deleted
						<?php } else { ?>
							<a href="<?php outurl('/users/'.urlencode($this->get('uid')).'/pubkeys/'.urlencode($key->id))?>" class="btn btn-default btn-xs"><span class="glyphicon glyphicon-cog"></span> Manage public key</a>
							<button type="submit" name="delete_public_key" value="<?php out($key->id) ?>" class="btn btn-default btn-xs"><span class="glyphicon glyphicon-trash"></span> Delete public key</button>
						<?php } ?>
					</td>
				</tr>
				<?php } ?>
			</tbody>
		</table>
	</div>
</form>
<p><button id="add_key_button" class="btn btn-default">Add another public key</button></p>
<form method="post" action="<?php outurl($this->data->relative_request_url)?>" class="hidden" id="add_key_form">
	<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
	<div class="form-group">
		<label for="add_public_key">Public key</label>
		<textarea class="form-control" rows="4" id="add_public_key" name="add_public_key" required></textarea>
	</div>
	<div class="form-group row">
		<div class="col-md-8">
			<button type="submit" class="btn btn-primary btn-lg btn-block">Add public key</button>
		</div>
		<div class="col-md-2">
			<button type="button" class="btn btn-info btn-lg btn-block">Help</button>
		</div>
		<div class="col-md-2">
			<button type="button" class="btn btn-default btn-lg btn-block">Cancel</button>
		</div>
	</div>
	<div id="help" class="hidden">
		<?php keygen_help('above') ?>
	</div>
</form>
<?php if(count($this->get('admined_servers')) > 0) { ?>
<h2>Your servers</h2>
<p>You are listed as a leader for the following servers:</p>
<div class="ska-scroll-container">
	<table class="table">
		<thead>
			<tr>
				<th>Hostname</th>
				<th>Config</th>
				<th>Leaders</th>
				<th>Status</th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach($this->get('admined_servers') as $server) {
				// Only a server that is synced has a status. For any other server the text is left over from
				// the time it was still synced.
				$class = '';
				$sync_details = '';
				$sync_date = null;
				if($server->key_management == 'keys') {
					switch($server->sync_status) {
					case 'sync failure':   $class = 'danger';  break;
					case 'sync success':   $class = 'success'; break;
					case 'sync warning':   $class = 'warning'; break;
					case 'not synced yet':
					default:               $class = 'warning'; break;
					}
					$sync_details = ucfirst($server->sync_status);
					if($last_sync = $server->get_last_sync_event()) {
						$last_sync_details = json_decode($last_sync->details);
						if(isset($last_sync_details->value)) {
							$sync_details = $last_sync_details->value;
							// The text is only written when it changes, so this is how long it has been standing
							$sync_date = $last_sync->date;
						}
					}
				}
			?>
			<tr>
				<td rowspan="2">
					<a href="<?php outurl('/servers/'.urlencode($server->hostname)) ?>" class="server"><?php out($server->hostname) ?></a>
					<?php if($server->pending_requests > 0) { ?>
					<a href="<?php outurl('/servers/'.urlencode($server->hostname).'#requests') ?>"><span class="badge" title="Pending requests"><?php out(number_format($server->pending_requests)) ?></span></a>
					<?php } ?>
				</td>
				<td>
					<?php
					switch($server->key_management) {
					case 'keys':
						switch($server->authorization) {
						case 'manual': out('Manual account management'); break;
						case 'automatic LDAP': out('LDAP accounts - automatic'); break;
						case 'manual LDAP': out('LDAP accounts - manual'); break;
						}
						break;
					case 'other': out('Managed by another system'); break;
					case 'none': out('Unmanaged'); break;
					case 'decommissioned': out('Decommissioned'); break;
					}
					?>
				</td>
				<td>
					<?php
					$leader_list = array();
					foreach(ServerDirectory::parse_admins($server->admins) as $leader) {
						$item = '';
						if($leader->type == 'group') {
							$item .= '<span class="glyphicon glyphicon-list-alt"></span> ';
						}
						if($leader->active) {
							$item .= hesc($leader->name);
						} else {
							$item .= '<s class="text-muted" title="Inactive user">'.hesc($leader->name).'</s> <span class="text-muted">(inactive)</span>';
						}
						$leader_list[] = $item;
					}
					out(implode(', ', $leader_list), ESC_NONE);
					?>
				</td>
				<td rowspan="2" class="<?php out($class)?>">
					<?php out($sync_details) ?>
					<?php if(!is_null($sync_date)) { ?>
					<br><small class="text-muted nowrap">since <?php out($sync_date)?></small>
					<?php } ?>
					<?php if($server->key_management == 'keys' && !is_null($server->key_supervision_error)) { ?>
					<br><a href="<?php outurl('/servers/'.urlencode($server->hostname)) ?>" class="supervision-warning"><span class="glyphicon glyphicon-warning-sign"></span> <small>External key supervision reported a problem</small></a>
					<?php } ?>
				</td>
			</tr>
			<tr>
				<td colspan="2" class="indented">
					<dl class="oneline">
						<?php foreach($server->list_accounts() as $server_account) { ?>
						<dt><a href="<?php outurl('/servers/'.urlencode($server->hostname).'/accounts/'.urlencode($server_account->name))?>" class="serveraccount"><?php out($server_account->name) ?></a>:</dt>
						<?php
						$list = array();
						foreach($server_account->list_access() as $access) {
							$entity = $access->source_entity;
							switch(get_class($entity)) {
							case 'User':
								$list[] = hesc($entity->uid);
								break;
							case 'ServerAccount':
								$list[] = hesc($entity->name.'@'.$entity->server->hostname);
								break;
							case 'Group':
								$list[] = '<span class="glyphicon glyphicon-list-alt"></span> '.hesc($entity->name);
								break;
							}
						}
						?>
						<dd><?php out(implode(', ', $list), ESC_NONE)?></dd>
						<?php } ?>
					</dl>
				</td>
			</tr>
			<?php } ?>
		</tbody>
	</table>
</div>
<?php } ?>
<h2>Your allowed access</h2>
<?php if (count($this->get('allowed_access')) > 0) { ?>
<p>You are allowed (possibly via some groups) to access the following accounts:</p>
<div class="ska-scroll-container">
	<table class="table table-bordered">
		<?php foreach ($this->get('allowed_access') as $account) { ?>
		<tr>
			<td><?php out(Format::server_account_link($account), ESC_NONE) ?></td>
		</tr>
		<?php } ?>
	</table>
</div>
<?php } else { ?>
<p><em>You are currently not allowed to access any accounts.</em></p>
<?php } ?>
<?php } ?>
