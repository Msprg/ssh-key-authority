# Unmanaged keys

The sync writes SKA's key files under `/var/local/keys-sync/` and does not touch `~/.ssh/authorized_keys`.
If sshd on a target server still reads `~/.ssh/authorized_keys`, keys placed there by hand work alongside SKA
and bypass its access rules. SKA calls these *external keys*. It does not manage them, but it looks for them,
lists them for review and removes the ones you deny from those files.

This is done by `scripts/supervise_external_keys.php`, which cron runs every 5 minutes.

## What the scan looks at

Each run connects as `keys-sync` to every server whose key management is set to SSH Key Authority
(servers set to another system, to disabled or to decommissioned are skipped). On each server it:

1. Reads the sshd configuration to know for which accounts `~/.ssh/authorized_keys` is in use (see
   [How the sshd check works](#how-the-sshd-check-works)). If the server's key supervision setting is
   "Disabled", no files are read.
2. Reads `/etc/passwd` and skips accounts whose shell is `/bin/false`, `/usr/bin/false` or a `nologin`
   shell in `/bin`, `/sbin`, `/usr/bin` or `/usr/sbin`.
3. For each remaining account (or only `root`, see below) reads `<home>/.ssh/authorized_keys` and
   `<home>/.ssh/authorized_keys2`, as far as sshd honours them for that account. A missing file is not an error.
4. Parses every line that is not empty and does not start with `#`. Key options in front of the key type are
   accepted. The key comment is kept.
5. Removes keys you have denied from these files.
6. Writes the [status file](#status-file-and-monitoring) and refreshes the server facts used by
   [Troubleshoot access](troubleshoot-access.md) when they are missing, at least 15 minutes old, or a
   refresh has been requested.

A key is identified by its base64 key data only. The same key in several accounts or on several servers is
one entry in SKA with several *occurrences* (account, server, comment).

### Key supervision setting per server

Administrators set this on the server page, in the Settings tab, under "Key supervision":

| Setting | Stored value | Accounts scanned |
| --- | --- | --- |
| Scan keys of root and all user accounts | `full` | every active account in `/etc/passwd` |
| Scan only keys of the root account, no other user accounts | `rootonly` | only the account named `root`, if its shell is active |
| Disabled - Do not scan any keys | `off` | none |

New servers, whether added one by one or imported, get the value of `[general] default_key_supervision`.
`rootonly` gives `rootonly`. `off`, an empty value and the other values PHP's ini parser turns into an empty
string (`no`, `false`, `none`) give `off`. Every other value gives `full`. The key has no built-in default:
without it, adding a server fails with an error. Changing the default later does not affect existing servers. See [Configuration reference](../reference/configuration.md#general).

With "Disabled" the script still connects to the server, writes the status file and collects server facts;
it only skips reading `authorized_keys` files.

### How the sshd check works

The script reads the sshd configuration the way sshd does: `/etc/ssh/sshd_config` (or `/usr/etc/ssh/sshd_config`
where the system keeps it there), every `Include` at the place where it stands, the first value of a setting
wins, and `Match` blocks are taken into account. It is the same evaluation the
[Troubleshoot access](troubleshoot-access.md) tool uses.

For each scanned account it works out which files `AuthorizedKeysFile` names for that login and reads
`<home>/.ssh/authorized_keys` and `<home>/.ssh/authorized_keys2` only if sshd would. Without any
`AuthorizedKeysFile` setting both are read, as that is the sshd default. A setting inside a `Match` block that
depends on the connection (address, port) or on group membership counts as applying, so that a file sshd may
read is not skipped.

!!! note
    Releases before 1.7.3 used the last `AuthorizedKeysFile` line of all files instead of the first. On a server
    where two files set it differently (for example drop-ins left by older versions of the install script),
    the scan then looked at files sshd ignores, or skipped files sshd reads.

If part of the configuration cannot be read (see [Scan results](#scan-results)), the home key files of every
scanned account are read. A setting that names a file called `authorized_keys` or `authorized_keys2` in a
`.ssh` directory by another path than the home directory in `/etc/passwd` (a home behind a symbolic link)
is taken to mean the file in the home directory. Other files named in `AuthorizedKeysFile` are not scanned.

## What `keys-sync` needs on the target server

The scan runs as `keys-sync`, not as root, and SKA does not change any permissions for it. For each scanned
account, `keys-sync` must be able to:

- enter the home directory and `~/.ssh`,
- read `authorized_keys` and `authorized_keys2` if they exist,
- write them, so that denied keys can be removed.

Where it cannot, the scan goes on with what it may look at and records this as a
[limit of the scan](#scan-results), not as an error: a home directory that cannot be entered counts as
"cannot read" even when there is no key file, and a key file that `keys-sync` can read but not write is
noted as not writable, whether or not it holds a denied key. On most systems full coverage means granting
access explicitly, for example with POSIX ACLs. If you do not want that, you can leave the limit standing, or
use "Scan only keys of the root account" or "Disabled" for the server.

The same goes for the sshd configuration: a file that `keys-sync` may not read (mode 0600 is the default on
RHEL-like systems) is noted as a limit. The scan then cannot tell which key files sshd honours and reads the
home key files of every scanned account: a key that sshd ignores gets listed, instead of a key that works
going unseen.

See [Prepare target servers](../getting-started/target-servers.md) for the rest of the target server setup.

## Reviewing keys

The **Public keys** page has four tabs. "Managed keys" lists the keys uploaded to SKA. The other three list
external keys:

| Tab | Contents | Buttons |
| --- | --- | --- |
| New keys | keys found by the scan that nobody has decided on yet, followed by the [scan results](#scan-results) of all servers whose key management is SSH Key Authority | Allow, Deny |
| Allowed keys | keys marked as allowed | Deny |
| Denied keys | keys marked as denied | Allow |

Each entry shows the key type and data and a table of occurrences: `account@hostname` and the key comment
found there.

A decision applies to the key everywhere: allowing or denying a key affects every account and every server
it is on, now and in the future.

!!! warning
    The page is in the main menu for every user, and the view does not check for administrator rights before
    accepting Allow or Deny. Any user who can log in to SKA can allow or deny an external key. SKA records no
    entry in its activity log for these decisions; only "Allow" sends an email (see below).

### Allow

The key's status becomes "allowed". SKA leaves it in place wherever it appears and sends an email with the
subject "Key has been allowed" to `[email] report_address`, naming who allowed it and linking to the Allowed
keys tab.

### Deny

The key's status becomes "denied". No email is sent. On the next scan (cron starts one every 5 minutes, and
skips a start while the previous run is still going), the script
rewrites each scanned `authorized_keys` and `authorized_keys2` file that contains the key without the lines
holding it. Each removal is printed to the script's output, which cron appends to
`/var/log/ska/supervise_external_keys.log` in the shipped crontab:

```text
2026-11-26T10:15:02+00:00 /home/alice/.ssh/authorized_keys: Removed key with comment alice@laptop
```

The removal only reaches files the scan reads: accounts skipped by the server's setting, accounts with an
inactive shell, servers where the sshd check says `authorized_keys` is not in use, and other paths named in
`AuthorizedKeysFile` are left alone. If a file cannot be written, the key stays and the failure is recorded
as a scan error.

## How keys come and go

After reading all servers, the script compares what it found with the database:

| Situation | What SKA does |
| --- | --- |
| Key found that SKA has never seen | stored with status "new", an email is sent |
| Known key found (any status) | occurrences updated: new locations added, vanished ones removed; no email |
| Key with status "new" no longer found anywhere | the entry is deleted |
| Allowed or denied key no longer found anywhere | the status is kept, the occurrence list becomes empty |

A deleted "new" key that turns up again later counts as never seen: it is stored again and emailed again.
An allowed or denied key keeps its status, so a denied key that is added again is removed again on the next
scan.

!!! note
    A server that cannot be scanned in a run contributes no occurrences to that run. Its occurrences disappear
    from the list until the next successful scan, and a "new" key found only on that server is deleted and
    reported again by email once the server is reachable. The same happens when a server's setting is changed
    to "Disabled".

## Email about new keys

When a key is stored for the first time, one email goes out per key. It contains the key type and data and,
depending on how many places it was found in, the account and comment, or a table of accounts and comments
per server. Subjects are "New ssh key appeared on account@host", "New ssh key appeared on host" or
"New ssh key appeared on multiple servers".

Recipients:

- **To**: the leaders of the affected accounts that exist as active server accounts in SKA, and the leaders
  of each affected server (members of active leader groups included). A server's leaders move to Cc when
  every active account SKA has for that server is affected and has leaders of its own, and also when SKA
  has no active accounts for that server.
- **Cc**: `[email] report_address`, always.

Mail is only sent when `[email] enabled` is set, and `[email] reroute` applies as for all SKA mail. See
[Configuration reference](../reference/configuration.md#email).

A known key that appears in a further account or on a further server does not trigger an email. Check the
New keys tab, or rely on the monitoring warning below.

## Scan results

What a scan has to say about a server is stored per server, one finding per line, and replaced on every
run. There are three kinds, and only the first is treated as an error:

| Kind | Stored as | Shown |
| --- | --- | --- |
| Problem | a line without prefix | red box on the server page, warning sign next to the sync status in the server list and on the home page, listed in full on the Public keys page |
| Not scanned | `Not scanned: <reason>` | box on the server page; in the server list a grey marker, and only if the sync of the server does not fail as well (then the sync status names the reason already) |
| Limited | `Limited: <what>` | blue box on the server page; in the server list a grey marker, unless the scan also found a problem (then the warning sign is shown) |

On the Public keys page, at the bottom of the New keys tab under "Errors while scanning for new keys",
problems are listed in full; servers that were not scanned and servers with limited supervision follow as
two lists that are folded by default. All places show only servers whose key management is SSH Key Authority.

A limit is how the target server is set up: `keys-sync` is an ordinary user there and may not look at
everything. It stays until somebody changes the permissions or the key supervision setting, so it is not
reported as an error, and it does not make the [monitoring check](#status-file-and-monitoring) warn. It does
mean that keys in the files the scan cannot read are not found.

When the findings of a server change, its log gets one entry that names the findings that are new and the
ones that are no longer reported. That a server was not scanned is not logged by the scan: the sync connects
in the same way and logs the failure as its status. The scan itself therefore adds no entry when a
connection fails for one run and works again in the next. If the sync that the scan queued failed as well, the
log shows that as a sync status change, and the recovery with the retry half an hour later.

| Message | Kind | Cause |
| --- | --- | --- |
| `Not scanned: <reason>` | not scanned | the connection failed, so nothing on the server was looked at. The reason is the one the sync shows as status. If the sync status does not show a failure yet (a sync only runs when something changes), the scan queues one sync so that it does (once per failure, and again only when nothing has reached the server for six hours). The status file on the server is not written in this case, and what the last scan that got through reported stays stored and shown next to this line |
| `Scan failed: <reason>` | problem | the server was reached but the scan broke off, for example because `/etc/passwd` or the sshd configuration could not be read for a reason other than permissions. Nothing on the server was looked at; details are in the error log. What the last scan that got through reported stays next to this line |
| `Cannot read ~/.ssh/authorized_keys of <n> accounts (<reason>), keys in there are not supervised: <names>` | problem | the files exist but reading failed for a reason other than permissions (I/O error, stale NFS handle) |
| `Limited: the keys-sync user is not allowed to read <files>, so the scan cannot tell which key files sshd honours and reads ~/.ssh/authorized_keys of every account` | limited | part of the sshd configuration is hidden from `keys-sync`. The scan reads the home key files of every scanned account, whatever the readable part says |
| `Limited: <files> does not exist or the keys-sync user cannot see it ...` | limited | as above, for a missing file |
| `Limited: part of the sshd configuration could not be taken into account: <path> (<reason>), so the scan cannot tell ...` | limited | an `Include` could not be followed (directory not listable, too many files, a pattern outside the sshd configuration directories), or a file is too large and was read in part |
| `Limited: cannot read ~/.ssh/authorized_keys of <n> accounts (permission denied), keys in there are not supervised: <names>` | limited | `keys-sync` cannot enter the home directories or read the key files of these accounts |
| `Limited: the authorized_keys files of <n> accounts are not writable for the keys-sync user, a denied key could not be removed from them: <names>` | limited | `keys-sync` can read the files but not write them. Nothing is wrong until a key in one of them is denied |
| `Line <n> in <file> has an invalid format.` | problem | the line is not a key line the scan understands |
| `Line <n> in <file> has a key of type <type>, which is not supported: the key is not supervised.` | problem | the name of the key type is longer than 64 characters, which no key type of OpenSSH is |
| `Removing 'denied' keys from <file> failed: ...` | problem | writing the cleaned file failed |
| `Could not save status info in <file>: ...` | problem | the status file could not be written |

Keys that were known on a server stay listed while that server cannot be scanned; they are only dropped
after a scan that no longer finds them.

Key lines may be separated by blanks or tabs and may end in CRLF. The security key
types `sk-ssh-ed25519@openssh.com` and `sk-ecdsa-sha2-nistp256@openssh.com` are supervised like any other
key.

## Status file and monitoring

Both the sync and this script write a JSON status file on the target server, by default
`/var/local/keys-sync.status` (`[monitoring] status_file_path`, see
[Configuration reference](../reference/configuration.md#monitoring)). Relevant to unmanaged keys are:

- `key_supervision_error`: the problems the scan found, or `null`,
- `key_supervision_limits`: what the scan may not look at on this server, or `null` (the shipped check does not
  warn about it),
- `accounts_with_unnoticed_keys`: accounts holding a key that is still "new" and was first seen there at
  least 96 hours ago,
- `expire`: the time of writing plus `[monitoring] status_file_timeout` seconds (7200 if the key is
  missing; the example configuration sets 93600).

`keys-sync` must be able to write the file; see
[Prepare target servers](../getting-started/target-servers.md#status-file). If writing fails, the error is
added to the server's scan results as a problem.

`monitoring/checkmk_script.py` is a Checkmk local check that reads `/var/local/keys-sync.status` (the path is
fixed in the script). It reports WARN when the scan found a problem, when the file has expired, when the sync
status is not "sync success", and when there are unnoticed keys:

```text
1 keys_sync_status - There have been new external keys for at least 96 hours on following accounts: (root, alice) - Please allow or deny them in the SKA web ui.
```

Because the scan rewrites the file every 5 minutes on reachable servers whose key management is SSH Key
Authority, an expired file usually means SKA could not connect for longer than the timeout, or the server's
key management was changed. See [Monitoring and logs](../operations/monitoring.md#checkmk-local-check).

## Running the scan by hand

Run the script as the same user as the cron job, from any directory:

```bash
php /srv/keys/scripts/supervise_external_keys.php
```

It prints one block per server ("Reading external ssh keys from ...", "Keys not read: ..." for a server that
could not be scanned, and any removals). Scan results are mostly not printed; they are stored for the server pages as described above.
Which user runs the job depends on the installation: see [Install with Docker](../getting-started/docker.md#who-reads-the-private-key)
and [Install without Docker](../getting-started/bare-metal.md#cron-jobs).
