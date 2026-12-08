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

function show_event($event) {
	$json = json_decode($event->details);
	$details = hesc($event->details);
	switch($json->action) {
	case 'Server add':
		$details = 'Added server to key management';
		break;
	case 'Group add':
		$details = 'Created group';
		break;
	case 'Account add':
		$details = 'Added account '.hesc($json->value);
		break;
	case 'Account remove':
		// Legacy event type
		$details = 'Removed account '.hesc($json->value);
		break;
	case 'Access request':
		$details = 'Requested access for '.show_event_participant($json->value);
		break;
	case 'Access approve':
		$details = 'Approved access for '.show_event_participant($json->value);
		break;
	case 'Access reject':
		$details = 'Rejected access for '.show_event_participant($json->value);
		break;
	case 'Access add':
		$details = 'Added access for '.show_event_participant($json->value);
		break;
	case 'Access remove':
		$details = 'Removed access for '.show_event_participant($json->value);
		break;
	case 'Administrator add':
		$details = 'Added leader '.show_event_participant($json->value);
		break;
	case 'Administrator remove':
		$details = 'Removed leader '.show_event_participant($json->value);
		break;
	case 'Member add':
		$details = 'Added member '.show_event_participant($json->value);
		break;
	case 'Member remove':
		$details = 'Removed member '.show_event_participant($json->value);
		break;
	case 'Pubkey add':
		$details = 'Added public key '.hesc($json->value);
		break;
	case 'Pubkey remove':
		$details = 'Removed public key '.hesc($json->value);
		break;
	case 'Setting update':
		$details = hesc($json->field).' changed from <q>'.hesc($json->oldvalue).'</q> to <q>'.hesc($json->value).'</q>';
		break;
	case 'Sync status change':
		$details = 'Sync status: '.hesc($json->value);
		break;
	case 'Alias add':
		$details = 'Added alias '.hesc($json->value);
		if(isset($json->merged)) {
			$details = 'Made '.hesc($json->value).' an alias of this server and took over what it held';
			if(!empty($json->accounts_moved)) $details .= '; accounts moved here: '.hesc(str_replace(' ', ', ', $json->accounts_moved));
			if(!empty($json->accounts_combined)) $details .= '; accounts combined: '.hesc(str_replace(' ', ', ', $json->accounts_combined));
		}
		break;
	case 'Alias remove':
		$details = 'Removed alias '.hesc($json->value);
		break;
	case 'Account move':
		$details = 'Moved here from '.hesc($json->value).', which became an alias of '.hesc($json->to);
		break;
	case 'Account merge':
		$details = 'Combined with the account of the same name on '.hesc($json->value).', which became an alias of this server';
		if(isset($json->taken)) $details .= '; that account was not in use there, nothing was taken over';
		if(!empty($json->kept_own)) {
			$kept = array();
			foreach(explode(' ', $json->kept_own) as $participant) $kept[] = show_event_participant($participant);
			$details .= '; rules that both had were kept as they were here, for: '.implode(', ', $kept);
		}
		break;
	case 'Supervision change':
		// Findings of the scan for external keys that came or went (text from target servers: escaped)
		$parts = array();
		foreach(array('added' => 'new', 'removed' => 'no longer reported') as $key => $label) {
			if(empty($json->{$key})) continue;
			$quoted = array();
			foreach($json->{$key} as $finding) $quoted[] = '<q>'.hesc($finding).'</q>';
			$parts[] = $label.': '.implode(', ', $quoted);
		}
		$details = 'External key supervision, '.implode('; ', $parts);
		break;
	}
	?>
	<tr>
		<td>
			<?php if(get_class($event) == 'ServerEvent') { ?>
			<a href="<?php outurl('/servers/'.urlencode($event->server->hostname))?>" class="server"><?php out($event->server->hostname) ?></a>
			<?php } elseif(get_class($event) == 'UserEvent') { ?>
			<a href="<?php outurl('/users/'.urlencode($event->user->uid))?>" class="user"><?php out($event->user->uid) ?></a>
			<?php } elseif(get_class($event) == 'ServerAccountEvent') { ?>
			<a href="<?php outurl('/servers/'.urlencode($event->account->server->hostname).'/accounts/'.urlencode($event->account->name))?>" class="serveraccount"><?php out($event->account->name.'@'.$event->account->server->hostname) ?></a>
			<?php } elseif(get_class($event) == 'GroupEvent') { ?>
			<a href="<?php outurl('/groups/'.urlencode($event->group->name))?>" class="group"><?php out($event->group->name) ?></a>
			<?php } ?>
		</td>
		<td><a href="<?php outurl('/users/'.urlencode($event->actor->uid))?>" class="user"><?php out($event->actor->uid) ?></a></td>
		<td><?php out($details, ESC_NONE) ?></td>
		<td class="nowrap"><?php out($event->date) ?></td>
	</tr>
	<?php
}
function show_event_participant($participant) {
	list($type, $name) = explode(':', $participant, 2);
	if($type == 'user') {
		return '<a href="'.rrurl('/users/'.urlencode($name)).'" class="user">'.hesc($name).'</a>';
	} elseif($type == 'account') {
		list($account, $server) = explode('@', $name, 2);
		return '<a href="'.rrurl('/servers/'.urlencode($server).'/accounts/'.urlencode($account)).'" class="serveraccount">'.hesc($name).'</a>';
	} elseif($type == 'group') {
		return '<a href="'.rrurl('/groups/'.urlencode($name)).'" class="group">'.hesc($name).'</a>';
	} else {
		return hesc($participant);
	}
}
function keygen_help($box_position) {
	?>
	<ul class="nav nav-tabs">
		<li><a href="#windows_instructions" data-toggle="tab">Windows</a></li>
		<li><a href="#mac_instructions" data-toggle="tab">Mac</a></li>
		<li><a href="#linux_instructions" data-toggle="tab">Linux</a></li>
	</ul>
	<div class="tab-content clearfix">
		<div class="tab-pane fade" id="windows_instructions">
				<aside class="pull-right"><img src="/windows-key-generator.gif" class="img-rounded img-responsive"></aside>
			<p>On Windows you will typically use the <a href="https://mobaxterm.mobatek.net/download-home-edition.html">MobaXterm MobaKeyGen</a> application to generate your key pair.</p>
			<ol>
				<li>Download and run the latest Windows installer from the <a href="https://mobaxterm.mobatek.net/download-home-edition.html">MobaXterm download page</a>.
				<li>Start MobaXterm.
				<li>In the MobaXterm window open key generator by opening Tools -> MobaKeyGen (SSH Key Generator).
				<li>Select the type of key to generate. EdDSA (ED25519) is preferred, ECDSA is also accepted. Less preffered is RSA (4096 bit). <strong>Weaker keys are not acceptable !</strong>
				<li>For EdDSA, use variant ED25519. For ECDSA, use either the nistp384 or nistp521 curve. For RSA, enter "4096" as the number of bits in the generated key.
				<li>Click the Generate button. Do not forget to generate required randomnes by moving your cursor over the blank area.
				<li>Provide a comment for the key: it is a very good idea to include your user name and the current date in the comment to make the key easier to identify.
				<li><strong>Provide a key passphrase.</strong> You will need this every time you'll be loading the key into the ssh agent.
				<li>Save the private key to your local machine.
				<li>Select and copy the contents of the "Public key for pasting into OpenSSH server" section at the top of the window (scrollable, make sure to select all).
				<?php if(!is_null($box_position)) { ?>
				<li>Paste the public key that you just copied into the box <?php out($box_position)?> and click the "Add public key" button.
				<?php } ?>
			</ol>
			<div class="alert alert-info">
				<strong>Note:</strong> if you are not using MobaXterm to connect, you may need to export your private key into OpenSSH format to use it. You can do this from the Conversions menu.
			</div>
			<div class="alert alert-info">
				<strong>Note:</strong> if you are using Cygwin or MSYS bash, the instructions for Linux can be used instead.
			</div>
		</div>
		<div class="tab-pane fade" id="mac_instructions">
			<p>On Mac you can generate a key pair with the ssh-keygen command.</p>
			<ol>
				<li>Start the "Terminal" program.
				<li>Run the following command: <code>ssh-keygen -t ed25519 -C '<var>comment</var>'</code>, replacing '<var>comment</var>' with your own comment - a good idea is to include your user name and the current date in the comment to make the key easier to identify.
				<li><strong>Make sure that you give the key a passphrase when prompted.</strong>
				<li>Run <code>cat ~/.ssh/id_ed25519.pub</code>.  The output is your public key.  Copy it into your clipboard.
				<?php if(!is_null($box_position)) { ?>
				<li>Paste the public key that you just copied into the box <?php out($box_position)?> and click the "Add public key" button.
				<?php } ?>
			</ol>
		</div>
		<div class="tab-pane fade" id="linux_instructions">
			<p>On Linux you can generate a key pair with the ssh-keygen command.</p>
			<ol>
				<li>Open a terminal on your machine
				<li>
					Run the following command: <code>ssh-keygen -t ed25519 -C '<var>comment</var>'</code>, replacing '<var>comment</var>' with your own comment - a good idea is to include your user name and the current date in the comment to make the key easier to identify.
					<div class="alert alert-info">
						Note: if this command fails with a message of "ssh-keygen: command not found", you need to install the openssh-client package: <code>sudo apt-get install openssh-client</code> on Debian-based systems.
					</div>
				<li><strong>Make sure that you give the key a passphrase when prompted.</strong>
				<li>Run <code>cat ~/.ssh/id_ed25519.pub</code>.  The output is your public key.  Copy it into your clipboard.
				<?php if(!is_null($box_position)) { ?>
				<li>Paste the public key that you just copied into the box <?php out($box_position)?> and click the "Add public key" button.
				<?php } ?>
			</ol>
		</div>
	</div>
	<?php
}

