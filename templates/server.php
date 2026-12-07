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
<h1><span class="glyphicon glyphicon-hdd" title="Server"></span> <?php out($this->get('server')->hostname)?><?php if($this->get('server')->key_management == 'decommissioned') out(' <span class="label label-default">Inactive</span>', ESC_NONE) ?></h1>
<?php if(count($this->get('aliases')) > 0) { ?>
<p class="server-aliases text-muted">Also known as: <?php out(implode(', ', $this->get('aliases'))) ?></p>
<?php } ?>
<?php if($this->get('server')->key_management == 'keys' || $this->get('server')->key_management == 'decommissioned') { ?>
<?php if(!is_null(SyncDaemonStatus::warning())) { ?>
<div class="alert alert-danger sync-daemon-warning">
	<p><strong><?php out(SyncDaemonStatus::warning())?></strong></p>
	<?php if($this->get('active_user') && $this->get('active_user')->admin) { ?>
	<p>On the host of SSH Key Authority, check the service that runs <code>scripts/syncd.php</code>: <code>supervisorctl status keys-syncd</code> in the Docker image, <code>systemctl status keys-sync</code> otherwise.</p>
	<?php } ?>
</div>
<?php } ?>
<?php } ?>
<?php if($this->get('server')->key_management == 'keys') { ?>
<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
	<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
	<dl class="oneline">
		<?php if(isset($this->get('inventory_config')['url']) && $this->get('server')->uuid) { ?>
		<dt>Inventory UUID:</dt>
		<dd><a href="<?php out(sprintf($this->get('inventory_config')['url'], $this->get('server')->uuid), ESC_HTML)?>/"><?php out($this->get('server')->uuid)?></a></dd>
		<?php } ?>
		<dt>Sync status:</dt>
		<dd id="server_sync_status"
		<?php if(count($this->get('sync_requests')) == 0) { ?>
		data-class="<?php out($this->get('sync_class'))?>" data-message="<?php out($this->get('sync_message'))?>" data-date="<?php out($this->get('sync_date'))?>"
		data-explanation="<?php out(json_encode($this->get('sync_explanation')))?>"
		<?php } ?>
		>
			<span></span>
			<small class="text-muted sync-status-date"></small>
			<div class="spinner"></div>
			<button type="button" class="btn btn-info btn-xs hidden sync-explain" aria-expanded="false" aria-controls="server_sync_explanation">Explain</button>
			<button name="sync" value="1" type="submit" class="btn btn-default btn-xs invisible">Sync now</button>
		</dd>
	</dl>
</form>
<div id="server_sync_explanation" class="alert alert-info sync-explanation hidden">
	<p class="sync-explanation-meaning"></p>
	<ul class="sync-explanation-steps"></ul>
	<p class="small"><a href="<?php outurl('/help#sync_error')?>">All sync messages are listed on the help page.</a></p>
</div>
<?php } ?>
<?php if(count($this->get('matching_servers_by_ip')) > 0) { ?>
<div class="alert alert-danger">
	<p>The hostname <?php out($this->get('server')->hostname)?> resolves to the same IP address as the following:</p>
	<ul>
		<?php foreach($this->get('matching_servers_by_ip') as $matched_server) { ?>
		<li>
			<a href="<?php outurl('/servers/'.urlencode($matched_server->hostname))?>" class="server alert-link"><?php out($matched_server->hostname)?></a>
			<?php if($this->get('admin')) { ?>
			<form method="post" action="<?php outurl($this->data->relative_request_url)?>" class="form-inline alias-of">
				<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
				<button type="submit" name="alias_of" value="<?php out($matched_server->hostname)?>" class="btn btn-default btn-xs">Add as alias of <?php out($matched_server->hostname)?>&hellip;</button>
			</form>
			<?php } ?>
		</li>
		<?php } ?>
	</ul>
	<?php if($this->get('server')->key_management == 'decommissioned') { ?>
	<p>SSH Key Authority will not remove the keys from this decommissioned server while a server it still manages has the same address: it would be removing the keys of that server.</p>
	<?php } else { ?>
	<p>SSH Key Authority refuses to sync to any of these servers until only one entry remains for this address.<?php if($this->get('admin')) { ?> If they are the same machine registered under more than one name, use "Add as alias of &hellip;": this entry then becomes another name of the entry you pick, which takes over its accounts, access rules and leaders. You see what will be moved before anything is changed.<?php } else { ?> If they are the same machine registered under more than one name, an administrator can make one entry an alias of the other.<?php } ?></p>
	<?php } ?>
</div>
<?php } ?>
<?php if(count($this->get('matching_servers_by_host_key')) > 0) { ?>
<div class="alert alert-danger">
	<p>The server has the same SSH host key as the following:</p>
	<ul>
		<?php foreach($this->get('matching_servers_by_host_key') as $matched_server) { ?>
		<li>
			<a href="<?php outurl('/servers/'.urlencode($matched_server->hostname))?>" class="server alert-link"><?php out($matched_server->hostname)?></a>
			<?php if($this->get('admin')) { ?>
			<form method="post" action="<?php outurl($this->data->relative_request_url)?>" class="form-inline alias-of">
				<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
				<button type="submit" name="alias_of" value="<?php out($matched_server->hostname)?>" class="btn btn-default btn-xs">Add as alias of <?php out($matched_server->hostname)?>&hellip;</button>
			</form>
			<?php } ?>
		</li>
		<?php } ?>
	</ul>
	<?php if($this->get('server')->key_management == 'decommissioned') { ?>
	<p>SSH Key Authority will not remove the keys from this decommissioned server while a server it still manages has the same host key: it could be the same machine.</p>
	<?php } else { ?>
	<p>SSH Key Authority refuses to sync to any of these servers until their host keys differ or the host key collision protection is switched off. Cloned machines share their host keys until they are regenerated.<?php if($this->get('admin')) { ?> If this is the same machine registered under more than one name, use "Add as alias of &hellip;".<?php } ?></p>
	<?php } ?>
</div>
<?php } ?>
<?php
// What the scan for external keys stored about this server: problems are an error, the rest is not
$supervision = SupervisionReport::of_server($this->get('server'));
?>
<?php if($supervision->has_problems()) { ?>
<div class="alert alert-danger">
	<p>External key supervision reported a problem on this server:</p>
	<pre><?php out(implode("\n", $supervision->problems)) ?></pre>
</div>
<?php } ?>
<?php if($supervision->was_not_scanned()) { ?>
<div class="alert alert-<?php out($supervision->not_scanned_is_news($this->get('server')->sync_status) ? 'warning' : 'info') ?>">
	<p>The last scan for external keys did not look at this server:</p>
	<ul>
		<?php foreach($supervision->not_scanned as $reason) { ?>
		<li><?php out(ucfirst($reason)) ?></li>
		<?php } ?>
	</ul>
	<p>Keys found there earlier stay listed until a scan succeeds<?php if($supervision->has_problems() || $supervision->is_limited()) { ?>, and so does what the last scan that got through reported<?php } ?>.</p>
</div>
<?php } ?>
<?php if($supervision->is_limited()) { ?>
<div class="alert alert-info supervision-limits">
	<p><strong>External key supervision is limited on this server.</strong> The scan runs as the <code>keys-sync</code> user and may not look at everything:</p>
	<ul>
		<?php foreach($supervision->limits as $limit) { ?>
		<li><?php out(ucfirst($limit)) ?></li>
		<?php } ?>
	</ul>
	<p>This is not an error, and syncing keys is not affected. To have these keys supervised, give <code>keys-sync</code> access to the files on the server (for example with an ACL)<?php if($this->get('admin')) { ?>; to stop looking for them, change "Key supervision" in the Settings tab<?php } ?>.</p>
</div>
<?php } ?>
<?php if($this->get('admin') || $this->get('server_admin')) { ?>
<ul class="nav nav-tabs">
	<li><a href="#accounts" data-toggle="tab">Accounts</a></li>
	<li><a href="#admins" data-toggle="tab">Leaders</a></li>
	<li><a href="#settings" data-toggle="tab">Settings</a></li>
	<li><a href="#log" data-toggle="tab">Log</a></li>
	<?php if($this->get('admin')) { ?>
	<li><a href="#notes" data-toggle="tab">Notes<?php if(count($this->get('server_notes')) > 0) out(' <span class="badge">'.count($this->get('server_notes')).'</span>', ESC_NONE)?></a></li>
	<li><a href="#contact" data-toggle="tab">Contact</a></li>
	<?php } ?>
</ul>

<!-- Tab panes -->
<div class="tab-content">
	<div class="tab-pane fade" id="accounts">
		<h2 class="sr-only">
			<?php if($this->get('server')->authorization == 'manual') { ?>
				Accounts
			<?php } else { ?>
				Non-LDAP accounts
			<?php } ?>
		</h2>
		<?php if(count($this->get('server_accounts')) == 0) { ?>
		<p>No accounts have been created yet.</p>
		<?php } else { ?>
		<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<div class="ska-scroll-container">
				<table class="table table-bordered">
					<thead>
						<tr>
							<th>Account</th>
							<?php if($this->get('server')->key_management == 'keys') { ?>
							<th>Sync status</th>
							<?php } ?>
							<th>Account actions</th>
							<th colspan="3">Access granted for</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach($this->get('server_accounts') as $account) { ?>
						<?php
						$access_list = $account->list_access();
						// Rules inherited through group membership grant access just the same, so list them too
						$access_via = array();
						foreach($account->list_inherited_access() as $inherited) {
							$access_list[] = $inherited['access'];
							$access_via[spl_object_id($inherited['access'])] = $inherited['group'];
						}
						switch($account->sync_status) {
						case 'proposed': $sync_class = 'info'; $sync_message = 'Requested'; break;
						case 'sync success': $sync_class = 'success'; $sync_message = 'Synced'; break;
						case 'sync failure': $sync_class = 'danger'; $sync_message = 'Failed'; break;
						case 'sync warning':
						default: $sync_class = 'warning'; $sync_message = 'Not synced'; break;
						}
						?>
						<tr>
							<th rowspan="<?php out(max(1, count($access_list)))?>">
								<a href="<?php outurl($this->data->relative_request_url.'/accounts/'.urlencode($account->name))?>" class="serveraccount"><?php out($account->name) ?></a>
								<?php if($account->pending_requests > 0) { ?>
								<a href="<?php outurl($this->data->relative_request_url.'/accounts/'.urlencode($account->name))?>"><span class="badge" title="Pending requests"><?php out(number_format($account->pending_requests))?></span></a>
								<?php } ?>
							</th>
							<?php if($this->get('server')->key_management == 'keys') { ?>
							<td rowspan="<?php out(max(1, count($access_list)))?>">
								<span id="server_account_sync_status_<?php out($account->name)?>" class="server_account_sync_status"
								<?php if(!$account->sync_is_pending()) { ?>
								data-class="<?php out($sync_class)?>" data-message="<?php out($sync_message)?>"
								<?php } ?>
								></span>
							</td>
							<?php } ?>
							<td rowspan="<?php out(max(1, count($access_list)))?>">
								<a href="<?php outurl($this->data->relative_request_url.'/accounts/'.urlencode($account->name))?>" class="btn btn-default btn-xs"><span class="glyphicon glyphicon-cog"></span> Manage account</a>
								<?php if(!array_key_exists($account->name, $this->get('default_accounts'))) { ?>
								<button type="submit" name="delete_account" value="<?php out($account->id) ?>" class="btn btn-default btn-xs" data-confirm="Are you sure you want to delete this account?"><span class="glyphicon glyphicon-trash"></span> Delete account</button>
								<?php } ?>
								<!--<button class="btn btn-default btn-xs"><span class="glyphicon glyphicon-plus"></span> Grant user access</button>-->
							</td>
							<?php if(empty($access_list)) { ?>
							<td colspan="3"><em>No-one</em></td>
							<?php } else { ?>
							<?php
							$count = 0;
							foreach($access_list as $access) {
								$entity = $access->source_entity;
								$count++;
								if($count > 1) out('</tr><tr>', ESC_NONE);
								switch(get_class($entity)) {
								case 'User':
							?>
							<td><a href="<?php outurl('/users/'.urlencode($entity->uid))?>" class="user"><?php out($entity->uid) ?></a></td>
							<td><?php out($entity->name); if(!$entity->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE)?></td>
							<?php
									break;
								case 'ServerAccount':
							?>
							<td><a href="<?php outurl('/servers/'.urlencode($entity->server->hostname).'/accounts/'.urlencode($entity->name))?>" class="serveraccount"><?php out($entity->name.'@'.$entity->server->hostname) ?></a></td>
							<td><em>Server-to-server access</em><?php if($entity->server->key_management == 'decommissioned') out(' <span class="label label-default">Inactive</span>', ESC_NONE) ?></td>
							<?php
									break;
								case 'Group':
							?>
							<td><a href="<?php outurl('/groups/'.urlencode($entity->name))?>" class="group"><?php out($entity->name) ?></a></td>
							<td><em>Group access</em><?php if(!$entity->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE)?></td>
							<?php
									break;
								}
								$via = $access_via[spl_object_id($access)] ?? null;
								?>
								<td><?php if($via) { ?>via <a href="<?php outurl('/groups/'.urlencode($via->name))?>" class="group"><?php out($via->name) ?></a><?php } else { ?>Direct<?php } ?></td>
								<?php
							}
							?>
							<?php } ?>
						</tr>
						<?php } ?>
					</tbody>
				</table>
			</div>
		</form>
		<?php } ?>
		<form method="post" action="<?php outurl($this->data->relative_request_url)?>" class="form-inline">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<h3>Create<?php if($this->get('server')->authorization != 'manual') out(' non-LDAP'); ?> account</h3>
			<div class="form-group">
				<label for="account_name" class="sr-only">Account name</label>
				<input type="text" id="account_name" name="account_name" class="form-control" placeholder="Account name" required pattern=".*[^\s].*">
			</div>
			<button type="submit" name="add_account" value="1" class="btn btn-primary">Manage this account with SSH Key Authority</button>
		</form>
	</div>
	<div class="tab-pane fade" id="admins">
		<h2 class="sr-only">Server leaders</h2>
		<?php if(count($this->get('server_admins')) == 0) { ?>
		<p class="alert alert-danger">This server does not have any leaders assigned.</p>
		<?php } else { ?>
		<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<div class="ska-scroll-container">
				<table class="table table-bordered table-striped">
					<thead>
						<tr>
							<th>Entity</th>
							<th>Name</th>
							<?php if($this->get('admin')) { ?>
							<th>Actions</th>
							<?php } ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach($this->get('server_admins') as $admin) { ?>
							<?php if(strtolower(get_class($admin)) == "user"){?>
								<tr>
									<td><a href="<?php outurl('/users/'.urlencode($admin->uid))?>" class="user"><?php out($admin->uid) ?></a></td>
									<td><?php out($admin->name); if(!$admin->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE) ?></td>
									<?php if($this->get('admin')) {?>
									<td>
										<button type="submit" name="delete_admin" value="<?php out($admin->id) ?>" class="btn btn-default btn-xs"><span class="glyphicon glyphicon-trash"></span> Remove leader</button>
									</td>
									<?php } ?>
								</tr>
							<?php } elseif(strtolower(get_class($admin)) == "group"){ ?>
								<tr>
									<td><a href="<?php outurl('/groups/'.urlencode($admin->name))?>" class="group"><?php out($admin->name) ?></a></td>
									<td><?php out($admin->name); if(!$admin->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE) ?></td>
									<?php if($this->get('admin')) { ?>
									<td>
										<button type="submit" name="delete_admin" value="<?php out($admin->id) ?>" class="btn btn-default btn-xs"><span class="glyphicon glyphicon-trash"></span> Remove leader</button>
									</td>
									<?php } ?>
								</tr>
							<?php }} ?>
					</tbody>
				</table>
			</div>
		</form>
		<?php } ?>
		<?php if($this->get('admin')) { ?>
		<form method="post" action="<?php outurl($this->data->relative_request_url)?>" class="form-inline">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<h3>Add leader</h3>
			<div class="form-group">
				<label for="user_name" class="sr-only">User or group name</label>
				<input type="text" id="user_name" name="user_name" class="form-control" placeholder="User or group name" required list="userlist">
				<datalist id="userlist">
					<?php foreach($this->get('all_users') as $user) { ?>
					<option value="<?php out($user->uid)?>" label="<?php out($user->name)?>">
					<?php } ?>
					<?php foreach($this->get('all_groups') as $group) { ?>
					<option value="<?php out($group->name)?>" label="<?php out($group->name)?>">
					<?php } ?>
				</datalist>
			</div>
			<button type="submit" name="add_admin" value="1" class="btn btn-primary">Add leader to server</button>
		</form>
		<?php } ?>
	</div>
	<div class="tab-pane fade" id="settings">
		<h2 class="sr-only">Settings</h2>
		<form id="server_settings" method="post" action="<?php outurl($this->data->relative_request_url)?>" class="form-horizontal">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<?php if($this->get('admin')) { ?>
			<div class="form-group">
				<label for="hostname" class="col-sm-2 control-label">Hostname</label>
				<div class="col-sm-10">
					<input type="text" id="hostname" name="hostname" value="<?php out($this->get('server')->hostname)?>" required class="form-control">
				</div>
			</div>
			<div class="form-group">
				<label for="port" class="col-sm-2 control-label">SSH port number</label>
				<div class="col-sm-2">
					<input type="number" id="port" name="port" value="<?php out($this->get('server')->port)?>" required class="form-control">
				</div>
			</div>
			<div class="form-group">
				<label for="host_key" class="col-sm-2 control-label">Host key</label>
				<div class="col-sm-4">
					<input type="text" id="host_key" name="host_key" value="<?php out($this->get('server')->host_key)?>" readonly class="form-control">
				</div>
				<div class="col-sm-6">
					<button type="button" class="btn btn-default" data-clear="host_key">Clear</button>
				</div>
			</div>
			<div class="form-group">
				<label for="host_key" class="col-sm-2 control-label">Jumphosts (<a href="<?php outurl('/help#jumphost_format')?>">format</a>)</label>
				<div class="col-sm-10">
					<input type="text" id="jumphosts" name="jumphosts" value="<?php out($this->get('server')->jumphosts)?>" pattern="([^@ >]+@[a-zA-Z0-9\-.\u0080-\uffff]+(:[0-9]+)?(,[^@ >]+@[a-zA-Z0-9\-.\u0080-\uffff]+(:[0-9]+)?)*)?( *-> *[a-zA-Z0-9\-.\u0080-\uffff]+)?" class="form-control">
				</div>
			</div>
			<div class="form-group">
				<label class="col-sm-2 control-label">Key management</label>
				<div class="col-sm-10">
					<div class="radio">
						<label class="text-success">
							<input type="radio" name="key_management" value="keys"<?php if($this->get('server')->key_management == 'keys') out(' checked') ?>>
							SSH keys managed and synced by SSH Key Authority
						</label>
					</div>
					<div class="radio">
						<label class="text-warning">
							<input type="radio" name="key_management" value="none"<?php if($this->get('server')->key_management == 'none') out(' checked') ?>>
							Disabled - server has no key management
						</label>
					</div>
					<div class="radio">
						<label>
							<input type="radio" name="key_management" value="other"<?php if($this->get('server')->key_management == 'other') out(' checked') ?>>
							Disabled - SSH keys managed by another system
						</label>
					</div>
					<div class="radio">
						<label class="text-danger">
							<input type="radio" name="key_management" value="decommissioned"<?php if($this->get('server')->key_management == 'decommissioned') out(' checked') ?>>
							Disabled - server has been decommissioned (remove all user access keys)
						</label>
					</div>
				</div>
			</div>
			<div class="form-group" id="supervision">
				<label class="col-sm-2 control-label">Key supervision</label>
				<div class="col-sm-10">
					<div class="radio">
						<label class="text-success">
							<input type="radio" name="key_scan" value="full"<?php if($this->get('server')->key_scan == 'full') out(' checked') ?>>
							Scan keys of root and all user accounts
						</label>
					</div>
					<div class="radio">
						<label>
							<input type="radio" name="key_scan" value="rootonly"<?php if($this->get('server')->key_scan == 'rootonly') out(' checked') ?>>
							Scan only keys of the root account, no other user accounts
						</label>
					</div>
					<div class="radio">
						<label>
							<input type="radio" name="key_scan" value="off"<?php if($this->get('server')->key_scan == 'off') out(' checked') ?>>
							Disabled - Do not scan any keys
						</label>
					</div>
				</div>
			</div>
			<div class="form-group<?php if($this->get('server')->key_management != 'keys') out(' hide') ?>" id="authorization">
				<label class="col-sm-2 control-label">Accounts</label>
				<div class="col-sm-10">
					<div class="radio">
						<label>
							<input type="radio" name="authorization" value="manual"<?php if($this->get('server')->authorization == 'manual') out(' checked') ?>>
							All accounts on the server are manually created
						</label>
					</div>
					<div class="radio">
						<label>
							<input type="radio" name="authorization" value="automatic LDAP"<?php if($this->get('server')->authorization == 'automatic LDAP') out(' checked') ?>>
							Accounts will be linked to LDAP and created automatically on the server
						</label>
					</div>
					<div class="radio">
						<label>
							<input type="radio" name="authorization" value="manual LDAP"<?php if($this->get('server')->authorization == 'manual LDAP') out(' checked') ?>>
							Accounts will be based on LDAP usernames but created manually on the server
						</label>
						<p class="help-block">A user's key file is only written if the account exists on the server at the time of the sync, and it is removed again if the account is gone. After creating an account on the server, sync the server.</p>
					</div>
				</div>
			</div>
				<?php $options = $this->get('ldap_access_options'); ?>
				<div class="form-group<?php if($this->get('server')->key_management != 'keys' || $this->get('server')->authorization == 'manual') out(' hide') ?>" id="ldap_access_options">
				<label class="col-sm-2 control-label">LDAP access options</label>
				<div class="col-sm-10">
					<div class="checkbox">
						<label><input type="checkbox" name="access_option[command][enabled]"<?php if(isset($options['command'])) out(' checked'); ?>> Specify command (<code>command=&quot;command&quot;</code>)</label>
					</div>
					<input type="text" id="command_value" name="access_option[command][value]" value="<?php if(isset($options['command'])) out($options['command']->value); ?>" class="form-control">
					<div class="checkbox">
						<label><input type="checkbox" name="access_option[from][enabled]"<?php if(isset($options['from'])) out(' checked'); ?>> Restrict source address (<code>from=&quot;<abbr title="A pattern-list is a comma-separated list of patterns.  Each pattern can be either a hostname or an IP address, with wildcards (* and ?) allowed.">pattern-list</abbr>&quot;</code>)</label>
					</div>
					<input type="text" id="from_value" name="access_option[from][value]" value="<?php if(isset($options['from'])) out($options['from']->value); ?>" class="form-control">
					<div class="checkbox">
						<label><input type="checkbox" name="access_option[no-port-forwarding][enabled]"<?php if(isset($options['no-port-forwarding'])) out(' checked'); ?>> Disallow port forwarding (<code>no-port-forwarding</code>)</label>
					</div>
					<div class="checkbox">
						<label><input type="checkbox" name="access_option[no-X11-forwarding][enabled]"<?php if(isset($options['no-X11-forwarding'])) out(' checked'); ?>> Disallow X11 forwarding (<code>no-X11-forwarding</code>)</label>
					</div>
						<div class="checkbox">
							<label><input type="checkbox" name="access_option[no-pty][enabled]"<?php if(isset($options['no-pty'])) out(' checked'); ?>> Disable terminal (<code>no-pty</code>)</label>
						</div>
					</div>
				</div>
				<?php
				$history_username_env_mode = $this->get('server')->history_username_env_mode;
				if($history_username_env_mode != 'enabled' && $history_username_env_mode != 'disabled') {
					$history_username_env_mode = 'inherit';
				}
				$history_username_env_format = trim((string)$this->get('server')->history_username_env_format);
				?>
				<div class="form-group<?php if($this->get('server')->key_management != 'keys') out(' hide') ?>" id="history_username_env">
					<label class="col-sm-2 control-label">History username env</label>
					<div class="col-sm-10">
						<div class="radio">
							<label>
								<input type="radio" name="history_username_env_mode" value="inherit"<?php if($history_username_env_mode == 'inherit') out(' checked') ?>>
								Inherit global default
							</label>
						</div>
						<div class="radio">
							<label>
								<input type="radio" name="history_username_env_mode" value="enabled"<?php if($history_username_env_mode == 'enabled') out(' checked') ?>>
								Force enabled
							</label>
						</div>
						<div class="radio">
							<label>
								<input type="radio" name="history_username_env_mode" value="disabled"<?php if($history_username_env_mode == 'disabled') out(' checked') ?>>
								Force disabled
							</label>
						</div>
						<label for="history_username_env_format" class="control-label">Format override (optional)</label>
						<input type="text" id="history_username_env_format" name="history_username_env_format" value="<?php out($history_username_env_format); ?>" class="form-control">
						<p class="help-block">Supported placeholder: <code>{uid}</code>. Format must include both <code>=</code> and <code>{uid}</code>; invalid values fall back to <code>BASH_HISTORY_USERNAME={uid}</code>.</p>
					</div>
				</div>
				<div class="form-group">
					<div class="col-sm-offset-2 col-sm-10">
						<button type="submit" name="edit_server" value="1" class="btn btn-primary">Change settings</button>
					</div>
				</div>
			<?php } else { ?>
			<dl>
				<dt>SSH port number</dt>
				<dd><?php out($this->get('server')->port)?></dd>
				<dt>Jumphosts</dt>
				<dd><?php out($this->get('server')->jumphosts)?></dd>
				<dt>Key management</dt>
				<dd>
					<?php
					switch($this->get('server')->key_management) {
					case 'keys': out('SSH keys managed and synced by SSH Key Authority'); break;
					case 'none': out('Disabled - server has no key management'); break;
					case 'other': out('Disabled - SSH keys managed by another system'); break;
					case 'decommissioned': out('Disabled - server has been decommissioned (remove all user access keys)'); break;
					}
					?>
				</dd>
				<dt>Accounts</dt>
				<dd>
					<?php
					switch($this->get('server')->authorization) {
					case 'manual': out('All accounts on the server are manually created'); break;
					case 'automatic LDAP': out('Accounts will be linked to LDAP and created automatically on the server'); break;
					case 'manual LDAP': out('Accounts will be based on LDAP usernames but created manually on the server'); break;
					}
					?>
				</dd>
					<?php if($this->get('server')->key_management == 'keys' && $this->get('server')->authorization != 'manual') { ?>
					<dt>LDAP access options</dt>
				<dd>
					<?php
					$optiontext = array();
					foreach($this->get('ldap_access_options') as $option) {
						$optiontext[] = $option->option.(is_null($option->value) ? '' : '="'.str_replace('"', '\\"', $option->value).'"');
					}
					if(count($optiontext) == 0) {
						out('No options set');
					} else {
						?>
						<code><?php out(implode(' ', $optiontext)) ?></code>
						<?php
					}
					?>
					</dd>
					<?php } ?>
					<?php if($this->get('server')->key_management == 'keys') { ?>
					<dt>History username env</dt>
					<dd>
						<?php
						$history_username_env_mode = $this->get('server')->history_username_env_mode;
						$history_username_env_format = trim((string)$this->get('server')->history_username_env_format);
						switch($history_username_env_mode) {
						case 'enabled':
							out('Force enabled');
							break;
						case 'disabled':
							out('Force disabled');
							break;
						default:
							out('Inherit global default');
						}
						out(' | Format: ');
						if($history_username_env_format === '') {
							out('Inherit global format');
						} else {
							out($history_username_env_format);
						}
						?>
					</dd>
					<?php } ?>
				</dl>
			<?php if($this->get('server_admin_can_reset_host_key')) { ?>
			<div class="form-group">
				<label for="host_key" class="col-sm-2 control-label">Host key</label>
				<div class="col-sm-4">
					<input type="text" id="host_key" name="host_key" value="<?php out($this->get('server')->host_key)?>" readonly class="form-control">
				</div>
				<div class="col-sm-6">
					<button type="button" class="btn btn-default" data-clear="host_key">Clear</button>
				</div>
			</div>
			<div class="form-group">
				<div class="col-sm-offset-2 col-sm-10">
					<button type="submit" name="edit_server" value="1" class="btn btn-primary">Change settings</button>
				</div>
			</div>
			<?php } ?>
			<?php } ?>
		</form>
		<?php if($this->get('admin')) { ?>
		<h3>Aliases</h3>
		<p>Other names of this machine. The server is found under each of them, and no second entry can be added under one of them. SSH Key Authority connects to the hostname above.</p>
		<form method="post" action="<?php outurl($this->data->relative_request_url)?>" class="form-inline server-alias-list">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<?php if(count($this->get('aliases')) == 0) { ?>
			<p class="text-muted">This server has no aliases.</p>
			<?php } else { ?>
			<ul class="list-unstyled">
				<?php foreach($this->get('aliases') as $alias) { ?>
				<li><code><?php out($alias) ?></code> <button type="submit" name="delete_alias" value="<?php out($alias) ?>" class="btn btn-default btn-xs" data-confirm="Remove this alias?"><span class="glyphicon glyphicon-trash"></span> Remove</button></li>
				<?php } ?>
			</ul>
			<?php } ?>
		</form>
		<form method="post" action="<?php outurl($this->data->relative_request_url)?>" class="form-inline">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<div class="form-group">
				<label for="alias" class="sr-only">New alias</label>
				<input type="text" id="alias" name="alias" class="form-control" placeholder="other.name.example" required>
			</div>
			<button type="submit" name="add_alias" value="1" class="btn btn-default">Add alias</button>
		</form>
		<h3>Make this server an alias of another server</h3>
		<p>For a machine that was added twice under different names. This entry is removed and its name becomes an alias of the server named here, which takes over its accounts, access rules, leaders, notes and log. You see what will be moved before anything is changed.</p>
		<form method="post" action="<?php outurl($this->data->relative_request_url)?>" class="form-inline">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<div class="form-group">
				<label for="alias_of" class="sr-only">Server to keep</label>
				<input type="text" id="alias_of" name="alias_of" class="form-control" placeholder="hostname of the server to keep" required>
			</div>
			<button type="submit" class="btn btn-default">Add as alias of this server&hellip;</button>
		</form>
		<?php } ?>
	</div>
	<div class="tab-pane fade" id="log">
		<h2 class="sr-only">Log</h2>
		<div class="ska-scroll-container">
			<table class="table">
				<col></col>
				<col></col>
				<col></col>
				<col class="date"></col>
				<thead>
					<tr>
						<th>Entity</th>
						<th>User</th>
						<th>Activity</th>
						<th>Date (<abbr title="Coordinated Universal Time">UTC</abbr>)</th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach($this->get('server_log') as $event) {
						show_event($event);
					}
					?>
				</tbody>
			</table>
		</div>
	</div>
	<?php if($this->get('admin')) { ?>
	<div class="tab-pane fade" id="notes">
		<h2 class="sr-only">Notes</h2>
		<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<?php foreach($this->get('server_notes') as $note) { ?>
			<div class="panel panel-default">
				<div class="panel-body pre-formatted"><?php out($this->get('output_formatter')->comment_format($note->note), ESC_NONE)?></div>
				<div class="panel-footer">
					Added <?php out($note->date)?> by <?php out($note->user->name)?>
					<button name="delete_note" value="<?php out($note->id)?>" class="pull-right btn btn-default btn-xs"><span class="glyphicon glyphicon-trash"></span> Delete</button>
				</div>
			</div>
			<?php } ?>
		</form>
		<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<div class="form-group">
				<label for="note">Note</label>
				<textarea class="form-control" rows="4" id="note" name="note" required></textarea>
			</div>
			<div class="form-group">
				<button type="submit" name="add_note" value="1" class="btn btn-primary btn-lg btn-block">Add note</button>
			</div>
		</form>
	</div>
	<div class="tab-pane fade" id="contact">
		<h2 class="sr-only">Contact</h2>
		<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
			<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
			<div class="form-group">
				<label for="anonymous">From</label>
				<select class="form-control" id="anonymous" name="anonymous">
					<option value="0"><?php out("{$this->get('active_user')->name} <{$this->get('active_user')->email}>");?></option>
					<option value="1"><?php out($this->get('email_config')['from_name'])?> &lt;<?php out($this->get('email_config')['from_address'])?>&gt; (Reply-to: <?php out($this->get('email_config')['admin_address']) ?>)</option>
				</select>
			</div>
			<div class="form-group">
				<label>Recipients</label>
				<div class="radio">
					<label>
						<input type="radio" name="recipients" value="admins" checked>
						Server leaders of <?php out($this->get('server')->hostname) ?>
					</label>
				</div>
				<div class="radio">
					<label>
						<input type="radio" name="recipients" value="root_users">
						All users with access to root@<?php out($this->get('server')->hostname) ?>
					</label>
				</div>
				<div class="radio">
					<label>
						<input type="radio" name="recipients" value="users">
						All users with access to accounts on <?php out($this->get('server')->hostname) ?>
					</label>
				</div>
			</div>
			<div class="form-group">
				<div class="checkbox">
					<label>
						<input type="checkbox" id="hide_recipients" name="hide_recipients">
						Hide recipient list
					</label>
				</div>
			</div>
			<div class="form-group">
				<label for="subject">Subject</label>
				<input type="text" class="form-control" id="subject" name="subject" required value="Server <?php out('"'.$this->get('server')->hostname.'"') ?>">
			</div>
			<div class="form-group">
				<label for="body">Body</label>
				<textarea class="form-control" rows="20" id="body" name="body" required></textarea>
			</div>
			<div class="form-group"><button type="submit" name="send_mail" value="1" data-confirm="Send mail? Are you sure?" class="btn btn-primary btn-lg btn-block">Send mail</button></div>
		</form>
	</div>
	<?php } ?>
</div>
<?php } else { ?>
<?php if($this->get('server')->authorization == 'manual') { ?>
<?php if(count($this->get('access_accounts')) == 1) { ?>
<?php $accounts = $this->get('access_accounts'); $account = reset($accounts) ?>
<p>You have access to the <i><?php out($account) ?></i> account on this server.</p>
<?php } elseif(count($this->get('access_accounts')) > 1) { ?>
<p>You have access to the following accounts on this server: <?php out(implode(', ', $this->get('access_accounts'))) ?>
</p>
<?php } ?>
<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
	<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
	<h4>Request access to account</h4>
	<div class="row">
		<div class="col-sm-5">
			<label for="account_name" class="sr-only">Account name</label>
			<div class="input-group">
				<span class="input-group-addon"><span class="glyphicon glyphicon-log-in" title="Server account"></span></span>
				<input type="text" id="account_name" name="account_name" class="form-control" placeholder="Account name" list="accountlist" required pattern=".*[^\s].*">
				<span class="input-group-addon">@<?php out($this->get('server')->hostname)?></span>
				<datalist id="accountlist">
					<?php foreach($this->get('all_accounts') as $accounts) { ?>
					<option value="<?php out($accounts->name)?>">
					<?php } ?>
				</datalist>
			</div>
		</div>
		<div class="col-sm-7">
			<button type="submit" name="request_access" value="user" class="btn btn-primary">Request access</button>
			<a href="<?php outurl('/help#getting_access')?>" class="btn btn-info">Help</a>
		</div>
	</div>
</form>
<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
	<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
	<h4>Request server-to-server access</h4>
	<div class="row">
		<div class="form-group col-sm-3">
			<div class="input-group">
				<span class="input-group-addon">From: </span>
				<span class="input-group-addon"><label for="account"><span class="glyphicon glyphicon-log-in" title="Server account"></span><span class="sr-only">Account name</span></label></span>
				<input type="text" id="account_remote" name="account_remote" class="form-control" placeholder="Account name" required pattern=".*[^\s].*">
			</div>
		</div>
		<div class="form-group col-sm-3">
			<div class="input-group">
				<span class="input-group-addon"><label for="hostname">@</label></span>
				<input type="text" id="hostname_remote" name="hostname_remote" class="form-control" placeholder="Hostname" list="serverlist" required>
				<datalist id="serverlist">
					<?php foreach($this->get('all_servers') as $server) { ?>
					<option value="<?php out($server->hostname)?>">
					<?php } ?>
				</datalist>
			</div>
		</div>
	</div>
	<div class="row">
		<div class="col-sm-5">
			<label for="account_name_s2s" class="sr-only">Account name</label>
			<div class="input-group">
				<span class="input-group-addon">To: </span>
				<span class="input-group-addon"><span class="glyphicon glyphicon-log-in" title="Server account"></span></span>
				<input type="text" id="account_name_s2s" name="account_name" class="form-control" placeholder="Account name" list="accountlist" required pattern=".*[^\s].*">
				<span class="input-group-addon">@<?php out($this->get('server')->hostname)?></span>
			</div>
		</div>
		<div class="col-sm-3">
			<button type="submit" name="request_access" value="server_account" class="btn btn-primary">Request access</button>
			<a href="<?php outurl('/help#getting_access')?>" class="btn btn-info">Help</a>
		</div>
	</div>
</form>
<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
	<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
	<h4>Request group access</h4>
	<div class="row">
		<div class="form-group col-sm-5">
			 <div class="input-group">
				<span class="input-group-addon"><label for="account"><span class="glyphicon glyphicon-list-alt" title="Group account"></span><span class="sr-only">Group name</span></label></span>
				<input type="text" id="group_account" name="group_account" class="form-control" placeholder="Group name" list="grouplist" required>
				<datalist id="grouplist">
					<?php foreach($this->get('all_groups') as $group) { ?>
					<option value="<?php out($group->name)?>">
					<?php } ?>
				</datalist>
			</div>
		</div>
	</div>
	<div class="row">
		<div class="col-sm-5">
			<label for="account_name_group" class="sr-only">Account name</label>
			<div class="input-group">
				<span class="input-group-addon">To: </span>
				<span class="input-group-addon"><span class="glyphicon glyphicon-log-in" title="Server account"></span></span>
				<input type="text" id="account_name_group" name="account_name" class="form-control" placeholder="Account name" list="accountlist" required pattern=".*[^\s].*">
				<span class="input-group-addon">@<?php out($this->get('server')->hostname)?></span>
			</div>
		</div>
		<div class="col-sm-3">
			<button type="submit" name="request_access" value="group" class="btn btn-primary">Request access</button>
			<a href="<?php outurl('/help#getting_access')?>" class="btn btn-info">Help</a>
		</div>
	</div>
</form>
<?php } elseif($this->get('server')->authorization == 'automatic LDAP') { ?>
<p>Access to this server is based on LDAP accounts.</p>
<?php } elseif($this->get('server')->authorization == 'manual LDAP') { ?>
<p>Access to this server is based on LDAP accounts.  Contact the server leaders to get access.</p>
<?php } ?>
<?php if(count($this->get('admined_accounts')) > 0) { ?>
<h2>Managed accounts</h2>
<p>You are a leader for the following accounts on this server:</p>
<div class="ska-scroll-container">
	<table class="table table-bordered table-striped">
		<thead>
			<tr>
				<th>Account</th>
				<th>Sync status</th>
				<th>Account actions</th>
				<th colspan="3">Access granted for</th>
			</tr>
		</thead>
		<tbody>
			<?php foreach($this->get('admined_accounts') as $account) { ?>
			<?php
			$access_list = $account->list_access();
			// Rules inherited through group membership grant access just the same, so list them too
			$access_via = array();
			foreach($account->list_inherited_access() as $inherited) {
				$access_list[] = $inherited['access'];
				$access_via[spl_object_id($inherited['access'])] = $inherited['group'];
			}
			?>
			<tr>
				<th rowspan="<?php out(max(1, count($access_list)))?>">
					<a href="<?php outurl($this->data->relative_request_url.'/'.urlencode($account->name))?>" class="serveraccount"><?php out($account->name) ?></a>
					<?php if($account->pending_requests > 0) { ?>
					<a href="<?php outurl($this->data->relative_request_url.'/'.urlencode($account->name))?>"><span class="badge" title="Pending requests"><?php out(number_format($account->pending_requests))?></span></a>
					<?php } ?>
				</th>
				<td rowspan="<?php out(max(1, count($access_list)))?>">
					<?php if($account->sync_is_pending()) { ?>
					<span class="text-warning">Pending</span>
					<?php } elseif($this->get('server')->sync_status == 'sync success' || ($account->name == 'root' && $this->get('server')->sync_status == 'sync warning')) { ?>
					<span class="text-success">Synced</span>
					<?php } elseif($this->get('server')->sync_status == 'sync warning') { ?>
					<span class="text-warning">Not synced</span>
					<?php } elseif($this->get('server')->sync_status == 'sync failure') { ?>
					<span class="text-danger">Failed</span>
					<?php } ?>
				</td>
				<td rowspan="<?php out(max(1, count($access_list)))?>">
					<a href="<?php outurl($this->data->relative_request_url.'/accounts/'.urlencode($account->name))?>" class="btn btn-default btn-xs"><span class="glyphicon glyphicon-cog"></span> Manage account</a>
				</td>
				<?php if(empty($access_list)) { ?>
				<td colspan="3"><em>No-one</em></td>
				<?php } else { ?>
				<?php
				$count = 0;
				foreach($access_list as $access) {
					$entity = $access->source_entity;
					$count++;
					if($count > 1) out('</tr><tr>', ESC_NONE);
					switch(get_class($entity)) {
					case 'User':
				?>
				<td><a href="<?php outurl('/users/'.urlencode($entity->uid))?>" class="user"><?php out($entity->uid) ?></a></td>
				<td><?php out($entity->name); if(!$entity->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE)?></td>
				<?php
						break;
					case 'ServerAccount':
				?>
				<td><a href="<?php outurl('/servers/'.urlencode($entity->server->hostname).'/accounts/'.urlencode($entity->name))?>" class="serveraccount"><?php out($entity->name.'@'.$entity->server->hostname) ?></a></td>
				<td><em>Server-to-server access</em><?php if($entity->server->key_management == 'decommissioned') out(' <span class="label label-default">Inactive</span>', ESC_NONE) ?></td>
				<?php
						break;
					case 'Group':
				?>
				<td><a href="<?php outurl('/groups/'.urlencode($entity->name))?>" class="group"><?php out($entity->name) ?></a></td>
				<td><em>Group access</em></td>
				<?php
						break;
					}
					$via = $access_via[spl_object_id($access)] ?? null;
					?>
					<td><?php if($via) { ?>via <a href="<?php outurl('/groups/'.urlencode($via->name))?>" class="group"><?php out($via->name) ?></a><?php } else { ?>Direct<?php } ?></td>
					<?php
				}
				?>
				<?php } ?>
			</tr>
			<?php } ?>
		</tbody>
	</table>
</div>
<?php } ?>
<?php } ?>
