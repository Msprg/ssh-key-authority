# SSH Key Authority (SKA) - AI Agent Notes

This document gives AI agents enough context to work safely in this repo.

## What this project is
- SKA is a PHP web app that centralizes SSH public key management.
- It integrates with LDAP/AD for users and groups.
- It distributes authorized keys to servers over SSH.

## Repo layout and entry points
- Web entry point: `public_html/init.php`
- Request handling: `requesthandler.php`
- App bootstrap: `core.php`
- Routing: `routes.php` and `router.php`
- Views/controllers: `views/`
- Templates: `templates/`
- Models: `model/`
- Services: `services/` (auth, init scripts)
- CLI scripts: `scripts/` (sync + cron jobs)

## Configuration and secrets
- Main config template: `config/config.ini.example`
- Real config: `config/config.ini` (not in repo)
- Sync SSH keys expected at:
  - `config/keys-sync` (private key)
  - `config/keys-sync.pub` (public key)
- Do not commit any real secrets or keys.

## Core workflows (high level)
- Login: LDAP auth via `services/auth.php` and `ldap.php`, session in `requesthandler.php`.
  - A refused login is a `LoginFailedException` thrown by `AuthService::authenticate()`; its message is shown to
    the user as is. Failures before the password is verified must stay generic ("Invalid username or
    password") so the form cannot be used to probe for accounts; only failures after a successful user bind
    (missing email, disabled in SKA, ...) may be specific. Only `counts_as_attempt` failures feed the rate limit.
  - The password is checked by binding with the DN of the entry found for `user_id` under `dn_user`, so the
    account that is verified is the account that gets the session. Do not bind with a name built from the
    typed username (UPN, `CN=<username>,...`) to decide who is logged in.
- Key upload: stored in `model/publickey.php` and related directories.
- Access rules: `model/access.php` and related access option classes.
- Key distribution: `scripts/sync.php` over SSH to write files under `/var/local/keys-sync/`.
  - Which accounts get a key file, which access rules apply to an account and whom a rule covers is decided
    in `keyfile_common.php` (`list_keyfile_accounts()`, `list_account_rule_sets()`, `expand_access_source()`,
    `list_access_grantees()`), and the file content is built there (`build_account_keyfile()`,
    `build_ldap_user_keyfile()`). The sync, the "Troubleshoot access" tool, the permissions report
    (`model/report.php`) and the inherited rules on the server and account pages all use it. Do not walk
    `group_member` and `access` yourself to say who has access, and do not "fix" an oddity in one caller:
    nested groups are expanded even when inactive, each group once per rule by name, duplicates are kept.
    The report and the tool switch on remembering of group rules and members for the duration of their work
    (`remember_access_rules()`); the sync never does and reads everything at the moment it builds a file.
- Troubleshoot access (Tools menu, admins only): `views/troubleshoot_access.php` asks for a user or key, a
  server and a login name, and `model/accesstroubleshooter.php` explains why access is or is not granted.
  - Rules and the people they cover come from the shared functions above, and the verdict from the generated
    key file. What the tool still checks itself to explain it, and what has to change with the sync, is:
    inactive users and decommissioned servers (`match_rule()`), key destination rules (`examine_keys()`) and
    the LDAP user files (`examine_ldap_login()`).
  - The page shows the verdict, an "access path" diagram (`AccessTroubleshooter::diagram()`: user, groups,
    account, key file, server, login, with the break marked) and then the findings as a "Detailed report" that
    is collapsed by default. `public_html/extra.js` remembers in the browser whether the user opened it. The
    diagram must never look better than the verdict: a new kind of finding needs a place in both.
  - The web process cannot open SSH connections (it cannot read the sync key). Facts about a target server
    (sshd configuration, key directory, login accounts) are collected by `ServerHostFacts::collect_and_store()`
    at the end of each sync and, at most every 15 minutes, by `scripts/supervise_external_keys.php`, and
    stored in `server_host_facts`. Collection must never fail or slow down a sync noticeably.
  - `model/sshdconfig.php` evaluates the collected sshd directives the way sshd does (first value wins,
    Include in place, Match blocks). Text from target servers is untrusted: only allowlisted directives are
    stored, and it is always escaped on output.
- Connecting to a server: `Server::connect_ssh()` (used by the sync and by key supervision) resolves the name,
  refuses a server that shares its address or host key with another managed entry, and only then returns.
  - A collision is reported with the names of the other entries, and those get one sync queued so that their
    status says the same (`resync_colliding_servers()`); a failing server already has a retry scheduled, which
    is what keeps this from looping. A decommissioned entry is compared with managed ones too: cleaning it up
    would empty the key directory of a live server that is the same machine.
  - A host key seen for the first time is stored only after the server accepted the sync key and the key
    turned out not to belong to another entry. A name that does not resolve is never stored as an address.
  - Connection failures are fixed texts starting with "SSH connection failed" (`SSH::describe_connect_failure()`);
    the status text is logged as an event whenever it changes, so never put variable detail (errno text, timing)
    into it. Details go to the error log.
- Server names: an entry has one hostname (what SKA connects to) and any number of aliases (`server_alias`),
  further names of the same machine. A name is the hostname of one entry or an alias of one, never both;
  `ServerDirectory::add_server()`, `Server::add_alias()` and the settings form enforce that in code. Names that
  people type or that stand in a URL are resolved with `get_server_by_name()`; `get_server_by_hostname()` is for
  the identity of an entry. "Add as alias of ..." (`ServerAliasMerge`) turns a duplicate entry into an alias:
  it moves accounts (same entity, so rules, memberships and keys follow), combines accounts both entries have,
  moves leaders, notes and the log, deletes the duplicate and queues a sync, all in one transaction. It is the
  only place that deletes a server row, and it writes access rows directly (to keep who granted them and
  when), so it logs "Access add", "Member add" and the like itself: a new table that hangs on a server or an
  account needs a place there.
- Bulk actions on servers (server list, admins only): `views/servers_bulk_action.php` asks, `ServerBulkAction`
  does it server by server through the same model methods as the page of one server or account (so events,
  mails and syncs are the same) and returns one result per server (changed / skipped / failed and why), which
  the page shows. Actions that take access away or hand it out (decommission, grant, revoke) are run with
  `$dry_run` first and shown on `servers_bulk_confirm`; a new action of that kind needs a dry run too.
- Records: `Record::update()` writes only the fields this object assigned or changed and refreshes the rest
  from the database. Jobs hold objects for minutes; writing a whole stale row back is what used to turn a fresh
  "Synced successfully" red and put a cleared host key back. Do not reintroduce "write whatever differs".
- Sync requests: one request per server waits at a time (`SyncRequestDirectory::add_sync_request()` drops a
  second one; a running or scheduled one does not count), the daemon runs one sync per server at a time and
  releases requests left "in progress" when it starts. A sync of a single account (`--user`) never sets the
  status of the whole server to success.
- Sync daemon (`scripts/syncd.php`): it looks at its sync processes in passing (`SyncProcess::poll()`) and never
  waits for one, so a request ("Sync now") starts within a second even while other syncs are stuck on
  unreachable servers. Every 10 seconds it notes the time in `sync_daemon`; `SyncDaemonStatus` tells the pages
  when that sign of life is older than two minutes, and they say that the daemon is not running (server list,
  server page, and next to a pending status) instead of showing "Pending" for ever.
- "Explain" on the server page: `SyncStatusExplanation` turns the status message into what happened and what
  to do, for that server and that viewer. A new status message needs an entry there and in `templates/help.php`.
- Supervision results: `server.key_supervision_error` holds one finding per line, and `SupervisionReport` sorts
  them by prefix: "Not scanned: " (the server was not reached), "Limited: " (keys-sync may not read a home directory
  or the sshd configuration: how the target is set up, not an error) and everything else (a problem). Only
  problems are shown red and reach the monitoring status file as `key_supervision_error`. Pages must go through
  `SupervisionReport` instead of testing the column for null, and a new message of the scan has to pick its kind.
  A scan that cannot connect queues one sync if the sync status is not a failure yet and no request waits (once
  per failure, then only when the host facts are older than six hours, so a sync that succeeds cannot loop), so
  a server that stopped accepting the sync key does not stay "Synced successfully" until somebody changes it.
  A run that does not get through keeps the findings of the last one that did (`SupervisionReport::kept_text()`;
  lines about how one run went, such as an unwritable status file, are not findings and are not kept).
  Changes are logged as one "Supervision change" event with the findings that came and went
  (`SupervisionReport::changes()` in `Server::update()`); "Not scanned" lines are never logged, the sync status
  records the connection. `Server::update()` also does not log `sync_status` when `sync_report()` has just logged
  the message of that change. Do not go back to logging whole texts or both lines.
  Which `~/.ssh/authorized_keys` files the scan reads is decided per account by `SshdConfig::authorized_keys_paths()`
  on the configuration read with `ServerHostFacts::read_sshd_config()`: the same evaluation as "Troubleshoot
  access" (first value wins). Do not go back to a check of its own; "last line wins" disagreed with sshd.
- Periodic tasks:
  - `scripts/ldap_update.php` (LDAP sync)
  - `scripts/supervise_external_keys.php` (detect external keys)
  - `scripts/syncd.php` (daemon for key sync)

## Data model (key tables)
See `migrations/00x.php` for schema.
- Users: `user`, `entity`
- Groups: `group`, `group_member`
- Servers: `server`, `server_account`
- Keys: `public_key`
- Access rules: `access`, `access_option`
- Events/audit: `entity_event`, `server_event`
- Server aliases: `server_alias` (other names of the machine behind a server entry)
- Sync: `sync_request`, `external_key`, `sync_daemon` (one row, sign of life of the sync daemon)
- Facts collected from target servers: `server_host_facts` (one JSON snapshot per server)

## Development and runtime notes
- Version string: never hardcode it. `ska_version()` in `core.php` reads `VERSION` (written by the
  Dockerfile from the `SKA_VERSION` build arg, which CI sets via `git describe`), else `git describe`
  on a checkout, else `dev`. Releasing = pushing a git tag that is the version
  (`1.7.1`, no `v`, no suffix); `.github/workflows/docker.yml` then builds `<tag>` and moves `latest`. A GitHub
  release is optional.
- PHP 8.2+, MySQL/MariaDB, LDAP.
- Docker is the preferred deployment method (`Dockerfile`, `docker-compose.yml`).
- Container start goes through `scripts/docker-entrypoint.sh`: it fixes ownership of the log files in the
  bind-mounted `/var/log/ska` (each belongs to the user of its cron job: `ldap_update` runs as www-data,
  `supervise_external_keys` as keys-sync because it needs the sync key) and of `/var/local/keys-sync`,
  installs the mounted sync key pair, warns when the web user can read the private key, then execs
  supervisord. Without this, cron jobs silently fail on root-owned host dirs.
- Cron and supervisor configs live under `etc/`.
- Web assets in `public_html/` (Bootstrap + jQuery).

## Where to look for changes
- UI changes: `templates/` and `views/`
- Access rules as data: `model/access.php` and `model/accessoption.php`; who has access as a result:
  `keyfile_common.php`
- LDAP behavior: `ldap.php` and `services/auth.php`
- Sync behavior: `scripts/sync.php` and `scripts/sync-common.php`; key file content: `keyfile_common.php`
- "Why can't X log in": `model/accesstroubleshooter.php`, `model/sshdconfig.php`, `model/serverhostfacts.php`

## Safety checks for edits
- Validate any change that touches SSH key generation or distribution.
- Do not change key file paths without updating docs and server config.
- Avoid modifying LDAP queries without checking group/user assumptions.
- Keep audit/event logging intact when altering access flows.

## Diagnosing an installation
- `scripts/collect_diagnostics.php` prints a read-only report (environment, configuration without secrets,
  server table with status, last message and its age, collision groups, contradictions between sync status
  and supervision, sync queue, recent events of unhealthy servers, log tails). It does not load the
  application, so it also runs against older releases: `docker exec -i <container> php -- --probe /srv/keys <
  scripts/collect_diagnostics.php`. Ask for its output before guessing at a production problem.

## Testing guidance
- No automated tests in repo.
- For changes, prefer targeted manual verification:
  - Login and LDAP auth flow
  - Add/Remove public keys
  - Create/Remove access rules
  - Trigger a sync (CLI) and verify output files

