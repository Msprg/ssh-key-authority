<?php
##
## Copyright 2021 Leitwerk AG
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
 * Send a mail, informing that a user or groups has been added as leader for multiple servers
 *
 * @param Entity $entity User or Group that was added as leader
 * @param array $affected_servers Array of servers where the given leader has been added
 */
function send_bulk_add_mail(Entity $entity, array $affected_servers) {
	global $active_user, $config;

	$servers_desc = count($affected_servers) == 1 ? "1 server" : count($affected_servers) . " servers";

	$email = new Email;
	$email->subject = "Leader for $servers_desc";
	$email->add_cc($config['email']['report_address'], $config['email']['report_name']);
	switch(get_class($entity)) {
		case 'User':
			$email->add_recipient($entity->email, $entity->name);
			$email->body = "{$active_user->name} ({$active_user->uid}) has added you as a server leader for the following $servers_desc:\n";
			foreach ($affected_servers as $server) {
				$email->body .= "- {$server->hostname}\n";
			}
			$email->body .= "\nYou can now manage access to " . (count($affected_servers) == 1 ? "this server." : "these servers.");
			break;
		case 'Group':
			foreach($entity->list_members() as $member) {
				if(get_class($member) == 'User') {
					$email->add_recipient($member->email, $member->name);
				}
			}
			$email->body = "{$active_user->name} ({$active_user->uid}) has added the {$entity->name} group as server leader for the following $servers_desc:\n";
			foreach ($affected_servers as $server) {
				$email->body .= "- {$server->hostname}\n";
			}
			$email->body .= "\nYou are a member of the {$entity->name} group, so you can now manage access to " . (count($affected_servers) == 1 ? "this server." : "these servers.");
			break;
		default:
			throw new InvalidArgumentException('Entities of type '.get_class($entity).' cannot be added as server leaders');
	}
	$email->send();
}

/**
 * How a user, group or server account is named in a sentence
 */
function bulk_entity_label(Entity $entity): string {
	switch(get_class($entity)) {
		case 'User': return "user {$entity->uid}";
		case 'Group': return "group {$entity->name}";
		case 'ServerAccount': return "account {$entity->name}@{$entity->server->hostname}";
	}
	return 'entity';
}

/**
 * Look up what was typed into a "user or group name" field
 *
 * @return Entity|null User or Group, or null if there is neither
 */
function bulk_find_user_or_group(string $name): ?Entity {
	global $user_dir, $group_dir;
	try {
		return $user_dir->get_user_by_uid($name);
	} catch(UserNotFoundException $e) {
		try {
			return $group_dir->get_group_by_name($name);
		} catch(GroupNotFoundException $e) {
			return null;
		}
	}
}

/**
 * The fields of the request as name/value pairs for hidden inputs, so that a confirmation can repeat it
 */
function bulk_flatten_fields(array $fields, string $prefix = ''): array {
	$flat = [];
	foreach ($fields as $name => $value) {
		$full_name = $prefix === '' ? (string)$name : "{$prefix}[{$name}]";
		if (is_array($value)) {
			$flat = array_merge($flat, bulk_flatten_fields($value, $full_name));
		} else {
			$flat[] = [$full_name, (string)$value];
		}
	}
	return $flat;
}

function bulk_error(string $message) {
	global $active_user;
	$alert = new UserAlert;
	$alert->content = $message;
	$alert->class = 'danger';
	$active_user->add_alert($alert);
}

if (!$active_user->admin) {
	require('views/error403.php');
	die;
}

$selected_servers = [];
foreach ((array)($_POST['selected_servers'] ?? []) as $name) {
	try {
		$server = $server_dir->get_server_by_name((string)$name);
	} catch(ServerNotFoundException $e) {
		// Renamed or merged into another entry since the list was shown
		continue;
	}
	$selected_servers[$server->id] = $server;
}
$selected_servers = array_values($selected_servers);
$server_names = array_map(function($server) { return $server->hostname; }, $selected_servers);

