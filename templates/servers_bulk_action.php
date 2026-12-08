<?php
##
## Copyright 2021 Leitwerk AG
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
<?php
$plural = $this->data->plural;
$servers_word = $plural ? 'servers' : 'server';
$count = count($this->data->server_names);
$results = $this->get('results');
$access_rules = $this->get('access_rules');
$server_admins = $this->get('server_admins');
// Every form on this page carries the selection along and comes back to its own tab
$form_start = function($tab, $class = '') { ?>
	<form action="<?php outurl($this->data->relative_request_url.'#'.$tab)?>" method="post"<?php if($class) { ?> class="<?php out($class)?>"<?php } ?>>
		<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE);
		foreach($this->data->server_names as $server_name) { ?>
		<input type="hidden" name="selected_servers[]" value="<?php out($server_name) ?>">
		<?php }
};
// The servers that are named in full before the rest is folded away
$shown_names = 8;
?>
<h1>Bulk action for servers</h1>
<?php if($count == 0) { ?>
<p class="alert alert-warning">No server is selected. Tick servers in the <a href="<?php outurl('/servers')?>" class="alert-link">server list</a> first.</p>
<?php return; } ?>

<div class="bulk-selection">
	<div class="bulk-selection-count">
		<strong><?php out($count)?></strong> <?php out($servers_word)?> selected
		<a href="<?php outurl('/servers')?>" class="btn btn-default btn-xs">Change selection</a>
	</div>
	<ul class="bulk-selection-names">
		<?php foreach($this->data->server_names as $n => $server_name) { ?>
		<li<?php if($n >= $shown_names) out(' class="bulk-more"') ?>><a href="<?php outurl('/servers/'.urlencode($server_name))?>" class="server"><?php out($server_name) ?></a></li>
		<?php } ?>
		<?php if($count > $shown_names) { ?>
		<li class="bulk-more-toggle"><button type="button" class="btn btn-link btn-xs" data-bulk-show-all>and <?php out($count - $shown_names)?> more&hellip;</button></li>
		<?php } ?>
	</ul>
</div>

<?php if(!is_null($results)) {
	$failed = false;
	foreach($results as $result) {
		if($result['outcome'] == ServerBulkAction::FAILED) $failed = true;
	}
	?>
<div class="panel panel-<?php out($failed ? 'danger' : 'success')?>" id="bulk_results">
	<div class="panel-heading">
		<h3 class="panel-title"><span class="glyphicon glyphicon-<?php out($failed ? 'warning-sign' : 'ok')?>"></span> Done: <?php out($this->get('result_title'))?> <small><?php out(bulk_results_summary($results))?></small></h3>
	</div>
	<div class="panel-body">
		<?php if(isset($_POST['sync']) && !is_null(SyncDaemonStatus::warning())) { ?>
		<p class="alert alert-danger sync-daemon-warning"><strong><?php out(SyncDaemonStatus::warning())?></strong> The queued syncs start when it runs again.</p>
		<?php } ?>
		<?php show_bulk_results($results) ?>
	</div>
</div>
<?php } ?>

<datalist id="userlist">
	<?php foreach($this->get('all_users') as $user) { ?>
	<option value="<?php out($user->uid)?>" label="<?php out($user->name)?>">
	<?php } ?>
	<?php foreach($this->get('all_groups') as $group) { ?>
	<option value="<?php out($group->name)?>" label="<?php out($group->name)?>">
	<?php } ?>
</datalist>

<p class="bulk-lead">Choose what to do with <?php out($plural ? 'these servers' : 'this server')?>. The selection stays, so you can do several things in a row.</p>
<ul class="nav nav-tabs">
	<li><a href="#sync" data-toggle="tab"><span class="glyphicon glyphicon-refresh"></span> Sync</a></li>
	<li><a href="#settings" data-toggle="tab"><span class="glyphicon glyphicon-cog"></span> Settings</a></li>
	<li><a href="#accounts" data-toggle="tab"><span class="glyphicon glyphicon-log-in"></span> Accounts</a></li>
	<li><a href="#access" data-toggle="tab"><span class="glyphicon glyphicon-lock"></span> Access <span class="badge"><?php out(count($access_rules))?></span></a></li>
	<li><a href="#admins" data-toggle="tab"><span class="glyphicon glyphicon-user"></span> Leaders <span class="badge"><?php out(count($server_admins))?></span></a></li>
