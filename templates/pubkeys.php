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

function show_key(ExternalKey $key, array $buttons, string $relative_request_url, string $csrf_field) {
	?>
	<div class="panel panel-default">
		<dl class="panel-body">
			<dt>Key data</dt>
			<dd><pre><?php out($key->type) ?> <?php out($key->keydata) ?></pre></dd>
			<dt>Occurrences</dt>
			<dd>
				<div class="ska-scroll-container">
					<table class="table">
						<thead>
							<tr>
								<th>Location</th>
								<th>Key comment</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($key->occurrence as $occurrence) { ?>
							<tr>
								<td><?php out($occurrence->account_name) ?>@<?php out($occurrence->hostname) ?></td>
								<td><?php out($occurrence->comment) ?></td>
							</tr>
							<?php } ?>
						</tbody>
					</table>
				</div>
			</dd>
			<dt>Actions</dt>
			<dd>
				<form method="post" action="<?php outurl($relative_request_url)?>">
					<?php out($csrf_field, ESC_NONE) ?>
					<?php if (in_array('allow', $buttons)) { ?>
					<button type="submit" name="allow" value="<?php out($key->id) ?>" class="btn btn-default btn-xs">Allow</button>
					<?php } ?>
					<?php if (in_array('deny', $buttons)) { ?>
					<button type="submit" name="deny" value="<?php out($key->id) ?>" class="btn btn-default btn-xs">Deny</button>
					<?php } ?>
				</form>
			</dd>
		</dl>
	</div>
	<?php
}

?>
<h1>Public keys</h1>
<ul class="nav nav-tabs">
	<li><a href="#managed" data-toggle="tab">Managed keys</a></li>
	<li><a href="#new" data-toggle="tab">New keys</a></li>
	<li><a href="#allowed" data-toggle="tab">Allowed keys</a></li>
	<li><a href="#denied" data-toggle="tab">Denied keys</a></li>
