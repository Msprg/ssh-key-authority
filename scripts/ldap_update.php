#!/usr/bin/php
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

// This script runs from cron every minute. By default it prints one summary line per run, plus one line
// for every change it makes and every problem it finds, so that the log stays readable and small.
// --verbose restores the detailed block per user and per group, for looking into a single run by hand.
$verbose = false;
foreach(array_slice($argv ?? array(), 1) as $arg) {
	if($arg === '--verbose' || $arg === '-v') {
		$verbose = true;
	} elseif($arg === '--help' || $arg === '-h') {
		echo "Usage: ldap_update.php [--verbose]\n";
		echo "  --verbose, -v   print what is done for every user and group, not only changes and errors\n";
		exit(0);
	} else {
		fwrite(STDERR, "ldap_update.php: unknown option '$arg' (try --help)\n");
		exit(2);
	}
}

/**
* Detailed progress output, only shown with --verbose.
*/
function detail(string $text) {
	global $verbose;
	if($verbose) echo $text;
}

/**
* A change that was made or a problem that was found: always shown, one line, with a timestamp because
* the lines of many runs end up in the same log file.
*/
function report(string $text) {
	echo date('c').' '.$text."\n";
}

chdir(__DIR__);
require('../core.php');

// Fetch users from local database
$users = $user_dir->list_users();

// DEBUG: Show the initial list of users from the database
detail("===========================================\n");
detail("=== Initial Users from Database ==========\n");
detail("===========================================\n");
if (empty($users)) {
    detail("No users found in the database.\n");
} else {
    detail("Found " . count($users) . " users in the database.\n");
    // Optionally print more details, can be very verbose:
//     print_r($users);
}
detail("===========================================\n\n");

// Use 'keys-sync' user as the active user
$active_user = User::get_keys_sync_user();

try {
        $sysgrp = $group_dir->get_group_by_name($config['ldap']['admin_group_cn']);
} catch(GroupNotFoundException $e) {
        $sysgrp = new Group;
        $sysgrp->name = $config['ldap']['admin_group_cn'];
        $sysgrp->system = 1;
        $group_dir->add_group($sysgrp);
}
// Add guid of main admin group, if not already stored
if ($sysgrp->ldap_guid === null) {
        $sysgrp_ldap = $ldap->search($config['ldap']['dn_group'],
                        LDAP::escape($config['ldap']['group_id']).'='.LDAP::escape($sysgrp->name),
                        [strtolower($config['ldap']['group_num'])]);
        if (!empty($sysgrp_ldap)) {
                $sysgrp->ldap_guid = $sysgrp_ldap[0][strtolower($config['ldap']['group_num'])];
                $sysgrp->update();
        }
}