</ul>

<div class="tab-content bulk-actions">
	<div class="tab-pane fade" id="sync">
		<h2 class="sr-only">Sync</h2>
		<div class="panel panel-default">
			<div class="panel-heading"><h3 class="panel-title">Sync now</h3></div>
			<div class="panel-body">
				<p class="text-muted">Queues a sync of every selected server. Servers whose keys are not managed by SSH Key Authority and servers that have a sync waiting already are skipped.</p>
				<?php $form_start('sync') ?>
					<button type="submit" name="sync" value="1" class="btn btn-primary"><span class="glyphicon glyphicon-refresh"></span> Sync <?php out($count)?> <?php out($servers_word)?> now</button>
				</form>
			</div>
		</div>
	</div>

	<div class="tab-pane fade" id="settings">
		<h2 class="sr-only">Settings</h2>
		<div class="panel panel-default">
			<div class="panel-heading"><h3 class="panel-title">Change settings</h3></div>
			<div class="panel-body">
				<p class="text-muted">Only what you fill in is changed; everything else keeps the value each server has. A server that has the value already is skipped.</p>
				<?php $form_start('settings', 'form-horizontal') ?>
					<div class="form-group">
						<label for="bulk_key_management" class="col-sm-3 control-label">Key management</label>
						<div class="col-sm-7">
							<select id="bulk_key_management" name="key_management" class="form-control">
								<option value="">Leave unchanged</option>
								<?php foreach($this->get('key_management_modes') as $mode => $description) { ?>
								<option value="<?php out($mode)?>"><?php out($description)?></option>
								<?php } ?>
							</select>
							<p class="help-block">Decommissioning shows the affected servers and asks for confirmation first.</p>
						</div>
					</div>
					<div class="form-group">
						<label for="bulk_port" class="col-sm-3 control-label">SSH port number</label>
						<div class="col-sm-3">
							<input type="number" id="bulk_port" name="port" min="1" max="65535" placeholder="Leave unchanged" class="form-control">
						</div>
					</div>
					<div class="form-group">
						<label for="bulk_jumphosts" class="col-sm-3 control-label">Jumphosts</label>
						<div class="col-sm-7">
							<div class="input-group">
								<span class="input-group-addon">
									<input type="checkbox" id="bulk_set_jumphosts" name="set_jumphosts" value="1" aria-label="Change the jumphosts" data-bulk-enables="bulk_jumphosts">
								</span>
								<input type="text" id="bulk_jumphosts" name="jumphosts" class="form-control" placeholder="Leave unchanged">
							</div>
							<p class="help-block">Tick the box to change the jumphosts; ticked and empty removes them. See the <a href="<?php outurl('/help#jumphost_format')?>">format specification</a>.</p>
						</div>
					</div>
					<div class="form-group">
						<div class="col-sm-offset-3 col-sm-9">
							<button type="submit" name="edit_settings" value="1" class="btn btn-primary">Change settings of <?php out($count)?> <?php out($servers_word) ?></button>
						</div>
					</div>
				</form>
			</div>
		</div>
	</div>

	<div class="tab-pane fade" id="accounts">
		<h2 class="sr-only">Accounts</h2>
		<div class="panel panel-default">
			<div class="panel-heading"><h3 class="panel-title">Add an account</h3></div>
			<div class="panel-body">
				<p class="text-muted">Adds a login account of this name to every selected server that does not have it. To give somebody access to it, continue on the Access tab.</p>
				<?php $form_start('accounts', 'form-inline') ?>
					<div class="form-group">
						<label for="bulk_account_name" class="sr-only">Account name</label>
						<input type="text" id="bulk_account_name" name="account_name" class="form-control" placeholder="Account name, e.g. deploy" required>
					</div>
					<button type="submit" name="add_account" value="1" class="btn btn-primary">Add account to <?php out($count)?> <?php out($servers_word) ?></button>
				</form>
			</div>
		</div>
	</div>

	<div class="tab-pane fade" id="access">
		<h2 class="sr-only">Access</h2>
		<div class="panel panel-default">
			<div class="panel-heading"><h3 class="panel-title">Grant access</h3></div>
			<div class="panel-body">
				<p class="text-muted">Gives a user or group access to the account of this name on every selected server. You see what will happen on each server before anything is changed.</p>
				<?php $form_start('access', 'form-horizontal') ?>
					<div class="form-group">
						<label for="bulk_grant_user" class="col-sm-3 control-label">User or group</label>
						<div class="col-sm-5">
							<input type="text" id="bulk_grant_user" name="user_name" class="form-control" placeholder="User or group name" required list="userlist">
						</div>
					</div>
					<div class="form-group">
						<label for="bulk_grant_account" class="col-sm-3 control-label">Gets access to account</label>
						<div class="col-sm-5">
							<input type="text" id="bulk_grant_account" name="account_name" class="form-control" placeholder="Account name, e.g. root" required>
							<div class="checkbox">
								<label><input type="checkbox" name="create_account" value="1"> Add the account to servers that do not have it (otherwise they are skipped)</label>
							</div>
						</div>
					</div>
					<div class="form-group">
						<div class="col-sm-3 control-label"><a data-toggle="collapse" href="#bulk_access_options">Restrictions <span class="caret"></span></a></div>
						<div class="col-sm-7">
							<p class="form-control-static text-muted">None unless you open this and tick some.</p>
							<div id="bulk_access_options" class="collapse">
								<div class="checkbox">
									<label><input type="checkbox" name="access_option[command][enabled]"> Specify command (<code>command=&quot;command&quot;</code>)</label>
								</div>
								<input type="text" name="access_option[command][value]" aria-label="Command" class="form-control">
								<div class="checkbox">
									<label><input type="checkbox" name="access_option[from][enabled]"> Restrict source address (<code>from=&quot;<abbr title="A pattern-list is a comma-separated list of patterns.  Each pattern can be either a hostname or an IP address, with wildcards (* and ?) allowed.">pattern-list</abbr>&quot;</code>)</label>
								</div>
								<input type="text" name="access_option[from][value]" aria-label="Source address pattern list" class="form-control">
								<div class="checkbox">
									<label><input type="checkbox" name="access_option[no-port-forwarding][enabled]"> Disallow port forwarding (<code>no-port-forwarding</code>)</label>
								</div>
								<div class="checkbox">
									<label><input type="checkbox" name="access_option[no-X11-forwarding][enabled]"> Disallow X11 forwarding (<code>no-X11-forwarding</code>)</label>
								</div>
								<div class="checkbox">
									<label><input type="checkbox" name="access_option[no-pty][enabled]"> Disable terminal (<code>no-pty</code>)</label>
								</div>
							</div>
						</div>
					</div>
					<div class="form-group">
						<div class="col-sm-offset-3 col-sm-9">
							<button type="submit" name="grant_access" value="1" class="btn btn-primary">Review and grant access&hellip;</button>
						</div>
					</div>
				</form>
			</div>
		</div>

		<div class="panel panel-default">
			<div class="panel-heading"><h3 class="panel-title">Revoke access</h3></div>
			<?php if(count($access_rules) == 0) { ?>
			<div class="panel-body">
				<p class="text-muted">The accounts of the selected <?php out($plural ? 'servers have' : 'server has') ?> no access rules.</p>
			</div>
			<?php } else { ?>
			<div class="panel-body">
				<p class="text-muted">The access rules set directly on accounts of the selected <?php out($servers_word) ?>. Revoking removes the rule from that account on every selected server that has it, after you confirmed the list. Access inherited from a group is managed on the page of that group.</p>
			</div>
			<?php $form_start('access') ?>
				<table class="table table-striped table-hover">
					<thead>
						<tr>
							<th>Access for</th>
							<th>To account</th>
							<th>On</th>
							<th></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach($access_rules as $rule) { $entity = $rule['entity']; ?>
						<tr>
							<td>
								<?php switch(get_class($entity)) {
								case 'User': ?>
								<a href="<?php outurl('/users/'.urlencode($entity->uid))?>" class="user"><?php out($entity->uid) ?></a>
								<?php if(!$entity->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE) ?>
								<?php break;
								case 'Group': ?>
								<a href="<?php outurl('/groups/'.urlencode($entity->name))?>" class="group"><?php out($entity->name) ?></a>
								<?php if(!$entity->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE) ?>
								<?php break;
								case 'ServerAccount': ?>
								<a href="<?php outurl('/servers/'.urlencode($entity->server->hostname).'/accounts/'.urlencode($entity->name))?>" class="serveraccount"><?php out($entity->name.'@'.$entity->server->hostname) ?></a>
								<?php break;
								} ?>
							</td>
							<td><code><?php out($rule['account']) ?></code></td>
							<td><?php out($rule['servers']) ?> of <?php out($count) ?> <?php out($servers_word) ?></td>
							<td class="text-right">
								<button type="submit" name="revoke_access" value="<?php out($entity->entity_id.'/'.$rule['account']) ?>" class="btn btn-default btn-xs"><span class="glyphicon glyphicon-trash"></span> Revoke&hellip;</button>
							</td>
						</tr>
						<?php } ?>
					</tbody>
				</table>
			</form>
			<?php } ?>
		</div>
	</div>

	<div class="tab-pane fade" id="admins">
		<h2 class="sr-only">Leaders</h2>
		<div class="panel panel-default">
			<div class="panel-heading"><h3 class="panel-title">Add a leader</h3></div>
			<div class="panel-body">
				<p class="text-muted">Makes a user or group leader of every selected server. One mail tells them which servers they can manage now.</p>
				<?php $form_start('admins', 'form-inline') ?>
					<div class="form-group">
						<label for="user_name" class="sr-only">User or group name</label>
						<input type="text" id="user_name" name="user_name" class="form-control" placeholder="User or group name" required list="userlist">
					</div>
					<button type="submit" name="add_admin" value="1" class="btn btn-primary">Add leader to <?php out($count)?> <?php out($servers_word) ?></button>
				</form>
			</div>
		</div>

		<div class="panel panel-default">
			<div class="panel-heading"><h3 class="panel-title">Remove a leader</h3></div>
			<?php if(count($server_admins) == 0) { ?>
			<div class="panel-body">
				<p class="text-danger">The selected <?php out($plural ? 'servers do' : 'server does') ?> not have any leaders.</p>
			</div>
			<?php } else { ?>
			<div class="panel-body">
				<p class="text-muted">The leaders of the selected <?php out($servers_word) ?>. Removing takes the leader off every selected server at once; no mail is sent.</p>
			</div>
			<?php $form_start('admins') ?>
				<table class="table table-striped table-hover">
					<thead>
						<tr>
							<th>Leader</th>
							<th>Name</th>
							<th>Of</th>
							<th></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach($server_admins as $tuple) {
							$admin = $tuple[0];
							$count_affected = $tuple[1];
							$is_user = get_class($admin) == 'User';
							if(!$is_user && get_class($admin) != 'Group') continue;
							?>
						<tr>
							<?php if($is_user) { ?>
							<td><a href="<?php outurl('/users/'.urlencode($admin->uid))?>" class="user"><?php out($admin->uid) ?></a></td>
							<?php } else { ?>
							<td><a href="<?php outurl('/groups/'.urlencode($admin->name))?>" class="group"><?php out($admin->name) ?></a></td>
							<?php } ?>
							<td><?php out($admin->name); if(!$admin->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE) ?></td>
							<td><?php out($count_affected) ?> of <?php out($count) ?> <?php out($servers_word) ?></td>
							<td class="text-right">
								<button type="submit" name="delete_admin" value="<?php out($admin->id) ?>" class="btn btn-default btn-xs" data-confirm="Remove this leader from <?php out($count_affected) ?> <?php out($count_affected == 1 ? 'server' : 'servers') ?>?"><span class="glyphicon glyphicon-trash"></span> Remove</button>
							</td>
						</tr>
						<?php } ?>
					</tbody>
				</table>
			</form>
			<?php } ?>
		</div>
	</div>
</div>