$content = null;
// What the action did, per server, and in one sentence what the action was
$results = null;
$result_title = null;
// Set instead of $results when the action has to be confirmed first: what would happen, per server
$confirm = null;
$confirmed = isset($_POST['confirmed']);

if (empty($selected_servers)) {
	// Nothing to act on; the page says so
} else if (isset($_POST['sync'])) {
	$results = ServerBulkAction::sync($selected_servers);
	$result_title = 'Sync now';
} else if (isset($_POST['add_admin'])) {
	$entity = bulk_find_user_or_group(trim($_POST['user_name'] ?? ''));
	if ($entity === null) {
		$content = new PageSection('user_not_found');
	} else {
		$results = ServerBulkAction::add_leader($selected_servers, $entity);
		$affected_servers = [];
		foreach ($results as $result) {
			if ($result['outcome'] == ServerBulkAction::CHANGED) {
				$affected_servers[] = $result['server'];
			}
		}
		if (!empty($affected_servers)) {
			send_bulk_add_mail($entity, $affected_servers);
		}
		$result_title = 'Add ' . bulk_entity_label($entity) . ' as leader';
	}
} else if (isset($_POST['delete_admin'])) {
	$entity = Entity::load(intval($_POST['delete_admin']));
	if ($entity === null) {
		$content = new PageSection('user_not_found');
	} else {
		$results = ServerBulkAction::delete_leader($selected_servers, $entity);
		$result_title = 'Remove ' . bulk_entity_label($entity) . ' as leader';
	}
} else if (isset($_POST['edit_settings'])) {
	$settings = [];
	$valid = true;
	$key_management = $_POST['key_management'] ?? '';
	if ($key_management !== '') {
		if (isset(ServerBulkAction::KEY_MANAGEMENT_MODES[$key_management])) {
			$settings['key_management'] = $key_management;
		} else {
			bulk_error('Unknown key management mode. Nothing was changed.');
			$valid = false;
		}
	}
	$port = trim($_POST['port'] ?? '');
	if ($port !== '') {
		if (ctype_digit($port) && intval($port) >= 1 && intval($port) <= 65535) {
			$settings['port'] = intval($port);
		} else {
			bulk_error('The port must be a number from 1 to 65535. Nothing was changed.');
			$valid = false;
		}
	}
	if (isset($_POST['set_jumphosts'])) {
		$jumphosts = trim($_POST['jumphosts'] ?? '');
		if (Server::jumphosts_valid($jumphosts)) {
			$settings['jumphosts'] = $jumphosts;
		} else {
			$content = new PageSection('invalid_jumphosts');
			$content->set('jumphosts', $jumphosts);
			$valid = false;
		}
	}
	if ($valid && empty($settings)) {
		bulk_error('No setting was chosen to change.');
	} else if ($valid) {
		$decommission = ($settings['key_management'] ?? '') == 'decommissioned';
		$result_title = 'Change settings';
		if ($decommission && !$confirmed) {
			$confirm = [
				'results' => ServerBulkAction::change_settings($selected_servers, $settings, true),
				'warning' => 'Decommissioning removes all user access keys from these servers with the next sync, and SSH Key Authority stops managing them.',
				'button' => 'Decommission',
				'tab' => 'settings',
				'danger' => true,
			];
		} else {
			$results = ServerBulkAction::change_settings($selected_servers, $settings);
		}
	}
} else if (isset($_POST['add_account'])) {
	$account_name = trim($_POST['account_name'] ?? '');
	if ($account_name === '' || substr($account_name, 0, 1) === '.') {
		bulk_error('The account name cannot be empty or begin with a dot. Nothing was changed.');
	} else {
		$results = ServerBulkAction::add_account($selected_servers, $account_name);
		$result_title = "Add account {$account_name}";
	}
} else if (isset($_POST['grant_access'])) {
	$account_name = trim($_POST['account_name'] ?? '');
	$entity = bulk_find_user_or_group(trim($_POST['user_name'] ?? ''));
	if ($entity === null) {
		$content = new PageSection('user_not_found');
	} else if ($account_name === '' || substr($account_name, 0, 1) === '.') {
		bulk_error('The account name cannot be empty or begin with a dot. Nothing was changed.');
	} else {
		$options = [];
		foreach ((array)($_POST['access_option'] ?? []) as $k => $v) {
			if (isset($v['enabled'])) {
				$option = new AccessOption();
				$option->option = $k;
				$option->value = isset($v['value']) ? $v['value'] : null;
				$options[] = $option;
			}
		}
		$create_account = isset($_POST['create_account']);
		$result_title = 'Grant ' . bulk_entity_label($entity) . " access to {$account_name}";
		if (!$confirmed) {
			$option_texts = array_map(function($option) {
				return $option->option . (is_null($option->value) ? '' : '="' . $option->value . '"');
			}, $options);
			$confirm = [
				'results' => ServerBulkAction::grant_access($selected_servers, $account_name, $entity, $options, $create_account, true),
				'warning' => 'Access is granted ' . (empty($option_texts) ? 'without restrictions' : 'with the options ' . implode(', ', $option_texts)) . '. The leaders of each server are informed by mail, one mail per server.',
				'button' => 'Grant access',
				'tab' => 'access',
				'danger' => false,
			];
		} else {
			$results = ServerBulkAction::grant_access($selected_servers, $account_name, $entity, $options, $create_account);
		}
	}
} else if (isset($_POST['revoke_access'])) {
	$parts = explode('/', $_POST['revoke_access'], 2);
	$entity = count($parts) == 2 ? Entity::load(intval($parts[0])) : null;
	if ($entity === null) {
		$content = new PageSection('user_not_found');
	} else {
		$account_name = $parts[1];
		$result_title = 'Revoke access of ' . bulk_entity_label($entity) . " to {$account_name}";
		if (!$confirmed) {
			$confirm = [
				'results' => ServerBulkAction::revoke_access($selected_servers, $account_name, $entity, true),
				'warning' => 'Only this direct access rule is removed. Access that comes from a group membership or another rule stays.',
				'button' => 'Revoke access',
				'tab' => 'access',
				'danger' => true,
			];
		} else {
			$results = ServerBulkAction::revoke_access($selected_servers, $account_name, $entity);
		}
	}
}

