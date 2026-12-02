# Install with Docker

Docker is the recommended way to run SKA. The image holds the whole application in one container: the web
interface, the cron jobs and the sync daemon. The database runs in a second container.

## The image

The image is published on Docker Hub as `msprg/ssh-key-authority` for `amd64` and `arm64`.

| Tag | Contents |
|---|---|
| `<version>`, for example `1.6.0` | A published release. The tag is the name of the GitHub release. |
| `latest` | The most recent published release. |
| `latest-master` | The current tip of the `master` branch. |
| `latest-dev` | The current tip of the `dev` branch. |

Each of these also exists with an `-amd64` or `-arm64` suffix for a single architecture. Branch tags are
rebuilt on every push to the branch, except pushes that only change documentation. For production, pin a
release tag so an upgrade only happens when you change the tag.

The version is baked into the image at build time and shown in the page footer (`%v` in `[web] footer`).
Release images show the tag, branch images show the output of `git describe`, for example
`1.6.0-3-gabc1234`.

## What you need

- A host with Docker and Docker Compose.
- An LDAP or Active Directory server the container can reach, and an LDAP group whose members will be SKA
  administrators. See [LDAP and Active Directory](../operations/ldap.md).
- Outbound SSH from the container to the servers SKA will manage.
- A reverse proxy that terminates TLS, if users should reach SKA over HTTPS. The container itself only
  serves plain HTTP.

## Directory layout

The example compose file keeps everything under `./data/ska/` next to `docker-compose.yml`:

```text
docker-compose.yml
data/ska/
  config/                    its files are mounted one by one into /srv/keys/config
    config.ini
    keys-sync                private key SKA uses to log in to servers
    keys-sync.pub            its public key
  logs/                      mounted at /var/log/ska
  var/local/sync/            mounted at /var/local/keys-sync
  db-data/                   MariaDB data directory
```

## Step 1: compose file

Copy `docker-compose.yml.example` from the repository to `docker-compose.yml`. It defines two services.

**`ska-app`** is SKA itself.

- `build:` builds the image from the checkout. To use the published image instead, remove the `build:`
  section and set the tag you want, for example `image: msprg/ssh-key-authority:1.6.0`.
- `ports: "80:8080"` publishes the container's web server on port 80 of the host. Put your reverse proxy
  in front of it, or change the host side of the mapping.
