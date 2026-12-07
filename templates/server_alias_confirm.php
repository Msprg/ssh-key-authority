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
$server = $this->get('server');
$keeper = $this->get('keeper');
$plan = $this->get('plan');
$count = function($number, $one, $many) { return $number.' '.($number == 1 ? $one : $many); };
?>
<h1>Add <?php out($server->hostname)?> as alias of <?php out($keeper->hostname)?></h1>
<p>Use this when both entries are the same machine. Nothing has been changed yet.</p>
<?php foreach($plan['warnings'] as $warning) { ?>
<div class="alert alert-warning"><?php out($warning) ?></div>
<?php } ?>
<h2>What will happen</h2>
<ul class="alias-plan">
	<li>The entry <strong><?php out($server->hostname)?></strong> is removed. <strong><?php out($keeper->hostname)?></strong> stays and gets <?php out(count($plan['aliases']) == 1 ? 'the alias' : 'the aliases')?> <code><?php out(implode(', ', $plan['aliases']))?></code>.</li>
	<?php if(count($plan['moved']) > 0) { ?>
	<li><?php out(count($plan['moved']) == 1 ? 'This account moves' : 'These accounts move')?> to <?php out($keeper->hostname)?> with <?php out(count($plan['moved']) == 1 ? 'its' : 'their')?> access rules, keys, leaders and group memberships: <strong><?php out(implode(', ', $plan['moved']))?></strong></li>
	<?php } ?>
	<?php foreach($plan['combined'] as $account) { ?>
	<li>
		Both have the account <strong><?php out($account['name'])?></strong>.
		<?php
		$moves = array();
		if($account['rules'] > 0) $moves[] = $count($account['rules'], 'access rule', 'access rules');
		if($account['keys'] > 0) $moves[] = $count($account['keys'], 'key', 'keys');
		if($account['groups'] > 0) $moves[] = $count($account['groups'], 'group membership', 'group memberships');
		if($account['leaders'] > 0) $moves[] = $count($account['leaders'], 'leader', 'leaders');
		if(count($moves) > 0) {
			out('Moved to the account on '.$keeper->hostname.': '.implode(', ', $moves).'.');
		} else {
			out('Nothing needs to be moved.');
		}
		if($account['same_rules'] > 0) out(' '.$count($account['same_rules'], 'rule exists', 'rules exist').' on both; the one on '.$keeper->hostname.' stays as it is, with its options.');
		if($account['own_rules'] > 0) out(' '.$count($account['own_rules'], 'rule', 'rules').' between the two accounts of this name '.($account['own_rules'] == 1 ? 'is' : 'are').' dropped: they become one account.');
		?>
	</li>
	<?php } ?>
	<?php foreach($plan['dropped'] as $name) { ?>
	<li>Both have the account <strong><?php out($name)?></strong>, but it was removed from <?php out($server->hostname)?> (or only asked for there). Nothing of it is taken over; the account on <?php out($keeper->hostname)?> stays as it is.</li>
	<?php } ?>
	<?php if(count($plan['leaders']) > 0) { ?>
	<li><?php out($keeper->hostname)?> gets <?php out(count($plan['leaders']) == 1 ? 'this leader' : 'these leaders')?>: <?php out(implode(', ', array_map(function($leader) { return substr($leader, strpos($leader, ':') + 1); }, $plan['leaders'])))?></li>
	<?php } ?>
	<?php if($plan['notes'] > 0) { ?>
	<li><?php out($count($plan['notes'], 'note moves', 'notes move'))?> to <?php out($keeper->hostname)?>.</li>
	<?php } ?>
	<li>The log of <?php out($server->hostname)?> becomes part of the log of <?php out($keeper->hostname)?>.</li>
	<li>A sync of <?php out($keeper->hostname)?> is requested.</li>
</ul>
<?php if(count($plan['settings']) > 0) { ?>
<h2>Settings that differ</h2>
<p>The settings of <?php out($keeper->hostname)?> apply afterwards; those of <?php out($server->hostname)?> are dropped.</p>
<table class="table table-condensed alias-settings">
	<thead>
		<tr><th>Setting</th><th><?php out($keeper->hostname)?> (kept)</th><th><?php out($server->hostname)?> (dropped)</th></tr>
	</thead>
	<tbody>
		<?php foreach($plan['settings'] as $setting) { ?>
		<tr><td><?php out($setting['label'])?></td><td><?php out($setting['keeper'] === '' ? '-' : $setting['keeper'])?></td><td><?php out($setting['duplicate'] === '' ? '-' : $setting['duplicate'])?></td></tr>
		<?php } ?>
	</tbody>
</table>
<?php } ?>
<p>This cannot be undone with one click: to separate the two again, the alias has to be removed and the second server added and set up anew.</p>
<form method="post" action="<?php outurl($this->data->relative_request_url)?>">
	<?php out($this->get('active_user')->get_csrf_field(), ESC_NONE) ?>
	<button type="submit" name="alias_of_confirm" value="<?php out($keeper->hostname)?>" class="btn btn-primary">Add <?php out($server->hostname)?> as alias of <?php out($keeper->hostname)?></button>
	<a href="<?php outurl('/servers/'.urlencode($server->hostname))?>" class="btn btn-default">Cancel</a>
</form>
