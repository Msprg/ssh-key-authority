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

try {
	$server = $server_dir->get_server_by_hostname($router->vars['hostname']);
} catch(ServerNotFoundException $e) {
	try {
		// Another name of a server leads to the page of that server
		$server = $server_dir->get_server_by_alias($router->vars['hostname']);
		redirect('/servers/'.urlencode($server->hostname).(isset($router->vars['format']) ? '/status.'.urlencode($router->vars['format']) : ''));
	} catch(ServerNotFoundException $e) {
	}
	try {
		$server = $server_dir->get_server_by_uuid($router->vars['hostname']);
		redirect('/servers/'.urlencode($server->hostname));
	} catch(ServerNotFoundException $e) {
		require('views/error404.php');
		die;
	}
}
$all_users = $user_dir->list_users();
$server_admins = $server->list_admins();
$server_accounts = $server->list_accounts();
$admined_accounts = $server->list_accounts(array(), array('admin' => $active_user->entity_id));
$server_admin = $active_user->admin_of($server);
$all_groups = $group_dir->list_groups();
$all_servers = $active_user->list_admined_servers();
$all_accounts = $server->list_accounts();
$ldap_access_options = $server->list_ldap_access_options();
$server_admin_can_reset_host_key = (isset($config['security']) && isset($config['security']['host_key_reset_restriction']) && $config['security']['host_key_reset_restriction'] == 0);
require_once('history_username_env_common.php');

