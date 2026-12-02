#!/bin/sh
# Container entrypoint for SKA.
#
# Bind-mounted volumes (see docker-compose.yml.example) replace the directories
# prepared in the Dockerfile, including their ownership. If the host directory
# is owned by root, a cron job running as www-data or keys-sync cannot open its
# log file and silently never runs, and the sync daemon (keys-sync) cannot write
# key files. Repair ownership on every start, check that the private sync key is
# readable by keys-sync only, then hand off to supervisord.
set -eu

APP_DIR=${APP_DIR:-/srv/keys}
LOG_DIR=/var/log/ska
LOCK_DIR=/run/ska
SYNC_DIR=/var/local/keys-sync
SYNC_KEY="$APP_DIR/config/keys-sync"

# Everything this script says goes to the container output (docker compose logs).
say() {
    printf 'ska-entrypoint: %s\n' "$*" >&2
}
warn() {
    say "WARNING: $1"
    shift
    for line in "$@"; do
        say "         $line"
    done
}
# can_read USER FILE: true if that user can read the file, whatever grants it
# (owner, group, mode, ACL).
can_read() {
    runuser -u "$1" -- test -r "$2"
}

# Logs written by the cron jobs in /etc/cron.d/ska. Each file belongs to the
# user its job runs as: ldap_update.php runs as www-data, and
# supervise_external_keys.php as keys-sync because it needs the sync key.
# A log owned by somebody else makes the job fail before it starts, without any
# message. The directory itself belongs to root, which is also what logrotate
# (/etc/logrotate.d/ska) wants; rotated files in it are left as they are.
mkdir -p "$LOG_DIR"
chown root:root "$LOG_DIR"
chmod 755 "$LOG_DIR"
# Up to 1.6.0 the directory belonged to www-data, which could have put a link
# there; root must not hand over whatever such a link points to.
for f in ldap_update.log supervise_external_keys.log; do
    if [ -L "$LOG_DIR/$f" ]; then rm -f "$LOG_DIR/$f"; fi
done
touch "$LOG_DIR/ldap_update.log" "$LOG_DIR/supervise_external_keys.log"
chown -h www-data:www-data "$LOG_DIR/ldap_update.log"
chown -h keys-sync:keys-sync "$LOG_DIR/supervise_external_keys.log"

# Lock files of the cron jobs, one per job and owned by the user of the job.
# Images up to 1.6.0 kept them in /tmp, where a lock file left by www-data
# cannot be opened by keys-sync; those are not used any more.
mkdir -p "$LOCK_DIR"
chown root:root "$LOCK_DIR"
chmod 755 "$LOCK_DIR"
touch "$LOCK_DIR/ldap_update.lock" "$LOCK_DIR/supervise_external_keys.lock"
chown www-data:www-data "$LOCK_DIR/ldap_update.lock"
chown keys-sync:keys-sync "$LOCK_DIR/supervise_external_keys.lock"
rm -f /tmp/ldap_update.lock /tmp/supervise_external_keys.lock

# Output directory of scripts/sync.php (run as keys-sync).
mkdir -p "$SYNC_DIR"
chown -R keys-sync:keys-sync "$SYNC_DIR"

# Optional: SSH key pair mounted read-only from the host as *.host, installed
# with the ownership/permissions the sync daemon needs. No-op if not mounted.
# This writes into config/, so it cannot work when the whole directory is
# mounted read-only. Say so and carry on: the web interface is still useful,
# and the check below reports whether a usable key is there at all.
install_if_present() {
    if [ -f "$1" ]; then
        if ! install -o keys-sync -g keys-sync -m "$3" "$1" "$2"; then
            warn "could not install $1 as $2." \
                "Mount config.ini and the two *.host files as single files (see docker-compose.yml.example)," \
                "not the whole config directory read-only."
        fi
    fi
}
install_if_present "$SYNC_KEY.host" "$SYNC_KEY" 600
install_if_present "$SYNC_KEY.pub.host" "$SYNC_KEY.pub" 644

# The private sync key lets its holder log in on every managed server and decide
# who has access there. Only keys-sync (sync daemon, external key scan) needs it.
# The web interface runs as www-data and must not be able to read it: a hole in
# the web application would otherwise hand out access to all servers.
check_sync_key() {
    if [ ! -f "$SYNC_KEY" ]; then
        warn "there is no private sync key at $SYNC_KEY." \
            "SKA cannot log in to any server until one is mounted (see docker-compose.yml.example)."
        return 0
    fi
    owner=$(stat -L -c %U "$SYNC_KEY")
    mode=$(stat -L -c %a "$SYNC_KEY")
    case "$mode" in
        *00) strict_mode=1 ;;
        *) strict_mode=0 ;;
    esac
    if [ "$owner" != keys-sync ] || [ "$strict_mode" = 0 ]; then
        # A key on a writable mount is put right here. On a read-only mount this
        # fails and nothing is changed; the warnings below then say what to do.
        if chown keys-sync:keys-sync "$SYNC_KEY" 2>/dev/null && chmod 600 "$SYNC_KEY" 2>/dev/null; then
            say "NOTICE: $SYNC_KEY was owned by $owner with mode $mode; changed to keys-sync:keys-sync (UID $(id -u keys-sync)), mode 600. On a bind mount the file on the host changes with it."
            owner=keys-sync
            mode=600
            strict_mode=1
        fi
    fi
    if can_read www-data "$SYNC_KEY" || [ "$strict_mode" = 0 ]; then
        warn "the private sync key $SYNC_KEY is readable by the web user (owner $owner, mode $mode)." \
            "Whoever breaks into the web interface can then log in on every managed server." \
            "It could not be corrected here because the file is mounted read-only." \
            "Supported ways to mount the key:" \
            "  - mount it as $SYNC_KEY.host (and the public key as $SYNC_KEY.pub.host); a copy that" \
            "    only keys-sync can read is installed at every start, or" \
            "  - mount it as $SYNC_KEY, owned on the host by UID $(id -u keys-sync) (keys-sync in this image), mode 600." \
            "In both cases mount the files one by one; a config directory mounted read-only cannot take the copy."
    fi
    if ! can_read keys-sync "$SYNC_KEY"; then
        warn "the private sync key $SYNC_KEY cannot be read by keys-sync (owner $owner, mode $mode)." \
            "Key distribution and the search for unmanaged keys will fail on every server." \
            "Mount the key as $SYNC_KEY.host, or give it to UID $(id -u keys-sync) on the host with mode 600."
    fi
}
check_sync_key

# Both the web interface (www-data) and the sync side (keys-sync) read config.ini.
for user in www-data keys-sync; do
    if [ -f "$APP_DIR/config/config.ini" ] && ! can_read "$user" "$APP_DIR/config/config.ini"; then
        warn "$APP_DIR/config/config.ini cannot be read by $user; SKA will not work for that user."
    fi
done

exec /usr/bin/supervisord -n -c /etc/supervisor/supervisord.conf