function pubkey_json($pubkey, $include_keydata = true, $include_owner = true) {
	$json = new StdClass;
	if($include_keydata) {
		$json->keydata = $pubkey->export();
	}
	$json->creation_date = $pubkey->creation_date;
	$json->type = $pubkey->type;
	$json->keysize = $pubkey->keysize;
	$json->fingerprint = $pubkey->fingerprint_md5;
	$json->fingerprint_md5 = $pubkey->fingerprint_md5;
	$json->fingerprint_sha256 = $pubkey->fingerprint_sha256;
	$json->deletion_date = $pubkey->deletion_date;
	if($include_owner) {
		$json->owner = new StdClass;
		$json->owner->type = get_class($pubkey->owner);
		if(get_class($pubkey->owner) == 'User') {
			$json->owner->uid = $pubkey->owner->uid;
		} elseif(get_class($pubkey->owner) == 'ServerAccount') {
			$json->owner->hostname = $pubkey->owner->server->hostname;
		}
		$json->owner->name = $pubkey->owner->name;
	}
	return $json;
}
/**
 * Output a text that is given as a list of parts: plain strings, entities (shown as links to their pages) and
 * arrays for markup: array('code' => text), or array('url' => relative url, 'text' => link text).
 * Everything is escaped here, so the parts must not contain HTML.
 * @param array $parts the parts to output
 */