- `depends_on` with `condition: service_healthy` starts SKA only once the database answers.
- Volumes:
    - `./data/ska/config/config.ini` to `/srv/keys/config/config.ini`, read-only (`:ro`).
    - `./data/ska/config/keys-sync` and `keys-sync.pub` to `/srv/keys/config/keys-sync.host` and
      `keys-sync.pub.host`, read-only. The container installs its own copies from these, see
      [Step 3](#step-3-sync-key-pair).
    - `./data/ska/logs` to `/var/log/ska`, for the logs of the cron jobs.
    - `./data/ska/var/local/sync` to `/var/local/keys-sync`.
- The health check fetches `http://localhost:8080/` every 30 seconds and fails on an HTTP error status. A
  redirect to the login page counts as healthy. The Dockerfile defines the same check, so it also applies
  when you run the image without Compose.

**`ska-db`** is MariaDB (`mariadb:11.8.5` in the example).

- Fill in `MARIADB_ROOT_PASSWORD` and `MARIADB_PASSWORD`. The example leaves both empty.
- `MARIADB_DATABASE` (`ska-db`) and `MARIADB_USER` (`ska-user`) create the database and the account SKA
  uses. They must match `[database]` in `config.ini`.
- Data lives in `./data/ska/db-data`.
- The health check runs `mariadb-admin ping` with the SKA account every 10 seconds.

## Step 2: config.ini

Create `data/ska/config/config.ini` from `config/config.ini.example` in the repository. At a minimum set:

- `[web] baseurl`: the address users open, for example `https://ska.example.com`.
- `[database]`: `hostname = ska-db` (the service name), `port = 3306`, and the user, password and database
  name from the compose file.
- `[ldap]`: server, base DNs, attribute mapping and `admin_group_cn`.
- `[email]`: sender and recipient addresses.

Leave `[general] timeout_util = GNU coreutils` as it is: the image is based on Debian. Every setting is
described in the [Configuration reference](../reference/configuration.md).

`config.ini` is mounted as a single file. Create it before the first start: if the file is missing, Docker
creates a directory of that name instead. After editing it, restart the container
(`docker compose restart ska-app`): many editors replace the file when saving, and the container then still
sees the old one.

For LDAPS and StartTLS, the image ships `/etc/ldap/ldap.conf` with
`TLS_CACERT /etc/ssl/certs/ca-certificates.crt`, so certificates from public CAs are trusted. If your
directory uses a private CA, mount a CA file into the container and your own `ldap.conf` over
`/etc/ldap/ldap.conf` that points `TLS_CACERT` to it.

## Step 3: sync key pair

SKA logs in to every managed server as `keys-sync` with one key pair. Generate it without a passphrase
(SKA loads the private key without one) and in PEM format:

```bash
ssh-keygen -t rsa -b 4096 -m PEM -N '' -C ska-sync -f data/ska/config/keys-sync
```

This writes `keys-sync` and `keys-sync.pub`. The public key goes onto every target server, see
[Prepare target servers](target-servers.md). It is also shown on the Help page of SKA once it runs.

### Who reads the private key

Inside the container only the user `keys-sync` reads `config/keys-sync`. It runs:

- the sync daemon, which writes the key files to the servers, and
- the cron job `supervise_external_keys.php`, which looks for keys that SKA does not manage and refreshes
  the server facts used by [Troubleshoot access](../guide/troubleshoot-access.md).

The web interface runs as `www-data` and does not need the private key. It must not be able to read it:
whoever finds a hole in the web application could otherwise log in on every managed server. `www-data` only
reads the public key, to show it on the Help page.

!!! warning
    Keep the private key out of backups and places that other people can read. Anyone who has it can log in
    as `keys-sync` on every managed server and change who has access.

### Mounting the key: `*.host` (the example)

The example compose file mounts the two files as `config/keys-sync.host` and `config/keys-sync.pub.host`,
read-only. At every start, `scripts/docker-entrypoint.sh` copies them to `config/keys-sync` (owner
`keys-sync`, mode 600) and `config/keys-sync.pub` (owner `keys-sync`, mode 644) inside the container. The
owner and mode on the host do not matter to the container, so keep the private key there as restrictive as
you like:

```bash
chown root:root data/ska/config/keys-sync
chmod 600 data/ska/config/keys-sync
```

The copies are written into `/srv/keys/config` of the container. This is why the example mounts single
files: a `config` directory mounted read-only as a whole cannot take the copies. The container then prints
a warning at start and runs without a usable key.

### Mounting the key directly

You can also mount the private key straight to `/srv/keys/config/keys-sync`. A bind mount keeps the numeric
owner and mode of the host file, so the file has to belong to the UID of `keys-sync` in the image, with mode
600. The user is created with `useradd --system` and has no fixed UID. To see it:

```bash
docker compose run --rm --no-deps --entrypoint id ska-app keys-sync
```

If the mount is writable and the owner or mode is wrong, the entrypoint sets `keys-sync:keys-sync`, mode
600, and says so in the container output (`NOTICE`). This changes the file on the host. On a read-only
mount nothing is changed.

### The warning at start

The entrypoint checks the private key at every start and writes the result to the container output
(`docker compose logs ska-app`), each line starting with `ska-entrypoint:`.

| Message | Meaning | What to do |
|---|---|---|
| `WARNING: the private sync key ... is readable by the web user` | The key is owned by `www-data` or readable by group or others, on a mount the container cannot change. This is what a `config` directory mounted as a whole with a key of mode 644 looks like. SKA works, but the web interface has access to the key. | Switch to the `*.host` mounts of the example, or correct owner and mode on the host. |
| `WARNING: the private sync key ... cannot be read by keys-sync` | Neither the sync daemon nor the search for unmanaged keys can log in to servers. | Same as above. |
| `WARNING: could not install ...keys-sync.host` | The `*.host` files are there, but `config` is a read-only directory mount. | Mount the files one by one, as in the example. |
| `WARNING: there is no private sync key` | Nothing is mounted at `config/keys-sync` or `config/keys-sync.host`. | Mount the key pair. |
| `NOTICE: ... changed to keys-sync:keys-sync, mode 600` | The key was on a writable mount with a wrong owner or mode and has been corrected. | Nothing. |

The container starts in all of these cases, so that the web interface stays reachable.

## Step 4: first start

```bash
docker compose up -d
docker compose ps
docker compose logs -f ska-app
```

The database schema is created by the first SKA process that connects to the database (a web request, a
cron job or the sync daemon). No separate setup command exists.

Open `http://ska.example.com/` (or the address of your reverse proxy) and sign in with an LDAP account.

## First admin login

There is no built-in admin account. A user is an administrator when the LDAP search for their groups
under `[ldap] dn_group` returns a group whose `cn` equals `[ldap] admin_group_cn` exactly. With
`indirect_group_memberships = 1`, membership through nested groups counts as well (this uses an Active
Directory matching rule).

The admin flag is read from LDAP when the user logs in and on every run of `ldap_update.php` (every
minute). The same job creates the admin group in SKA if it does not exist yet. If you are not an
administrator after logging in, check the group name and membership first, then
`data/ska/logs/ldap_update.log`.

## What runs in the container

`tini` is PID 1. It starts the entrypoint, which:

1. creates `/var/log/ska` and its two log files and gives each log to the user of its cron job
   (`ldap_update.log` to `www-data`, `supervise_external_keys.log` to `keys-sync`),
2. creates the lock files of the cron jobs in `/run/ska`, with the same owners,
3. creates `/var/local/keys-sync` and gives it to `keys-sync`,
4. installs the `*.host` key files if present,
5. checks who can read the private sync key and `config.ini`, and warns if that is wrong (see
   [The warning at start](#the-warning-at-start)),
6. starts `supervisord` in the foreground.

Ownership is fixed on every start because bind mounts replace the directories prepared in the image,
including their owner. A cron job whose log file belongs to another user never starts, and nothing reports
it.

`supervisord` runs four programs and restarts them if they exit:

| Program | Runs as | Purpose |
|---|---|---|
| `php-fpm` | `www-data` workers | PHP for the web interface, listening on port 9000 |
| `nginx` | root (master process) | Web server on port 8080 (IPv4 and IPv6), document root `/srv/keys/public_html` |
| `cron` | root, jobs as `www-data` and `keys-sync` | Periodic jobs from `/etc/cron.d/ska`, daily log rotation, Debian's session cleanup |
| `keys-syncd` | `keys-sync` | `scripts/syncd.php`: picks up sync requests and runs `sync.php` per server |

The cron jobs, each guarded by `flock` so runs never overlap:

| Schedule | Script | Runs as | Log |
|---|---|---|---|
| every minute | `scripts/ldap_update.php` | `www-data` | `/var/log/ska/ldap_update.log` |
| every 5 minutes | `scripts/supervise_external_keys.php` | `keys-sync` | `/var/log/ska/supervise_external_keys.log` |

When a job is due while its previous run is still going, it is not started, and one line is written to its
log instead:

```text
2026-11-26T10:15:01+00:00 supervise_external_keys: run skipped, the previous run is still going
```

Many of these lines in a row mean that one pass over all servers takes longer than 5 minutes, or that a run
hangs.

php-fpm listens on port 9000 on all addresses of the container, not only on `127.0.0.1`. The port is not
published on the host, but other containers on the same Docker network can reach it.

The sync daemon checks for pending sync requests every second. Requests are created when a change affects
access, in the web interface or when `ldap_update.php` applies a change from LDAP (for example a user who
was deactivated or changed groups). There is no scheduled full sync in the container. How a sync works is described in
[How keys reach servers](../concepts/key-distribution.md).

## Logs

- `docker compose logs ska-app`: output of nginx (access and error log), supervisord and the sync daemon,
  including the output of every sync.
- php-fpm writes its own log to `/var/log/php8.2-fpm.log` inside the container (the Debian default, which
  the image does not change). It is not a volume.
- `data/ska/logs/ldap_update.log` and `data/ska/logs/supervise_external_keys.log`: the cron jobs. The
  image rotates them with logrotate (`/etc/logrotate.d/ska`): once a week, or on the daily check as soon as
  a file is larger than 50 MB. Eight old files are kept, compressed
  (`ldap_update.log.1.gz`, `ldap_update.log.2.gz`, ...). Do not rotate the same files on the host as well.
- The audit trail of changes is stored in the database and shown in the web interface.

See [Monitoring and logs](../operations/monitoring.md) for what to watch.

## Running scripts by hand

The scripts live under `/srv/keys/scripts`. Run sync tasks as `keys-sync`, so they use the same key and
permissions as the daemon. For example, to show what would be written to one server without changing it:

```bash
docker compose exec --user keys-sync ska-app php /srv/keys/scripts/sync.php --host server1.example.com --preview
```

All scripts are described in [CLI scripts and JSON endpoints](../reference/cli-and-api.md).

## HTTPS

The container serves plain HTTP on port 8080. Terminate TLS in a reverse proxy in front of it and set
`[web] baseurl` to the `https://` address.

!!! note
    SKA sets the `Secure` flag on its session cookie only when PHP sees the request as HTTPS. Requests
    reach PHP through the container's own nginx over plain HTTP, so behind a proxy the flag is not set.
    The cookie is still `HttpOnly` and `SameSite=Strict`. See [Security](../operations/security.md).

PHP sessions are stored in `/var/lib/ska/sessions` inside the container, which is not a volume. Users have
to log in again after the container is recreated. Session files are kept for as long as
`[security] session_timeout` allows, see [Security](../operations/security.md#session-files-can-expire-earlier).

## Building the image locally

The Dockerfile takes the version shown in the footer from the `SKA_VERSION` build argument. Without it,
the footer says `dev`.

```bash
SKA_VERSION=$(git describe --tags --always) docker compose up -d --build
```

or without Compose:

```bash
docker build --build-arg SKA_VERSION=$(git describe --tags --always) -t ska:local .
```

The build writes the version to `/srv/keys/VERSION` and removes `.git` from the image.

## Upgrading

1. Back up the database and the config directory (see below). Migrations only go forward, so the backup is
   your way back.
2. Change the image tag in `docker-compose.yml` (or pull `latest` again), then:

    ```bash
    docker compose pull ska-app
    docker compose up -d
    ```

3. Watch `docker compose logs ska-app` and log in once.

Database migrations apply automatically. Each SKA process compares the highest applied migration in the
`migration` table with the number the code expects (`model/migrationdirectory.php`) and applies the missing
ones from `migrations/` in order.

Read the release notes before upgrading for any new settings in `config/config.ini.example`. Your
`config.ini` is not changed by an upgrade.

### Upgrading from 1.6.0 or earlier

- **Every managed server is synced once.** Migration 012 queues a sync of every server whose keys SKA
  manages, so that every sync status shown afterwards is current and not the result of a sync long ago.
  The sync daemon works through the queue after the start; with many servers this takes a few minutes.
- **Two more migrations.** Migration 013 adds the table `sync_daemon`, in which the sync daemon notes every
  10 seconds that it is alive. Migration 014 widens the column `external_key.type`, so that keys of type
  `sk-ecdsa-sha2-nistp256@openssh.com` (ECDSA keys on a FIDO token) are supervised. Such keys did not fit
  before and may now appear as new unmanaged keys, with the usual mail.
- **A red notice when the sync daemon is not running.** After the upgrade the Servers list (and every
  server page) shows a red notice when the daemon has not written its sign of life for two minutes. Until
  the daemon runs again, nothing is synced.
- **Collisions show on every entry involved.** Servers that turn out to share an IP address or an SSH host
  key with another entry now fail with "Multiple hosts with same IP address: ..." or "Multiple hosts with
  same host key: ...", naming the other entries, and this is shown on each of them, not only on the one that
  happened to connect last. Expect such servers to turn from "Synced successfully" to a sync failure after
  the upgrade. Each pair is either a duplicate entry to remove or decommission, or a real conflict to
  resolve.
- **The search for unmanaged keys runs as `keys-sync`**, no longer as `www-data`. Nothing needs to be done
  for the logs: the entrypoint hands `supervise_external_keys.log` to `keys-sync` at start.
- **Check the container output for `ska-entrypoint: WARNING` after the first start.** If your
  `docker-compose.yml` mounts the whole config directory and the private key is readable by `www-data` (for
  example mode 644), the web interface has had access to the sync key. Change the volumes to those of the
  current `docker-compose.yml.example`, see [Step 3](#step-3-sync-key-pair) and
  [The warning at start](#the-warning-at-start).
- **A private key on a writable mount is changed on the host.** If the config directory or the key file is
  mounted writable (not `:ro`) and the private key at `config/keys-sync` does not belong to the container's
  `keys-sync` user or has a mode that lets group or others read it, the entrypoint runs
  `chown keys-sync:keys-sync` and `chmod 600` on it at start and reports this as a `NOTICE` in the
  container output. A bind mount passes that on: the file on the host then belongs to the numeric UID and
  GID of `keys-sync` in the image, with mode 600. On a read-only mount nothing is changed. With the `*.host`
  mounts of the example the entrypoint only writes its own copy inside the container and never touches the
  file on the host, which is the better arrangement.

    This matters for a rollback. Image 1.6.0 ran the search for unmanaged keys as `www-data`, which cannot
    read a key of mode 600 that belongs to `keys-sync`. Before starting 1.6.0 again with a key that was
    changed this way, make it readable for `www-data` again, for example through its group. `www-data` has
    UID and GID 33 in Debian, on which the image is built:

    ```bash
    chgrp 33 data/ska/config/keys-sync
    chmod 640 data/ska/config/keys-sync
    ```

    The owner stays the UID of `keys-sync`, which the sync daemon of 1.6.0 needs. This is the state that
    the current image warns about or corrects, because it lets the web interface read the key; use it only
    for the rollback.
- **Check the size of the existing logs before upgrading.** 1.6.0 never rotated
  `data/ska/logs/ldap_update.log` and `supervise_external_keys.log`, and `ldap_update.log` can have grown to
  hundreds of MB. Rotation works by copying the file and then emptying it (`copytruncate`), so the first
  rotation needs room for a full copy before it is compressed. Look at the sizes, and archive or empty a
  huge file by hand first:

    ```bash
    ls -lh data/ska/logs/
    gzip -c data/ska/logs/ldap_update.log > ldap_update.log.old.gz   # optional: keep the old content
    truncate -s 0 data/ska/logs/ldap_update.log
    ```

- **Logs are rotated in the container now.** Files from before the upgrade that are larger than 50 MB are
  rotated on the first daily run (06:25 container time). If you rotate `data/ska/logs` on the host, remove
  that.
- **`ldap_update.log` is short now**: one line per run plus lines for changes and problems. See
  [Monitoring and logs](../operations/monitoring.md).
- **Session files live as long as `session_timeout`.** A `session.gc_maxlifetime` file mounted into the
  container for this purpose is no longer needed.

## Backups

Back up two things:

- **The database.** For example, from the host:

    ```bash
    docker compose exec -T ska-db sh -c 'exec mariadb-dump --single-transaction -uroot -p"$MARIADB_ROOT_PASSWORD" ska-db' > ska-db.sql
    ```

- **`data/ska/config/`**: `config.ini` and the sync key pair. Without the private key you would have to
  install a new public key on every target server.

`data/ska/logs/` is optional. `data/ska/db-data/` is the live MariaDB data directory; copy it only while
the database is stopped, or rely on the dump.

To restore, start `ska-db` with an empty data directory, load the dump with `mariadb`, put the config
directory back and start `ska-app`.