// Process each user
detail("===========================================\n");
detail("=== Processing Individual Users ==========\n");
detail("===========================================\n");
$user_counter = 0;
$unsynced_users = array();
// Counters for the summary line
$ldap_user_count = 0;
$changed_user_count = 0;
$deactivated_user_count = 0;
$not_found_user_count = 0;
$renamed_group_count = 0;
$group_error_count = 0;
foreach($users as $user) {
        $user_counter++;
        // DEBUG: Show details of the user being processed in this iteration
        detail("\n--- Processing User #{$user_counter}: {$user->uid} ({$user->name}) ---\n");
        detail("  Local DB ID: " . (isset($user->id) ? $user->id : 'N/A') . "\n");
        detail("  Auth Realm: " . ($user->auth_realm) . "\n");
        detail("  Is user account enabled? (Before Sync): " . ($user->active) . "\n");
        // You could print the whole object, but it might be large:
        // echo "  User Object (Before Sync): "; print_r($user); echo "\n";

        if($user->auth_realm == 'LDAP') {
                detail("  User Realm is LDAP. Attempting sync...\n");
                $ldap_user_count++;
                $active = $user->active;
                // Remember what is shown about a user, to be able to say what this run changed
                $before = array('name' => $user->name, 'email' => $user->email, 'active' => $user->active, 'admin' => $user->admin);
                $user_changes = array();
                try {
                        // A name/email that has been removed from the directory must not stop the sync:
                        // keep the stored value and still apply status and group changes.
                        $missing_attributes = $user->get_details_from_ldap(true);
                        foreach($missing_attributes as $attribute) {
                                detail("  WARNING: LDAP entry has no '$attribute' attribute. Keeping the stored value. The user cannot log in until it is set in the directory.\n");
                                report("WARNING: user {$user->uid}: LDAP entry has no '$attribute' attribute. Keeping the stored value. The user cannot log in until it is set in the directory.");
                        }
                        $user->update();
                        detail("  LDAP details retrieved and user updated locally.\n");
                        if(isset($config['ldap']['user_superior'])) {
                                $user->get_superior_from_ldap();
                                detail("  LDAP superior retrieved.\n");
                        }
                        // DEBUG: Show active status after sync
                        detail("  Is user account enabled? (After Sync): " . ($user->active) . "\n");

                } catch(UserLDAPAttributeMissingException $e) {
                        // An attribute we cannot work without (or have no stored value for) is missing.
                        // Leave this user as it is and carry on with the others.
                        // (Must come before UserNotFoundException, which it extends.)
                        detail("  ERROR: " . $e->getMessage() . " Cannot sync this user, leaving it unchanged.\n");
                        report("ERROR: user {$user->uid}: " . $e->getMessage() . " Cannot sync this user, leaving it unchanged.");
                        $unsynced_users[] = $user->uid;
                        continue;
                } catch(UserNotFoundException $e) {
                        detail("  User NOT found in LDAP. Setting inactive.\n");
                        $user->active = 0;
                        $not_found_user_count++;
                        // Said only when it changes something: a user that left the directory stays in
                        // SKA as inactive and would otherwise be listed on every run.
                        if($active) $user_changes[] = "not found in LDAP";
                }
                // update_group_memberships() prints a line for every membership it adds or removes.
                // Collect them, so that they can be reported together with the name of the user.
                ob_start();
                try {
                        $user->update_group_memberships();
                } catch(Throwable $e) {
                        // What was changed before it failed still belongs in the log
                        echo ob_get_clean();
                        throw $e;
                }
                $membership_output = ob_get_clean();
                detail($membership_output);
                foreach(explode("\n", $membership_output) as $line) {
                        if(trim($line) !== '') $user_changes[] = lcfirst(preg_replace('/^User /', '', trim($line)));
                }
                detail("  Group memberships updated.\n");
                $user->update();
                foreach($before as $field => $old_value) {
                        if((string)$user->$field === (string)$old_value) continue;
                        if($field == 'active' || $field == 'admin') {
                                $user_changes[] = ($user->$field ? "now" : "no longer")." $field";
                        } else {
                                $user_changes[] = "$field changed from '$old_value' to '{$user->$field}'";
                        }
                }
                if(!empty($user_changes)) {
                        $changed_user_count++;
                        report("user {$user->uid}: ".implode('; ', $user_changes));
                }
                if($active && !$user->active) {
                        $deactivated_user_count++;
                        detail("  User deactivated during sync. Checking for orphaned servers...\n");
                        // Check for servers that will now be leader-less
                        $servers = $user->list_admined_servers();
                        foreach($servers as $server) {
                                $server_admins = $server->list_effective_admins();
                                $total_server_admins = 0;
                                foreach($server_admins as $server_admin) {
                                        if($server_admin->active) $total_server_admins++;
                                }
                                if($total_server_admins == 0) {
                                        if(isset($config['ldap']['user_superior'])) {
                                                $rcpt = $user->superior;
                                                while(!is_null($rcpt) && !$rcpt->active) {
                                                        $rcpt = $rcpt->superior;
                                                }
                                        }
                                        $email = new Email;
                                        $email->subject = "Server {$server->hostname} has been orphaned";
                                        $email->body = "{$user->name} ({$user->uid}) was a leader for {$server->hostname}, but they have now been marked as a former employee and there are no active leaders remaining for this server.\n\n";
                                        $email->body .= "Please find a replacement owner for this server and inform {$config['email']['admin_address']} ASAP, otherwise the server will be registered for decommissioning.";
                                        $email->add_reply_to($config['email']['admin_address'], $config['email']['admin_name']);
                                        if(!isset($rcpt)) {
                                                $email->subject .= " - NO SUPERIOR EMPLOYEE FOUND";
                                                $email->body .= "\n\nWARNING: No suitable superior employee could be found!";
                                                $email->add_recipient($config['email']['report_address'], $config['email']['report_name']);
                                        } else {
                                                $email->add_recipient($rcpt->email, $rcpt->name);
                                                $email->add_cc($config['email']['report_address'], $config['email']['report_name']);
                                        }
                                        $email->send();
                                        report("user {$user->uid}: server {$server->hostname} has no active leader left, notification sent");
                                }
                        }
                        detail("  Orphan check complete.\n");
                }
        } else {
             detail("  User Realm is not LDAP. Skipping LDAP sync.\n");
        }
}
detail("===========================================\n\n");