</ul>
<div class="tab-content">
	<div class="tab-pane fade in active" id="managed">
		<h2 class="sr-only">Managed keys</h2>
		<p><a href="<?php outurl('/pubkeys.json') ?>" class="btn btn-default btn-xs">
			<span class="glyphicon glyphicon-console"></span> JSON
		</a></p>
		<div class="panel-group">
			<div class="panel panel-default">
				<div class="panel-heading">
					<h3 class="panel-title">Filter options</h3>
				</div>
				<div id="search_filter">
					<div class="panel-body">
						<form>
							<div class="row">
								<div class="col-md-6 form-group">
									<label for="fingerprint-search">Fingerprint</label>
									<input type="text" id="fingerprint-search" name="fingerprint" class="form-control" value="<?php out($this->get('filter')['fingerprint'])?>">
								</div>
								<div class="col-md-2 form-group">
									<label for="type-search">Key type</label>
									<input type="text" id="type-search" name="type" class="form-control" value="<?php out($this->get('filter')['type'])?>">
								</div>
								<div class="col-md-2 form-group">
									<label for="keysize-min">Min key size</label>
									<div class="input-group">
										<span class="input-group-addon">≥</span>
										<input type="text" id="keysize-min" name="keysize-min" class="form-control" value="<?php out($this->get('filter')['keysize-min'])?>">
									</div>
								</div>
								<div class="col-md-2 form-group">
									<label for="keysize-max">Max key size</label>
									<div class="input-group">
										<span class="input-group-addon">≤</span>
										<input type="text" id="keysize-max" name="keysize-max" class="form-control" value="<?php out($this->get('filter')['keysize-max'])?>">
									</div>
								</div>
							</div>
							<button type="submit" class="btn btn-primary">Display results</button>
						</form>
					</div>
				</div>
			</div>
		</div>
		<p><?php $total = count($this->get('pubkeys')); out(number_format($total).' public key'.($total == 1 ? '' : 's').' found'); ?></p>
		<div class="ska-scroll-container">
			<table class="table table-striped">
				<thead>
					<tr>
						<th class="fingerprint">Fingerprint</th>
						<th>Creation Date</th>
						<th>Deletion Date</th>
						<th>Type</th>
						<th>Size</th>
						<th>Comment</th>
						<th>Owner</th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach($this->get('pubkeys') as $pubkey) {
					?>
					<tr<?php if ($pubkey->deletion_date !== null) { out(' class="deleted"', ESC_NONE); } ?>>
						<td>
							<a href="<?php outurl('/pubkeys/'.urlencode($pubkey->id))?>">
								<span class="fingerprint_md5"><?php out($pubkey->fingerprint_md5)?></span>
								<span class="fingerprint_sha256"><?php out($pubkey->fingerprint_sha256)?></span>
							</a>
						</td>
						<td><?php out($pubkey->format_creation_date()) ?></td>
						<td><?php out($pubkey->format_deletion_date()) ?></td>
						<td class="nowrap"><?php out($pubkey->type)?></td>
	<?php
		// Highlight insufficient key sizes based on algorithm type
		// Use configured minimums if provided via security_config
		$security_config = $this->get('security_config');
		$min_rsa = isset($security_config['min_rsa_bits']) && intval($security_config['min_rsa_bits']) >= 2048 ? intval($security_config['min_rsa_bits']) : 4096;
		$min_ecdsa = isset($security_config['min_ecdsa_bits']) && intval($security_config['min_ecdsa_bits']) >= 256 ? intval($security_config['min_ecdsa_bits']) : 384;
		$min_ed25519 = isset($security_config['min_ed25519_bits']) && intval($security_config['min_ed25519_bits']) >= 256 ? intval($security_config['min_ed25519_bits']) : 256;
		$min_bits = $min_rsa; // default for ssh-rsa and other ssh-*
		if(strpos($pubkey->type, 'ecdsa-sha2-') === 0) {
			$min_bits = $min_ecdsa;
		} elseif($pubkey->type === 'ssh-ed25519') {
			$min_bits = $min_ed25519;
		}
	?>
	<td<?php if($pubkey->keysize < $min_bits) out(' class="danger"', ESC_NONE)?>><?php out($pubkey->keysize)?></td>
						<td><?php out($pubkey->comment)?></td>
						<td>
							<?php
							switch(get_class($pubkey->owner)) {
							case 'User':
							?>
							<a href="<?php outurl('/users/'.urlencode($pubkey->owner->uid))?>" class="user"><?php out($pubkey->owner->uid)?></a>
							<?php if(!$pubkey->owner->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE) ?>
							<?php
								break;
							case 'ServerAccount':
							?>
							<a href="<?php outurl('/servers/'.urlencode($pubkey->owner->server->hostname))?>/accounts/<?php out($pubkey->owner->name, ESC_URL)?>" class="serveraccount"><?php out($pubkey->owner->name.'@'.$pubkey->owner->server->hostname)?></a>
							<?php if($pubkey->owner->server->key_management == 'decommissioned') out(' <span class="label label-default">Inactive</span>', ESC_NONE) ?>
							<?php
								break;
							}
							?>
						</td>
						<td>
							<?php if ($pubkey->deletion_date !== null) { ?>
								<i class="glyphicon glyphicon-remove"></i> Deleted
							<?php } ?>
						</td>
					</tr>
					<?php
					}
					?>
				</tbody>
			</table>
		</div>
	</div>
	<div class="tab-pane fade" id="new">
		<h2 class="sr-only">New keys</h2>
		<?php
		if (empty($this->get('new_keys'))) {
			?><p>There are currently no new, unknown keys.</p><?php
		} else {
			foreach ($this->get('new_keys') as $newkey) {
				show_key($newkey, ['allow', 'deny'], $this->data->relative_request_url, $this->get('active_user')->get_csrf_field());
			}
		}
		?>
		<h2>Errors while scanning for new keys</h2>
		<?php
		// What is stored per server, sorted by how much it matters: problems are listed in full, servers
		// that were not reached and servers where the scan may not look at everything only by name.
		$scan_problems = [];
		$scan_not_scanned = [];
		$scan_limited = [];
		foreach ($this->get('supervise_errors') as $server) {
			$report = SupervisionReport::of_server($server);
			if ($report->has_problems()) $scan_problems[] = [$server, $report];
			if ($report->was_not_scanned()) $scan_not_scanned[] = [$server, $report];
			elseif ($report->is_limited()) $scan_limited[] = [$server, $report];
		}
		if (empty($scan_problems)) {
			?><p>There were no errors during the scan for new, unknown keys.</p><?php
		} else {
			?><p>The following errors occurred while scanning for new, unknown keys:</p><?php
			foreach ($scan_problems as list($server, $report)) { ?>
			<h4><a href="<?php outurl('/servers/'.urlencode($server->hostname)) ?>" class="server"><?php out($server->hostname) ?></a></h4>
			<pre><?php out(implode("\n", $report->problems)) ?></pre>
			<?php }
		}
		if (!empty($scan_not_scanned)) { ?>
		<h3>Servers that were not scanned</h3>
		<p>The last scan did not look at <?php out(count($scan_not_scanned)) ?> <?php out(count($scan_not_scanned) == 1 ? 'server' : 'servers') ?>, in most cases because the server could not be reached. Keys found there earlier stay listed.</p>
		<p><a data-toggle="collapse" href="#scan_not_scanned">Show the servers</a></p>
		<div id="scan_not_scanned" class="collapse">
			<table class="table table-condensed">
				<thead><tr><th>Server</th><th>Reason</th></tr></thead>
				<tbody>
					<?php foreach ($scan_not_scanned as list($server, $report)) { ?>
					<tr>
						<td class="nowrap"><a href="<?php outurl('/servers/'.urlencode($server->hostname)) ?>" class="server"><?php out($server->hostname) ?></a></td>
						<td><?php out(implode('; ', $report->not_scanned)) ?></td>
					</tr>
					<?php } ?>
				</tbody>
			</table>
		</div>
		<?php }
		if (!empty($scan_limited)) { ?>
		<h3>Servers with limited supervision</h3>
		<p>On <?php out(count($scan_limited)) ?> <?php out(count($scan_limited) == 1 ? 'server' : 'servers') ?> the scan may not look at everything, because the <code>keys-sync</code> user has no access to some home directories or to the sshd configuration. This is not an error, but keys in files the scan cannot read are not found.</p>
		<p><a data-toggle="collapse" href="#scan_limited">Show the servers</a></p>
		<div id="scan_limited" class="collapse">
			<table class="table table-condensed">
				<thead><tr><th>Server</th><th>What the scan may not look at</th></tr></thead>
				<tbody>
					<?php foreach ($scan_limited as list($server, $report)) { ?>
					<tr>
						<td class="nowrap"><a href="<?php outurl('/servers/'.urlencode($server->hostname)) ?>" class="server"><?php out($server->hostname) ?></a></td>
						<td><?php foreach ($report->limits as $limit) { out(ucfirst($limit)); ?><br><?php } ?></td>
					</tr>
					<?php } ?>
				</tbody>
			</table>
		</div>
		<?php }
		?>
	</div>
	<div class="tab-pane fade" id="allowed">
		<h2 class="sr-only">Allowed keys</h2>
		<?php
		if (empty($this->get('allowed_keys'))) {
			?><p>There are currently no explicitly allowed keys.</p><?php
		} else {
			foreach ($this->get('allowed_keys') as $newkey) {
				show_key($newkey, ['deny'], $this->data->relative_request_url, $this->get('active_user')->get_csrf_field());
			}
		}
		?>
	</div>
	<div class="tab-pane fade" id="denied">
		<h2 class="sr-only">Denied keys</h2>
		<?php
		if (empty($this->get('denied_keys'))) {
			?><p>There are currently no explicitly denied keys.</p><?php
		} else {
			foreach ($this->get('denied_keys') as $newkey) {
				show_key($newkey, ['allow'], $this->data->relative_request_url, $this->get('active_user')->get_csrf_field());
			}
		}
		?>
	</div>
</div>