function show_parts(array $parts) {
	foreach($parts as $part) {
		try {
			if(is_array($part)) {
				if(isset($part['code'])) {
					?><code><?php out($part['code']) ?></code><?php
				} elseif(isset($part['url'])) {
					?><a href="<?php outurl($part['url']) ?>"><?php out($part['text'] ?? $part['url']) ?></a><?php
				}
			} elseif($part instanceof User) {
				?><a href="<?php outurl('/users/'.urlencode($part->uid)) ?>" class="user"><?php out($part->uid) ?></a><?php
				if(!$part->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE);
			} elseif($part instanceof Group) {
				?><a href="<?php outurl('/groups/'.urlencode($part->name)) ?>" class="group"><?php out($part->name) ?></a><?php
				if(!$part->active) out(' <span class="label label-default">Inactive</span>', ESC_NONE);
			} elseif($part instanceof ServerAccount) {
				?><a href="<?php outurl('/servers/'.urlencode($part->server->hostname).'/accounts/'.urlencode($part->name)) ?>" class="serveraccount"><?php out($part->name.'@'.$part->server->hostname) ?></a><?php
			} elseif($part instanceof Server) {
				?><a href="<?php outurl('/servers/'.urlencode($part->hostname)) ?>" class="server"><?php out($part->hostname) ?></a><?php
			} elseif($part instanceof PublicKey) {
				?><a href="<?php outurl('/pubkeys/'.urlencode($part->id)) ?>"><code><?php out($part->type.' SHA256:'.$part->fingerprint_sha256) ?></code></a><?php
			} else {
				out((string)$part);
			}
		} catch(Exception $e) {
			// An entity that a rule refers to no longer exists
			?><em>(deleted)</em><?php
		}
	}
}

