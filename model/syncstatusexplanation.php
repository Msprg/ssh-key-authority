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

/**
* Explains a sync status message of a server in terms of that server: what happened, and what to check or do.
*
* The server page shows the result where the message is ("Explain"), instead of sending the reader to a list
* of all messages on the help page. The texts here are plain text and are escaped by whoever outputs them; the
* message itself can contain text from a target server (host names it accepts, error output).
*
* A message that the sync can report needs an entry here and one on the help page (templates/help.php).
*/
class SyncStatusExplanation {
	/**
	* @param Server $server the server the message belongs to
	* @param string|null $message status message as stored in the last "Sync status change" event
	* @param string $sync_status value of server.sync_status
	* @param User|null $viewer who the explanation is for. The address and the jumphosts of the server are
	*                          only named to administrators and leaders of the server, and only who may clear
	*                          the host key is told to do so.
	* @return array|null array with 'meaning' (string) and 'steps' (array of strings), or null if there is
	*                    nothing to explain (successful sync, no sync yet)
	*/
	public static function explain(Server $server, $message, $sync_status, $viewer = null) {
		global $config;
		$message = trim((string)$message);
		if($sync_status == 'sync success' || $sync_status == 'not synced yet' || $message === '') return null;
		$leader = !is_null($viewer) && $viewer->admin_of($server);
		$privileged = !is_null($viewer) && ($viewer->admin || $leader);
		$may_clear = !is_null($viewer) && ($viewer->admin || ($leader && isset($config['security']['host_key_reset_restriction']) && $config['security']['host_key_reset_restriction'] == 0));

		$host = $server->hostname;
		$port = (int)$server->port;
		$target = $port == 22 ? $host : "{$host} port {$port}";
		$address = $privileged ? $server->ip_address : null;
		$via = $server->jumphosts != '' ? ($privileged ? " through the jumphosts \"{$server->jumphosts}\"" : ' through its jumphosts') : '';
		$clear = $may_clear
			? 'open the "Settings" tab, press "Clear" next to the host key and save the settings'
			: 'ask an administrator of SSH Key Authority to clear the host key on record for this server';
		$retry = 'The sync is tried again automatically every 30 minutes; "Sync now" tries at once.';
		$decommission = false;

		// The clean-up of a decommissioned server reports the same causes with a prefix
		if(preg_match('/^Failed to connect during decommission: (.*)$/s', $message, $matches)) {
			$message = $matches[1];
			$decommission = true;
		} elseif($message == 'SSH connection timed out during decommission') {
			$message = 'SSH connection timed out';
			$decommission = true;
		}

		$result = self::explain_message($server, $message, $target, $address, $via, $retry, $clear);
		if($decommission) {
			$result['meaning'] = "This server is decommissioned, and its key files could not be removed. ".$result['meaning'];
		}
		return $result;
	}