if(isset($_POST['sync'])) {
	$server->sync_access();
	redirect();
} elseif(isset($_POST['add_admin']) && ($active_user->admin)) {
	try {
		$entity = $user_dir->get_user_by_uid($_POST['user_name']);
	} catch(UserNotFoundException $e) {
		try {
			$entity = $group_dir->get_group_by_name($_POST['user_name']);
		} catch(GroupNotFoundException $e) {
			$content = new PageSection('user_not_found');
		}
	}
	if(isset($entity)) {
		$server->add_admin($entity);
		redirect('#admins');
	}
} elseif(isset($_POST['delete_admin']) && ($active_user->admin)) {
	foreach($server_admins as $admin) {
		if($admin->id == $_POST['delete_admin']) {
			$admin_to_delete = $admin;
		}
	}
	if(isset($admin_to_delete)) {
		$server->delete_admin($admin_to_delete);
	}
	redirect('#admins');
} elseif(isset($_POST['add_account']) && ($server_admin || $active_user->admin)) {
	$account = new ServerAccount();
	$account->name = trim($_POST['account_name']);
	try {
		$server->add_account($account);
	} catch(AccountNameInvalid $e) {
		$alert = new UserAlert;
		$alert->content = $e->getMessage();
		$alert->class = 'danger';
		$active_user->add_alert($alert);
	}
	redirect('#accounts');
} elseif(isset($_POST['delete_account']) && ($server_admin || $active_user->admin)) {
	foreach($server_accounts as $account) {
		if($account->id == $_POST['delete_account']) {
			$account_to_delete = $account;
		}
	}
	if(isset($account_to_delete)) {
		$account_to_delete->active = 0;
		$account_to_delete->update();
	}
	redirect('#accounts');
} elseif(isset($_POST['add_alias']) && $active_user->admin) {
	$alias = trim($_POST['alias']);
	$alert = new UserAlert;
	try {
		$server->add_alias($alias);
		$alert->content = "Alias added: ".$alias;
	} catch(InvalidArgumentException $e) {
		$alert->content = "\"".$alias."\" doesn't look like a valid hostname.";
		$alert->class = 'danger';
	} catch(ServerNameTakenException $e) {
		$owner = $e->getMessage();
		if($owner == $server->hostname) {
			$alert->content = hesc($alias).' is a name of this server already.';
		} else {
			// The other entry cannot simply lose its name: what it holds has to go somewhere
			$alert->content = 'There is a server under the name '.hesc($alias).' already: <a href="'.rrurl('/servers/'.urlencode($owner)).'" class="alert-link">'.hesc($owner).'</a>. If it is the same machine, open it and use "Add as alias of '.hesc($server->hostname).'" in its settings; its accounts and access rules are then moved here.';
		}
		$alert->escaping = ESC_NONE;
		$alert->class = 'danger';
	}
	$active_user->add_alert($alert);
	redirect('#settings');
} elseif(isset($_POST['delete_alias']) && $active_user->admin) {
	if($server->delete_alias($_POST['delete_alias'])) {
		$alert = new UserAlert;
		$alert->content = "Alias removed: ".$_POST['delete_alias'];
		$active_user->add_alert($alert);
	}
	redirect('#settings');
} elseif((isset($_POST['alias_of']) || isset($_POST['alias_of_confirm'])) && $active_user->admin) {
	// "Add as alias of ...": this entry becomes another name of the entry that is named, which takes over
	// what this one holds. The first request shows what would happen, the second one does it.
	$keeper_name = trim(isset($_POST['alias_of_confirm']) ? $_POST['alias_of_confirm'] : $_POST['alias_of']);
	try {
		$keeper = $server_dir->get_server_by_name($keeper_name);
	} catch(ServerNotFoundException $e) {
		$keeper = null;
	}
	if(is_null($keeper) || $keeper->deleted || $keeper->id == $server->id) {
		$alert = new UserAlert;
		$alert->content = is_null($keeper) || $keeper->deleted ? "There is no server named \"".$keeper_name."\"." : "A server cannot be an alias of itself.";
		$alert->class = 'danger';
		$active_user->add_alert($alert);
		redirect('#settings');
	}
	if($keeper->key_management == 'decommissioned' || $server->key_management == 'decommissioned') {
		// A decommissioned entry stands for "remove all keys from this machine". Combined with an entry
		// that is in use, either the keys of the machine would be removed or access that was switched
		// off would come back, so somebody has to say first what the entry is now.
		$decommissioned = $keeper->key_management == 'decommissioned' ? $keeper : $server;
		$alert = new UserAlert;
		$alert->content = hesc($decommissioned->hostname).' is decommissioned, so it cannot be combined with another server as it is. Change its key management in <a href="'.rrurl('/servers/'.urlencode($decommissioned->hostname)).'#settings" class="alert-link">its settings</a> first (to "Disabled" if it should just stop being a separate entry), then try again.';
		$alert->escaping = ESC_NONE;
		$alert->class = 'danger';
		$active_user->add_alert($alert);
		redirect('#settings');
	}
	$merge = new ServerAliasMerge($server, $keeper);
	if(isset($_POST['alias_of_confirm'])) {
		$former_name = $server->hostname;
		try {
			$merge->execute();
		} catch(Throwable $e) {
			error_log("Making {$former_name} an alias of {$keeper->hostname} failed: ".get_class($e).": ".$e->getMessage());
			$alert = new UserAlert;
			$alert->content = "Could not make this server an alias of ".$keeper->hostname.". Nothing was changed; the reason is in the error log.";
			$alert->class = 'danger';
			$active_user->add_alert($alert);
			redirect();
		}
		$alert = new UserAlert;
		$alert->content = hesc($former_name).' is now an alias of this server. Its accounts, access rules and leaders were moved here, and a sync has been requested.';
		$alert->escaping = ESC_NONE;
		$active_user->add_alert($alert);
		redirect('/servers/'.urlencode($keeper->hostname));
	}
	$content = new PageSection('server_alias_confirm');
	$content->set('server', $server);
	$content->set('keeper', $keeper);
	$content->set('plan', $merge->plan());
} elseif(isset($_POST['edit_server']) && $active_user->admin) {
	$hostname = trim($_POST['hostname']);
	$jumphosts = trim($_POST['jumphosts']);
	// A name that is an alias: of this server, then the two names change places; of another one, then it
	// cannot be the hostname of this one
	$alias_owner = null;
	if($hostname != $server->hostname) {
		try {
			$alias_owner = $server_dir->get_server_by_alias($hostname);
		} catch(ServerNotFoundException $e) {
		}
	}
	if(!Server::hostname_valid($hostname)) {
		$content = new PageSection('invalid_hostname');
		$content->set('hostname', $hostname);
	} else if(!is_null($alias_owner) && $alias_owner->id != $server->id) {
		$alert = new UserAlert;
		$alert->content = hesc($hostname).' is an alias of <a href="'.rrurl('/servers/'.urlencode($alias_owner->hostname)).'" class="alert-link">'.hesc($alias_owner->hostname).'</a> and cannot be the hostname of this server. Nothing was saved.';
		$alert->escaping = ESC_NONE;
		$alert->class = 'danger';
		$active_user->add_alert($alert);
		redirect('#settings');
	} else if (!Server::jumphosts_valid($jumphosts)) {
		$content = new PageSection('invalid_jumphosts');
		$content->set('jumphosts', $jumphosts);
	} else {
		$options = array();
		if(isset($_POST['access_option'])) {
			foreach($_POST['access_option'] as $k => $v) {
				if($v['enabled']) {
					$option = new ServerLDAPAccessOption();
					$option->option = $k;
					if(isset($v['value'])) {
						$option->value = $v['value'];
					} else {
						$option->value = null;
					}
					$options[] = $option;
				}
			}
		}
		$server->update_ldap_access_options($options);
		$former_hostname = $server->hostname;
		$server->hostname = $hostname;
		$server->port = $_POST['port'];
		if($_POST['host_key'] == '') $server->host_key = null;
		$server->jumphosts = $jumphosts;
		$server->key_management = $_POST['key_management'];
		$server->authorization = $_POST['authorization'];
		$server->key_scan = $_POST['key_scan'];
		$history_username_env_mode = isset($_POST['history_username_env_mode']) ? $_POST['history_username_env_mode'] : 'inherit';
		if($history_username_env_mode !== 'inherit' && $history_username_env_mode !== 'enabled' && $history_username_env_mode !== 'disabled') {
			$history_username_env_mode = 'inherit';
		}
		$history_username_env_format = null;
		if(isset($_POST['history_username_env_format'])) {
			$history_username_env_format = trim($_POST['history_username_env_format']);
			if($history_username_env_format === '') {
				$history_username_env_format = null;
			} elseif(!history_username_env_format_is_valid($history_username_env_format)) {
				$alert = new UserAlert;
				$alert->content = "Invalid history username env format. Allowed characters: letters, digits, spaces, dot (.), underscore (_), hyphen (-), at sign (@), colon (:), plus (+), equals (=), and braces for {uid}. The format must include both '=' and {uid}.";
				$alert->class = 'danger';
				$active_user->add_alert($alert);
				$history_username_env_format = null;
			}
		}
		$server->history_username_env_mode = $history_username_env_mode;
		$server->history_username_env_format = $history_username_env_format;
		try {
			// If the new hostname was an alias of this server, the former hostname takes its place
			$server->update_with_names($former_hostname);
			$alert = new UserAlert;
			$alert->content = "Settings saved.";
			$active_user->add_alert($alert);
			redirect('/servers/'.urlencode($hostname).'#settings'); // Must specify, since the hostname may have changed
		} catch(UniqueKeyViolationException $e) {
			$content = new PageSection('unique_key_violation');
			$content->set('exception', $e);
		} catch(ServerNameTakenException $e) {
			$alert = new UserAlert;
			$alert->content = hesc($hostname).' is a name of <a href="'.rrurl('/servers/'.urlencode($e->getMessage())).'" class="alert-link">'.hesc($e->getMessage()).'</a> already. Nothing was saved.';
			$alert->escaping = ESC_NONE;
			$alert->class = 'danger';
			$active_user->add_alert($alert);
			redirect('/servers/'.urlencode($former_hostname).'#settings');
		}
	}
} elseif(isset($_POST['edit_server']) && $server_admin && $server_admin_can_reset_host_key) {
	if($_POST['host_key'] == '') $server->host_key = null;
	$server->update();
	redirect('#settings');
} elseif(isset($_POST['request_access'])) {
	// Where we are requesting access FROM
	switch($_POST['request_access']) {
	case 'user':
		$from = $active_user;
		$from_description = '';
		break;
	case 'server_account':
		try {
			$server_remote = $server_dir->get_server_by_name($_POST['hostname_remote']);
			$from = $server_remote->get_account_by_name($_POST['account_remote']);
			$from_description = " from {$from->name}@{$server_remote->hostname}";
		} catch(ServerNotFoundException $e) {
			$content = new PageSection('server_not_found');
		} catch(ServerAccountNotFoundException $e) {
			$content = new PageSection('server_account_not_found');
		}
		break;
	case 'group':
		try {
			$from = $group_dir->get_group_by_name($_POST['group_account']);
			$from_description = " from group: {$from->name}";
		} catch(GroupNotFoundException $e) {
			$content = new PageSection('group_not_found');
		}
		break;
	default:
		throw new Exception("Unrecognized access request type: {$_POST['request_access']}");
	}
	// Where we are requesting access TO
	$account_name = trim($_POST['account_name']);
	try {
		$account = $server->get_account_by_name($account_name);
	} catch(ServerAccountNotFoundException $e) {
		$account = new ServerAccount;
		$account->name = trim($account_name);
		$account->sync_status = 'proposed';
		try {
			$server->add_account($account);
		} catch(AccountNameInvalid $e) {
			$alert = new UserAlert;
			$alert->content = $e->getMessage();
			$alert->class = 'danger';
			$active_user->add_alert($alert);
			redirect();
		}
	}
	// Add access request if we found everything
	if(isset($from) && isset($account)) {
		$account->add_access_request($from);

		$alert = new UserAlert;
		$alert->content = "Access requested to {$account->name}@{$server->hostname}{$from_description}.";
		$active_user->add_alert($alert);
		redirect();
	}
} elseif(isset($_POST['add_note']) && $active_user->admin) {
	$note = new ServerNote();
	$note->note = $_POST['note'];
	$server->add_note($note);
	redirect('#notes');
} elseif(isset($_POST['delete_note']) && $active_user->admin) {
	$note = $server->get_note_by_id($_POST['delete_note']);
	$server->delete_note($note);
	redirect('#notes');
} elseif(isset($_POST['send_mail']) && !empty($_POST['subject']) && !empty($_POST['body']) && !empty($_POST['recipients'])) {
	$email = new Email;
	$email->subject = $_POST['subject'];
	$email->body = $_POST['body'];
	if($_POST['anonymous']) {
		$email->add_reply_to($config['email']['admin_address'], $config['email']['admin_name']);
	} else {
		$email->set_from($active_user->email, $active_user->name);
	}
	$hide_recipients = isset($_POST['hide_recipients']);
	if($hide_recipients) {
		$email->add_recipient('noreply', 'Undisclosed recipients');
	}
	$effective_server_admins = $server->list_effective_admins();
	switch($_POST['recipients']) {
	case 'admins':
		foreach($effective_server_admins as $user) {
			if($user->active) {
				if($hide_recipients) {
					$email->add_bcc($user->email, $user->name);
				} else {
					$email->add_recipient($user->email, $user->name);
				}
			}
		}
		break;
	case 'root_users':
		try {
			$account = $server->get_account_by_name('root');
		} catch(ServerAccountNotFoundException $e) {
			$alert = new UserAlert;
			$alert->content = "Could not send mail:  root account does not exist on this server.";
			$alert->class = 'danger';
			$active_user->add_alert($alert);
			redirect();
		}
		foreach($account->list_access() as $access) {
			$entity = $access->source_entity;
			if(get_class($entity) == 'User' && $entity->active) {
				if($hide_recipients) {
					$email->add_bcc($entity->email, $entity->name);
				} else {
					$email->add_recipient($entity->email, $entity->name);
				}
			}
		}
		break;
	case 'users':
		$users = array();
		foreach($server_accounts as $account) {
			foreach($account->list_access() as $access) {
				$entity = $access->source_entity;
				if(get_class($entity) == 'User' && $entity->active) {
					$users[$entity->id] = $entity;
				}
			}
		}
		foreach($users as $user) {
			if($hide_recipients) {
				$email->add_bcc($user->email, $user->name);
			} else {
				$email->add_recipient($user->email, $user->name);
			}
		}
		break;
	}
	$email->send();
	$alert = new UserAlert;
	$alert->content = "Mail sent!";
	$active_user->add_alert($alert);
	redirect('#contact');
} else {
	if(isset($router->vars['format']) && $router->vars['format'] == 'json') {
		$page = new PageSection('server_json');
		$page->set('server', $server);
		$page->set('last_sync_event', $server->get_last_sync_event());
		header('Content-type: application/json; charset=utf-8');
		echo $page->generate();
		exit;
	} else {
		$access_accounts = array();
		foreach($server_accounts as $account) {
			if($active_user->has_access($account)) $access_accounts[] = $account->name;
		}
		$content = new PageSection('server');
		$content->set('server', $server);
		$content->set('admin', $active_user->admin);
		$content->set('access_accounts', $access_accounts);
		$content->set('server_admin', $server_admin);
		$content->set('server_admins', $server_admins);
		$content->set('aliases', $server->list_aliases());
		$content->set('server_accounts', $server_accounts);
		$content->set('server_log', $server->get_log_including_accounts());
		$content->set('server_notes', $server->list_notes());
		$content->set('admined_accounts', $admined_accounts);
		$content->set('all_users', $all_users);
		$content->set('last_sync', $server->get_last_sync_event());
		$content->set('sync_requests', $server->list_sync_requests());
		// The collision boxes say what Server::connect_ssh() will find on the next sync, so they follow its
		// rules: the other servers managed with keys count (not this one), a decommissioned server is
		// compared with them as well, and host keys only matter while the protection is switched on.
		// What is compared here is the address stored at the last connection; the sync resolves the name anew.
		$collision_filters = array();
		if($server->key_management == 'keys' || $server->key_management == 'decommissioned') {
			if($server->ip_address != "" && !is_null($server->port) && !is_null($server->jumphosts)) {
				$collision_filters['ip'] = array('ip_address' => $server->ip_address, 'port' => $server->port, 'jumphosts' => $server->jumphosts);
			}
			$host_key_collision_protection = (!isset($config['security']) || !isset($config['security']['host_key_collision_protection']) || $config['security']['host_key_collision_protection'] == 1);
			if($server->host_key != "" && $host_key_collision_protection) {
				$collision_filters['host_key'] = array('host_key' => $server->host_key);
			}
		}
		$colliding_servers = array('ip' => array(), 'host_key' => array());
		foreach($collision_filters as $kind => $collision_filter) {
			$collision_filter['key_management'] = array('keys');
			foreach($server_dir->list_servers(array(), $collision_filter) as $other_server) {
				if($other_server->id != $server->id) $colliding_servers[$kind][] = $other_server;
			}
		}
		$content->set('matching_servers_by_ip', $colliding_servers['ip']);
		$content->set('matching_servers_by_host_key', $colliding_servers['host_key']);
		$content->set('all_groups', $all_groups);
		$content->set('all_servers', $all_servers);
		$content->set('all_accounts', $all_accounts);
		$content->set('ldap_access_options', $ldap_access_options);
		$content->set('output_formatter', $output_formatter);
		$content->set('email_config', $config['email']);
		$content->set('inventory_config', $config['inventory']);
		$content->set('default_accounts', isset($config['defaults']['account_groups']) ? $config['defaults']['account_groups'] : array());
		$content->set('server_admin_can_reset_host_key', $server_admin_can_reset_host_key);
		switch($server->sync_status) {
		case 'sync success': $content->set('sync_class', 'success'); break;
		case 'sync failure': $content->set('sync_class', 'danger'); break;
		case 'sync warning':
		case 'not synced yet':
		// Without a class the page would wait for a sync that nobody requested
		default: $content->set('sync_class', 'warning'); break;
		}
		// The text comes from the last status change in the log, which also tells since when it stands
		$sync_message = ucfirst($server->sync_status);
		$sync_date = null;
		$last_sync = $server->get_last_sync_event();
		if(!is_null($last_sync)) {
			$last_sync_details = json_decode($last_sync->details);
			if(isset($last_sync_details->value)) {
				$sync_message = $last_sync_details->value;
				$sync_date = $last_sync->date;
			}
		}
		$content->set('sync_message', $sync_message);
		$content->set('sync_date', $sync_date);
		$content->set('sync_explanation', SyncStatusExplanation::explain($server, $sync_message, $server->sync_status, $active_user));
	}
}

$page = new PageSection('base');
$page->set('title', $server->hostname);
$page->set('content', $content);
$page->set('alerts', $active_user->pop_alerts());
echo $page->generate();