/**
 * Output the icon for the status of a finding of the "Troubleshoot access" tool.
 * @param string $status 'ok', 'fail', 'warn', 'unknown' or 'info'
 */
function show_finding_icon($status) {
	$icons = array(
		'ok' => array('glyphicon-ok-sign text-success', 'OK'),
		'fail' => array('glyphicon-remove-sign text-danger', 'Problem'),
		'warn' => array('glyphicon-exclamation-sign text-warning', 'Warning'),
		'unknown' => array('glyphicon-question-sign text-muted', 'Unknown'),
		'info' => array('glyphicon-info-sign text-info', 'Note'),
	);
	list($class, $title) = $icons[$status] ?? $icons['info'];
	?><span class="glyphicon <?php out($class) ?>" title="<?php out($title) ?>"></span><span class="sr-only"><?php out($title) ?>:</span><?php
}

/**
* The table of what a bulk action did (or, before a confirmation, would do) to each server
* @param array $results as returned by ServerBulkAction
* @param bool $planned true if nothing has been done yet
*/
function show_bulk_results(array $results, bool $planned = false) {
	$labels = array(
		ServerBulkAction::CHANGED => array('success', $planned ? 'Will change' : 'Changed'),
		ServerBulkAction::SKIPPED => array('default', $planned ? 'Will be skipped' : 'Skipped'),
		ServerBulkAction::FAILED => array('danger', 'Failed'),
	);
	?>
	<div class="ska-scroll-container">
		<table class="table table-condensed table-bordered bulk-results">
			<thead>
				<tr>
					<th>Server</th>
					<th>Result</th>
					<th>Details</th>
				</tr>
			</thead>
			<tbody>
				<?php foreach($results as $result) { list($class, $label) = $labels[$result['outcome']]; ?>
				<tr>
					<td><a href="<?php outurl('/servers/'.urlencode($result['server']->hostname))?>" class="server"><?php out($result['server']->hostname)?></a></td>
					<td><span class="label label-<?php out($class)?>"><?php out($label)?></span></td>
					<td><?php out($result['detail'])?></td>
				</tr>
				<?php } ?>
			</tbody>
		</table>
	</div>
	<?php
}

/**
* One sentence that counts the outcomes of a bulk action
* @param array $results as returned by ServerBulkAction
* @param bool $planned true if nothing has been done yet
* @return string e.g. "12 servers changed, 3 skipped"
*/
function bulk_results_summary(array $results, bool $planned = false) {
	$counts = array(ServerBulkAction::CHANGED => 0, ServerBulkAction::SKIPPED => 0, ServerBulkAction::FAILED => 0);
	foreach($results as $result) {
		$counts[$result['outcome']]++;
	}
	$changed = $counts[ServerBulkAction::CHANGED];
	$text = $changed.' server'.($changed == 1 ? '' : 's').($planned ? ' will change' : ' changed');
	if($counts[ServerBulkAction::SKIPPED] > 0) $text .= ', '.$counts[ServerBulkAction::SKIPPED].($planned ? ' will be skipped' : ' skipped');
	if($counts[ServerBulkAction::FAILED] > 0) $text .= ', '.$counts[ServerBulkAction::FAILED].' failed';
	return $text;
}