if ($content === null && $confirm !== null) {
	$fields = $_POST;
	unset($fields['csrf_token'], $fields['selected_servers'], $fields['confirmed']);
	$content = new PageSection('servers_bulk_confirm');
	$content->set('server_names', $server_names);
	$content->set('title', $result_title);
	$content->set('results', $confirm['results']);
	$content->set('warning', $confirm['warning']);
	$content->set('button', $confirm['button']);
	$content->set('tab', $confirm['tab']);
	$content->set('danger', $confirm['danger']);
	$content->set('fields', bulk_flatten_fields($fields));
} else if ($content === null) {
	$content = new PageSection('servers_bulk_action');
	$content->set('server_names', $server_names);
	$content->set('plural', count($server_names) != 1);
	$content->set('results', $results);
	$content->set('result_title', $result_title);
	$content->set('all_users', $user_dir->list_users());
	$content->set('all_groups', $group_dir->list_groups());
	$content->set('key_management_modes', ServerBulkAction::KEY_MANAGEMENT_MODES);
	$server_admins = [];
	foreach ($selected_servers as $server) {
		$admins = $server->list_admins();
		foreach ($admins as $admin) {
			if (isset($server_admins[$admin->id])) {
				$server_admins[$admin->id][1]++;
			} else {
				$server_admins[$admin->id] = [$admin, 1];
			}
		}
	}
	$content->set('server_admins', array_values($server_admins));
	$content->set('access_rules', ServerBulkAction::list_access_rules($selected_servers));
}

$page = new PageSection('base');
$page->set('title', 'Bulk action for servers');
$page->set('content', $content);
$page->set('alerts', $active_user->pop_alerts());
echo $page->generate();
