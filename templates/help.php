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
$admin_mail = $this->get('admin_mail');
$baseurl = $this->get('baseurl');
$security_config = $this->get('security_config');
?>
<div class="panel-group" id="help">
	<h1>Help</h1>
	<div class="panel panel-default">
		<div class="panel-heading">
			<h2 class="panel-title">
				<a class="w-full" data-toggle="collapse" data-parent="#help" href="#getting_started">
					Getting started (Generating an SSH keypair)
				</a>
			</h2>
		</div>
		<div id="getting_started" class="panel-collapse collapse">
			<div class="panel-body">
				<h3>Generating an SSH keypair</h3>
				<?php keygen_help(null) ?>
				<h3>Uploading a public key</h3>
				<p>You can upload a new public key to your account from the <a href="<?php outurl('/')?>">home</a> page.</p>
			</div>
		</div>
	</div>
	<div class="panel panel-default">
		<div class="panel-heading">
			<h2 class="panel-title">
				<a class="w-full" data-toggle="collapse" data-parent="#help" href="#concepts">
					Concepts
				</a>
			</h2>
		</div>
		<div id="concepts" class="panel-collapse collapse">
			<div class="panel-body">
				<h3>Iconography</h3>
				<p>Most objects that are known by SSH Key Authority are represented by icons:</p>
				<h4><span class="glyphicon glyphicon-hdd"></span> Servers</h4>
				<p>Physical or virtual servers.</p>
				<h4><span class="glyphicon glyphicon-log-in"></span> Server accounts</h4>
				<p>Accounts on servers (eg. root@myserver is a server account).</p>
				<h4><span class="glyphicon glyphicon-user"></span> Users</h4>
				<p>Users of SSH Key Authority.</p>
				<h4><span class="glyphicon glyphicon-list-alt"></span> Groups</h4>
				<p>Collections of users or server accounts.</p>
			</div>
		</div>
	</div>
	<div class="panel panel-default">
		<div class="panel-heading">
			<h2 class="panel-title">
				<a class="w-full" data-toggle="collapse" data-parent="#help" href="#getting_access">
					Getting access to a server
				</a>
			</h2>
		</div>
		<div id="getting_access" class="panel-collapse collapse">
			<div class="panel-body">
				<p>Begin by browsing the <a href="<?php outurl('/servers')?>">server list</a>.  Click on the server that you need access to.</p>
				<p>You should see a "request access" form, in which you will need to enter the name of the account on the server that you are requesting access for.  For example, if you need access to the <i>root</i> account, then that is what you should enter in this field.</p>
				<p>Once you have successfully requested access, the designated server leaders will be sent a mail informing them of your request and you will need to wait for one of them to grant your access.</p>
				<p class="alert alert-info">You will need to have a public key uploaded for your access to work.  See the <a data-toggle="collapse" data-parent="#help" href="#getting_started" class="alert-link">getting started guide</a>.</p>
			</div>
		</div>
	</div>
	<div class="panel panel-default">
		<div class="panel-heading">
			<h2 class="panel-title">
				<a class="w-full" data-toggle="collapse" data-parent="#help" href="#add_server">
					Adding a server to SSH Key Authority
				</a>
			</h2>
		</div>
		<div id="add_server" class="panel-collapse collapse">
			<div class="panel-body">
				<p>Contact <a href="mailto:<?php out($admin_mail)?>"><?php out($admin_mail)?></a> to have your server(s) added to SSH Key Authority.</p>
			</div>
		</div>
	</div>
	<div class="panel panel-default">
		<div class="panel-heading">
			<h2 class="panel-title">
				<a class="w-full" data-toggle="collapse" data-parent="#help" href="#jumphost_format">
					Jumphost list format
				</a>
			</h2>
		</div>
		<div id="jumphost_format" class="panel-collapse collapse">
			<div class="panel-body">
				<p>It is possible to connect to target servers via one or more jumphosts. The hosts must be listed as comma-separated chain, in the order from SSH Key Authority to target server.</p>
				<p>Each entry has the format user@hostname:port (but the ":port" part is optional).</p>
				<h3>Example</h3>
				<code>root@host1.example.com,keys-sync@host2.local:2222</code>
				<p>This will do the following:</p>
				<ol>
					<li>Connect from SKA to host1.example.com, authenticating as root</li>
					<li>Tunnel through host1 to connect to host2.local on port 2222, authenticating as keys-sync</li>
					<li>Tunnel through host1 and host2 to connect to the target server</li>
				</ol>
				<h3>Hostname alias</h3>
				<p>Sometimes the target machine is not accessible from the last jumphost using its configured hostname, but using another name. In this case, an alias name can be specified using the following syntax:</p>
				<code>keys-sync@jumphost.example.com -> aliasname.local</code>
				<p>This will do the following:</p>
				<ol>
					<li>Connect from SKA to jumphost.example.com, authenticating as keys-sync</li>
					<li>Tunnel through jumphost to connect to aliasname.local, and expecting to reach the target server there, regardless of its actual hostname</li>
				</ol>
			</div>
		</div>
	</div>
	<h2>Frequently asked questions</h2>
	<div class="panel panel-default">
		<div class="panel-heading">
			<h3 class="panel-title">
				<a class="w-full" data-toggle="collapse" data-parent="#help" href="#sync_error">
					What does this sync error for my server mean?
				</a>
			</h3>
		</div>
		<div id="sync_error" class="panel-collapse collapse">
			<div class="panel-body">
				<p>On the page of a server, the "Explain" button next to the sync status explains the message for that server: what happened and what to check or do.</p>
				<dl class="spaced">
					<dt>SSH connection failed: <em>reason</em></dt>
					<dd>
						SSH key authority was unable to establish an SSH connection to your server. The reason is one of the following:
						<dl class="spaced">
							<dt>connection timed out</dt>
							<dd>Nothing answered on the address and port of the server in time. The server is switched off, or a firewall between SSH Key Authority and the server drops the connection.</dd>
							<dt>host name does not resolve</dt>
							<dd>The host name of the server was not found in DNS. Check the spelling of the name and whether the DNS record still exists.</dd>
							<dt>connection refused</dt>
							<dd>The server is reachable but nothing is listening on the SSH port. The SSH server is not running, or the port number in the settings of the server is wrong.</dd>
							<dt>host unreachable</dt>
							<dd>There is no network route to the address of the server. The server or its network is down, or it can only be reached through a jumphost that is not configured.</dd>
							<dt>no common algorithms</dt>
							<dd>The SSH server answered, but it and SSH Key Authority do not support any key exchange, host key or encryption algorithm in common. This is typical for a very old SSH server or one with a strongly restricted configuration.</dd>
							<dt>no SSH server answered</dt>
							<dd>Something accepted the connection, but it did not answer like an SSH server. The port number may belong to another service.</dd>
						</dl>
						Without a reason, the connection failed in a way that SSH Key Authority could not classify. The details are in the error log of the sync on the SSH Key Authority host.
					</dd>
					<dt>SSH connection timed out</dt>
					<dd>The connection attempt to your server did not finish within 60 seconds and was stopped. This happens with a server that accepts the connection but answers very slowly. It is tried again automatically.</dd>
					<dt>SSH connection failed during login</dt>
					<dd>The connection was established, but it broke off while SSH Key Authority was logging in. Check the log of the SSH server on your server.</dd>
					<dt>Could not read the private sync key</dt>
					<dd>SSH Key Authority could not load its own private key. This is a problem with the installation of SSH Key Authority and not with your server; it affects all servers.</dd>
					<dt>SSH host key verification failed</dt>
					<dd>SSH key authority was able to open an SSH connection to your server, but the host key no longer matches the one that is on record for your server.  If this is expected (eg. your server has been migrated to a new host), you can reset the host key on the "Settings" page of your server. Press the "Clear" button for the host key fingerprint and then "Save changes".</dd>
					<?php if(!isset($security_config['host_key_collision_protection']) || $security_config['host_key_collision_protection'] == 1) { ?>
					<dt>Multiple hosts with same host key: <em>names</em></dt>
					<dd>
						Your server has the same SSH host key as the named servers, so SSH Key Authority cannot tell them apart and refuses to sync to any of them.
						<ul>
							<li>If they are different machines, they were most likely cloned from one another: regenerate the SSH host keys on all but one of them, then clear the host key on the "Settings" page of each changed server. If the machines have to share their host keys, an administrator of SSH Key Authority can switch the protection off (<code>host_key_collision_protection</code>).</li>
							<li>If they are the same machine registered more than once, an administrator opens the entry that should go and uses "Add as alias of &hellip;" on its page: its accounts, access rules and leaders move to the entry that stays, and its name is kept as an alias.</li>
						</ul>
					</dd>
					<?php } ?>
					<dt>Could not receive host key from target server</dt>
					<dd>The TCP connection was successful, but for some unknown reason the target server host keys could not be received.</dd>
					<dt>The tunnel connection via jumphost(s) failed</dt>
					<dd>Somewhere on the tunnel over the configured jumphost(s) there was an error, so SKA was not able to connect to the target server.</dd>
					<dt>SSH authentication failed</dt>
					<dd>Although SSH key authority was able to connect to your server via SSH, it failed to log in.  See the guide for setting up <a data-toggle="collapse" data-parent="#help" href="#sync_setup">full account syncing</a>.</dd>
					<dt><em>x</em> account(s) failed to sync</dt>
					<dt>Failed to clean up <em>x</em> file(s)</dt>
					<dd>
						SSH key authority could not write to at least one of the files in <code>/var/local/keys-sync</code>.  This is typically caused by one of 3 possibilities:
						<ul>
							<li>Issues with file ownership - this directory and all files in it must be owned by the keys-sync user</li>
							<li>Read-only filesystem</li>
							<li>Disk full</li>
						</ul>
					</dd>
					<dt>Multiple hosts with same IP address: <em>names</em></dt>
					<dd>The named servers resolve to the same IP address as your server and are reached on the same port (and through the same jumphosts). SSH Key Authority refuses to sync to any of them until only one entry remains. Usually this is the same machine registered under more than one name: an administrator opens the entry that should go and uses "Add as alias of &hellip;" on its page, which moves its accounts, access rules and leaders to the entry that stays and keeps the name as an alias. A decommissioned server that shares its address with a managed server is not cleaned up either, since that would remove the keys of the managed server.</dd>
					<dt>Failed to connect during decommission: <em>reason</em></dt>
					<dt>SSH connection timed out during decommission</dt>
					<dt>Cannot access key directory during decommission</dt>
					<dt>Failed to remove <em>x</em> key file(s) during decommission</dt>
					<dd>Your server is decommissioned, and SSH Key Authority could not remove its key files from <code>/var/local/keys-sync</code>, so the keys in them keep working. The first two messages mean that no connection to the server was established; the <em>reason</em> is one of the other messages in this list. The last two mean that the directory could not be read or that files in it could not be removed: check that the directory and every file in it belong to the keys-sync user, or remove the key files by hand. The clean-up is tried again automatically.</dd>
					<dt>Internal error during sync</dt>
					<dd>The sync of your server ended without reporting a result, because of an unexpected error or because it was stopped for taking too long. It is tried again automatically. If the message stays, the cause is in the sync log on the SSH Key Authority host.</dd>
					<?php if(isset($security_config['hostname_verification']) && $security_config['hostname_verification'] >= 3) { ?>
					<dt>Could not read /var/local/keys-sync/.hostnames</dt>
					<dd>The <code>/var/local/keys-sync/.hostnames</code> file does not exist on the server or cannot be read. SSH Key Authority uses the contents of this file to verify that it is allowed to sync to your server.</dd>
					<?php } ?>
					<?php if(isset($security_config['hostname_verification']) && $security_config['hostname_verification'] >= 1) { ?>
					<dt>Hostname check failed</dt>
					<dd>
						The server does not agree that it is known by the name that it has in SSH Key Authority, so nothing was synced to it. The message lists the names that the server accepts.
						<?php if($security_config['hostname_verification'] >= 2) { ?>
						They are taken from <code>/var/local/keys-sync/.hostnames</code> on the server<?php if($security_config['hostname_verification'] == 2) { ?>, or from <code>hostname -f</code> if that file does not exist<?php } ?>.
						<?php } else { ?>
						They are taken from <code>hostname -f</code> on the server.
						<?php } ?>
					</dd>
					<?php } ?>
				</dl>
			</div>
		</div>
	</div>
	<div class="panel panel-default">
		<div class="panel-heading">
			<h3 class="panel-title">
				<a class="w-full" data-toggle="collapse" data-parent="#help" href="#sync_setup">
					How do I set up my server to sync access for all accounts?
				</a>
			</h3>
		</div>
		<div id="sync_setup" class="panel-collapse collapse">
			<div class="panel-body">
				<p>Use the following instructions to setup a target server for managing keys via SSH Key Authority:</p>
				<ol>
					<li>Create keys-sync account: <code>adduser --system --disabled-password --home /var/local/keys-sync --shell /bin/sh keys-sync</code>
					<li>Change the permissions of <code>/var/local/keys-sync</code> to 711: <code>chmod 0711 /var/local/keys-sync</code>
					<li>Create <code>/var/local/keys-sync/keys-sync</code> file (owned by keys-sync, permissions 0644) with the following SSH key in it:
						<pre><?php out($this->get('keys-sync-pubkey'))?></pre>
					</li>
					<?php if(isset($security_config['hostname_verification']) && $security_config['hostname_verification'] >= 3) { ?>
					<li>Create <code>/var/local/keys-sync/.hostnames</code> text file (owned by keys-sync, permissions 0644) with the server's hostname in it</li>
					<?php } ?>
					<li>Create an emtpy file <code><?php out($config['monitoring']['status_file_path'] ?? '/var/local/keys-sync.status') ?></code> (owned by keys-sync, permissions 0644)
					<li>
						Reconfigure SSH (<code>/etc/ssh/sshd_config</code>) to use:
						<ul>
							<li>"<code>AuthorizedKeysFile /var/local/keys-sync/%u</code>"<br>
							    This setting stops any .ssh/authorized_keys* files from having any effect and transfers login authentication authority over to the /var/local/keys-sync directory.<br>
							    Alternatively, you can keep the entries for .ssh/authorized_keys* and just add <code>/var/local/keys-sync/%u</code>. In this case, .ssh/authorized_keys* will stay active.
							<li>"<code>StrictModes no</code>"
						</ul>
					<li>Restart SSH server
				</ol>
				<p>After triggering a resync from SSH Key Authority, your server should be listed as "Synced successfully".</p>
			</div>
		</div>
	</div>
	<div class="panel panel-default">
		<div class="panel-heading">
			<h3 class="panel-title">
				<a class="w-full" data-toggle="collapse" data-parent="#help" href="#grant_access">
					How do I grant access to an account on my server?
				</a>
			</h3>
		</div>
		<div id="grant_access" class="panel-collapse collapse">
			<div class="panel-body">
				<p>For access to accounts by employees:</p>
				<ol>
					<li>Go to your server's page (ie. <code><?php out($baseurl)?>/servers/&lt;hostname&gt;</code>).</li>
					<li>If the account is not listed yet, add it with the "Create account" form.</li>
					<li>Click "Manage account" for the relevant account.</li>
					<li>In the "Add user to account" form, enter the user's intranet account name and submit.</li>
				</ol>
				<p>For server-to-server access, assuming that both of the servers involved are managed by SSH Key Authority:</p>
				<p>Example: <code>foo@source.example.com</code> needs SSH access to <code>bar@destination.example.com</code></p>
				<ol>
					<li>Go to the admin page for source.example.com (ie. <code><?php out($baseurl)?>/servers/source.example.com</code>).</li>
					<li>Add the "foo" account to keys ("Manage this account with SSH Key Authority") if it is not already listed.</li>
					<li>Go to the manage account page for "foo".</li>
					<li>On the Public keys tab, add the SSH public key for the foo@source.example.com account.</li>
					<li>Go to the admin page for destination.example.com (ie. <code><?php out($baseurl)?>/servers/destination.example.com</code>).</li>
					<li>Add the "bar" account to keys ("Manage this account with SSH Key Authority") if it is not already listed.</li>
					<li>Go to the manage account page for "bar".</li>
					<li>On the Access tab, add server-to-server access for foo@source.example.com.</li>
				</ol>
				<p>In the above example if source.example.com is not yet known by SSH Key Authority, please contact <a href="mailto:<?php out($admin_mail)?>"><?php out($admin_mail)?></a> to add it to the system.</p>
			</div>
		</div>
	</div>
</div>