// Update group names
detail("===========================================\n");
detail("=== Initial Groups from Database =========\n");
detail("===========================================\n");
$groups = $group_dir->list_groups();
// DEBUG: Show the initial list of groups from the database
if (empty($groups)) {
    detail("No groups found in the database.\n");
} else {
    detail("Found " . count($groups) . " groups in the database.\n");
    // Optionally print more details, can be very verbose:
//     print_r($groups);
}
detail("===========================================\n\n");


detail("===========================================\n");
detail("=== Processing Individual Groups ==========\n");
detail("===========================================\n");
$group_counter = 0;
foreach ($groups as $group) {
        $group_counter++;
        // DEBUG: Show details of the group being processed
        detail("\n--- Processing Group #{$group_counter}: {$group->name} ---\n");
        detail("  Local DB ID: " . (isset($group->id) ? $group->id : 'N/A') . "\n");
        detail("  LDAP GUID: " . ($group->ldap_guid !== null ? $group->ldap_guid : 'None') . "\n");
        detail("  System Group: " . (isset($group->system) ? ($group->system ? 'Yes' : 'No') : 'N/A') . "\n");
        // You could print the whole object:
        // echo "  Group Object (Before Sync): "; print_r($group); echo "\n";

        if ($group->ldap_guid !== null) {
                detail("  Group has LDAP GUID. Attempting name sync...\n");
                try {
                    // DEBUG: Show the search parameters for the group name lookup
                    $search_filter = LDAP::escape($config['ldap']['group_num']).'='.LDAP::query_encode_guid($group->ldap_guid);
                    detail("  Searching Base DN: {$config['ldap']['dn_group']}\n");
                    detail("  Searching Filter: {$search_filter}\n");
                    detail("  Requesting Attribute: name\n");

                    $group_ldap = $ldap->search($config['ldap']['dn_group'], $search_filter, ['name']);

                    if (!empty($group_ldap) && isset($group_ldap[0]["name"])) {
                            $original_name = $group->name;
                            $ldap_name = $group_ldap[0]["name"];
                            if ($original_name !== $ldap_name) {
                                detail("  Found name in LDAP: '{$ldap_name}'. Updating from '{$original_name}'.\n");
                                $group->name = $ldap_name;
                                $group->update();
                                $renamed_group_count++;
                                report("group '{$original_name}' renamed to '{$ldap_name}' as in LDAP");
                            } else {
                                detail("  Name in LDAP ('{$ldap_name}') matches local name. No update needed.\n");
                            }
                    } else {
                        detail("  Group with GUID {$group->ldap_guid} not found in LDAP or 'name' attribute missing.\n");
                    }
                } catch (Exception $e) {
                    // Catch potential exceptions during LDAP search for groups
                    detail("  ERROR searching for group '{$group->name}' (GUID: {$group->ldap_guid}) in LDAP: " . $e->getMessage() . "\n");
                    $group_error_count++;
                    report("ERROR: group '{$group->name}' (GUID: {$group->ldap_guid}): LDAP search failed: " . $e->getMessage());
                }
        } else {
            detail("  Group does not have an LDAP GUID. Skipping name sync.\n");
        }
}
detail("===========================================\n");
detail("=== LDAP Update Script Finished ==========\n");
detail("===========================================\n");

// One line per run, also when nothing changed: it shows that the job is alive and, when it is missing
// after other lines of a run, that the run did not get to its end.
report("ldap_update: finished: " . count($users) . " users ($ldap_user_count from LDAP, $changed_user_count changed, $deactivated_user_count deactivated, $not_found_user_count not in LDAP, " . count($unsynced_users) . " not synced), "
        . count($groups) . " groups ($renamed_group_count renamed, $group_error_count with errors)");

// A user that could not be synced keeps whatever status and access it had. That must not pass as a
// successful run: report it on stderr and through the exit code so cron / monitoring notices.
if (!empty($unsynced_users)) {
        $summary = count($unsynced_users) . " user(s) could NOT be synced and were left unchanged (see ERROR lines above): " . implode(', ', $unsynced_users);
        detail($summary . "\n");
        fwrite(STDERR, "ldap_update.php: $summary\n");
        exit(1);
}

?>