	private static function explain_message(Server $server, $message, $target, $address, $via, $retry, $clear) {
		global $config;
		$host = $server->hostname;
		$port = (int)$server->port;
		$from = 'the SSH Key Authority host';

		if(preg_match('/^SSH connection failed: (.*)$/', $message, $matches)) {
			switch($matches[1]) {
			case 'connection timed out':
				return array(
					'meaning' => "Nothing answered at {$target}".($address ? " ({$address})" : '')."{$via} within 10 seconds.",
					'steps' => array(
						"Check that the server is running.",
						"Check that a firewall between {$from} and the server lets TCP port {$port} through.",
						"Check that {$port} is the port its SSH server listens on (\"Settings\" tab).",
						$retry,
					));
			case 'host name does not resolve':
				return array(
					'meaning' => "The name {$host} was not found in DNS when looked up from {$from}.",
					'steps' => array(
						"Check the spelling of the host name.",
						"Check that the DNS record still exists and that {$from} uses a DNS server that knows it.",
						"If the server no longer exists, set it to decommissioned or remove it (\"Settings\" tab).",
					));
			case 'connection refused':
				return array(
					'meaning' => "The machine at {$target}".($address ? " ({$address})" : '')." is reachable, but nothing is listening on port {$port}.",
					'steps' => array(
						"Check that the SSH server is running on the server.",
						"Check that {$port} is the port it listens on (\"Settings\" tab).",
						$retry,
					));
			case 'host unreachable':
				return array(
					'meaning' => "There is no network route from {$from} to {$host}".($address ? " ({$address})" : '').".",
					'steps' => array(
						"Check that the server and its network are up.",
						"If the server can only be reached through another host, enter that host as jumphost (\"Settings\" tab).",
						$retry,
					));
			case 'no common algorithms':
				return array(
					'meaning' => "The SSH server at {$target} answered, but it and SSH Key Authority support no key exchange, host key or encryption algorithm in common.",
					'steps' => array(
						"This is typical for a very old SSH server or one with a strongly restricted configuration (KexAlgorithms, HostKeyAlgorithms, Ciphers, MACs in sshd_config).",
						"Update the SSH server or allow a current algorithm set on it.",
					));
			case 'no SSH server answered':
				return array(
					'meaning' => "Something accepted the connection at {$target}, but it did not answer like an SSH server.",
					'steps' => array(
						"Check that {$port} is the port of the SSH server and not of another service (\"Settings\" tab).",
						"If the SSH server limits connections (MaxStartups, fail2ban), it may have closed the connection at once: check its log.",
					));
			}
		}

		switch($message) {
		case 'SSH connection failed':
			return array(
				'meaning' => "No SSH connection to {$target}{$via} could be established, and the cause could not be classified.",
				'steps' => array(
					"Check that the server is running and reachable from {$from} on TCP port {$port}.",
					"The exact error is in the sync log on {$from}.",
					$retry,
				));
		case 'SSH connection failed during login':
			return array(
				'meaning' => "The connection to {$target} was established, but it broke off while SSH Key Authority was logging in as keys-sync.",
				'steps' => array(
					"Check the log of the SSH server on the server (journalctl -u ssh or -u sshd) for the reason.",
					$retry,
				));
		case 'SSH connection timed out':
			return array(
				'meaning' => "The connection attempt to {$target}{$via} did not finish within 60 seconds and was stopped.",
				'steps' => array(
					"Check that the server answers on TCP port {$port} without delay; a server that accepts the connection but answers very slowly (overload, DNS lookups in sshd) causes this.",
					$retry,
				));
		case 'Could not read the private sync key':
			return array(
				'meaning' => "SSH Key Authority could not load its own private key (config/keys-sync). This is a problem of the installation, not of this server, and affects every server.",
				'steps' => array(
					"An administrator of SSH Key Authority has to check that config/keys-sync exists and can be read by the user the sync runs as.",
				));
		case 'SSH host key verification failed':
			return array(
				'meaning' => "{$host} answered with a different SSH host key than the one on record for it. SSH Key Authority does not log in to a server it cannot recognise.",
				'steps' => array(
					"If this is expected (the server was reinstalled or moved, or its host keys were regenerated): {$clear}. The key that the server presents next is then recorded.",
					"If it is not expected, find out what answers at ".($address ?: $host)." before clearing the key: the name may point to another machine now.",
				));
		case 'SSH authentication failed':
			return array(
				'meaning' => "{$host} answered and its host key is the expected one, but it did not accept the login of the keys-sync user.",
				'steps' => array(
					"Check that a user named keys-sync exists on the server and may log in (not locked, not excluded by AllowUsers/AllowGroups).",
					"Check that /var/local/keys-sync/keys-sync on the server contains the public key of SSH Key Authority and is readable by the SSH server; the directory and the file must not be writable by group or others.",
					"Check that sshd is configured with \"AuthorizedKeysFile /var/local/keys-sync/%u\" and was restarted since. The help page has the full setup under \"Setting up full account syncing\".",
					$retry,
				));
		case 'Could not receive host key from target server':
			return array(
				'meaning' => "The connection to {$target} was established, but the server did not send a host key.",
				'steps' => array(
					"Check the log of the SSH server on the server.",
					$retry,
				));
		case 'The tunnel connection via jumphost(s) failed':
			return array(
				'meaning' => "{$host} is reached{$via}, and that tunnel could not be set up.",
				'steps' => array(
					"Check that each jumphost is reachable and accepts the login with the key of SSH Key Authority for the user given.",
					"Check that the jumphost allows TCP forwarding (AllowTcpForwarding) and can itself reach {$target}.",
					$retry,
				));
		case 'Internal error during sync':
			return array(
				'meaning' => "The sync of this server ended without reporting a result: it hit an unexpected error, or it was stopped for taking too long.",
				'steps' => array(
					"It is tried again automatically. If the message stays, the cause is in the sync log on {$from}.",
				));
		}

		// The reason reported by the server is appended to this one
		if(strpos($message, 'Could not read /var/local/keys-sync/.hostnames') === 0) {
			return array(
				'meaning' => "The file /var/local/keys-sync/.hostnames does not exist on the server or cannot be read by keys-sync. SSH Key Authority is configured to sync only to servers that list their own name there.",
				'steps' => array(
					"Create the file on the server with the line \"{$host}\" and make it readable for keys-sync.",
				));
		}
		if(preg_match('/^Multiple hosts with same IP address(?:: (.*))?$/', $message, $matches)) {
			$others = isset($matches[1]) && $matches[1] !== '' ? $matches[1] : 'another server';
			return array(
				'meaning' => "{$host} resolves to ".($address ?: 'an address')." and is reached on port {$port}. The same is true of: {$others}. SSH Key Authority cannot tell which entry is meant and refuses to sync to any of them.",
				'steps' => array(
					"If these entries are the same machine under several names, keep one and make the others aliases of it: an administrator opens an entry that should go and uses \"Add as alias of ...\" in the red box on its page. Its accounts, access rules and leaders are moved to the entry that stays.",
					"If they are different machines, the DNS records are wrong: each name has to resolve to its own address.",
					"The other entries show the same message after their next sync.",
				));
		}
		if(preg_match('/^Multiple hosts with same host key\.?(?:: (.*))?$/', $message, $matches)) {
			$others = isset($matches[1]) && $matches[1] !== '' ? $matches[1] : 'another server';
			return array(
				'meaning' => "{$host} presents an SSH host key that is also on record for: {$others}. Machines with the same host key cannot be told apart, so SSH Key Authority refuses to sync to them.",
				'steps' => array(
					"If they are different machines, they were probably cloned from one image. Regenerate the host keys on all but one (rm /etc/ssh/ssh_host_*; ssh-keygen -A; restart sshd). Then, for each changed server: {$clear}.",
					"If they are the same machine registered several times, keep one entry and make the others aliases of it: an administrator opens an entry that should go and uses \"Add as alias of ...\" in the red box on its page. Its accounts, access rules and leaders are moved to the entry that stays.",
					"If the machines have to share their host keys, an administrator of SSH Key Authority can switch this check off (host_key_collision_protection = 0 in the configuration).",
				));
		}
		if(preg_match('/^Hostname check failed \(allowed: (.*)\)\.?$/s', $message, $matches)) {
			$level = isset($config['security']['hostname_verification']) ? (int)$config['security']['hostname_verification'] : 0;
			$accepted = trim($matches[1]) !== '' ? $matches[1] : '(none)';
			if($level >= 2) {
				$how = "The accepted names come from /var/local/keys-sync/.hostnames on the server".($level == 2 ? ' (or from "hostname -f" if that file does not exist)' : '').". If {$host} is right, add it to that file.";
			} else {
				$how = "The accepted name is what \"hostname -f\" prints on the server. If {$host} is right, set the fully qualified host name of the server accordingly.";
			}
			return array(
				'meaning' => "The server does not agree that it is called {$host}: the names it accepts are {$accepted}. Nothing was synced, as this may not be the server that was meant.",
				'steps' => array(
					$how,
					"If the server is known under another name, an administrator can add that name as an alias of this entry (\"Settings\" tab, \"Aliases\"): the server may then report its hostname or any alias. Or the host name of this entry is changed.",
				));
		}
		if(preg_match('/^(\d+) accounts? failed to sync$/', $message, $matches)) {
			return array(
				'meaning' => "The login worked, but the key file of {$matches[1]} account".($matches[1] == 1 ? '' : 's')." could not be written to /var/local/keys-sync on the server. The accounts concerned are marked \"Failed\" in the list below.",
				'steps' => array(
					"Check that /var/local/keys-sync and every file in it belong to the keys-sync user.",
					"Check that the file system is not full and not mounted read-only.",
					"On servers with LDAP authorization, a user lookup (\"id\") that does not answer in time causes this as well.",
					$retry,
				));
		}
		if(preg_match('/^Failed to clean up (\d+) files?$/', $message, $matches)) {
			return array(
				'meaning' => "The key files were written, but {$matches[1]} file".($matches[1] == 1 ? '' : 's')." in /var/local/keys-sync could not be removed. No account here uses ".($matches[1] == 1 ? 'it' : 'them').". Whatever keys they contain keep working.",
				'steps' => array(
					"Check that every file in /var/local/keys-sync belongs to the keys-sync user and that the directory is writable for it.",
					$retry,
				));
		}
		if(preg_match('/^Cannot access key directory during decommission/', $message)) {
			return array(
				'meaning' => "This server is decommissioned, but /var/local/keys-sync on it could not be read, so its key files were not removed.",
				'steps' => array(
					"Check that the directory exists and belongs to the keys-sync user, or remove the key files by hand.",
				));
		}
		if(preg_match('/^Failed to remove (\d+) key files? during decommission$/', $message, $matches)) {
			return array(
				'meaning' => "This server is decommissioned, but {$matches[1]} key file".($matches[1] == 1 ? '' : 's')." in /var/local/keys-sync could not be removed. The keys in them keep working.",
				'steps' => array(
					"Check that every file in /var/local/keys-sync belongs to the keys-sync user, or remove the files by hand.",
					$retry,
				));
		}

		return array(
			'meaning' => "The last sync of {$host} ended with the message above. SSH Key Authority has no further explanation for it.",
			'steps' => array(
				"The sync log on {$from} shows what happened before and after.",
				$retry,
			));
	}
}
