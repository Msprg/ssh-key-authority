# syntax=docker/dockerfile:1.6

FROM debian:12-slim

ARG DEBIAN_FRONTEND=noninteractive
ENV APP_DIR=/srv/keys     COMPOSER_ALLOW_SUPERUSER=1

RUN apt-get update && apt-get install -y --no-install-recommends \
    nginx php-fpm php-cli php-mysql php-ldap php-mbstring php-gmp php-xml php-zip php-curl php-gd php-intl php-bcmath php-ssh2 \
    composer cron logrotate supervisor tini ca-certificates curl openssh-client \
    && rm -rf /var/lib/apt/lists/*

# Each cron job in /etc/cron.d/ska needs a log file and a lock file owned by the user it runs as:
# ldap_update.php runs as www-data, supervise_external_keys.php as keys-sync (it uses the private sync
# key, which the web user must not be able to read). The entrypoint repeats this at every start, because
# /var/log/ska is usually a bind mount.
RUN useradd --system --home /var/lib/keys-sync --shell /usr/sbin/nologin keys-sync && \
    mkdir -p /var/lib/keys-sync /var/log/ska /run/ska /var/local/keys-sync /var/log/supervisor && \
    chown -R keys-sync:keys-sync /var/lib/keys-sync /var/local/keys-sync && \
    touch /var/log/ska/ldap_update.log /var/log/ska/supervise_external_keys.log \
          /run/ska/ldap_update.lock /run/ska/supervise_external_keys.lock && \
    chown www-data:www-data /var/log/ska/ldap_update.log /run/ska/ldap_update.lock && \
    chown keys-sync:keys-sync /var/log/ska/supervise_external_keys.log /run/ska/supervise_external_keys.lock

WORKDIR ${APP_DIR}
COPY . ${APP_DIR}

RUN cp -r ${APP_DIR}/etc / && rm -rf ${APP_DIR}/etc

RUN composer install --no-dev --prefer-dist --optimize-autoloader

# Version shown in the web UI footer. CI passes the git tag/describe output;
# local builds get "dev" unless SKA_VERSION is given (see docker-compose.yml.example).
ARG SKA_VERSION=dev
RUN printf '%s\n' "${SKA_VERSION}" > ${APP_DIR}/VERSION && rm -rf ${APP_DIR}/.git

# Sessions of the web interface get a directory of their own (last two lines). Debian's cleanup job
# (/usr/lib/php/sessionclean, run by cron every 30 minutes) empties the save path named in php.ini
# by the lifetime in php.ini (24 minutes) and does not look at pool settings, so it leaves this
# directory alone. How long a session file is kept is then decided by core.php alone, from
# [security] session_timeout in config.ini.
RUN set -eux; \
    PHP_VERSION="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"; \
    FPM_DIR="/etc/php/${PHP_VERSION}/fpm"; \
    sed -ri 's|^listen = .+|listen = 9000|' "${FPM_DIR}/pool.d/www.conf"; \
    sed -ri 's|^;*daemonize = yes|daemonize = no|' "${FPM_DIR}/php-fpm.conf"; \
    sed -ri 's|^;*clear_env = .+|clear_env = no|' "${FPM_DIR}/pool.d/www.conf"; \
    sed -ri 's|^;*catch_workers_output = .*|catch_workers_output = yes|' "${FPM_DIR}/pool.d/www.conf"; \
    mkdir -p /run/php /var/lib/php/sessions; \
    ln -sf "/usr/sbin/php-fpm${PHP_VERSION}" /usr/sbin/php-fpm; \
    chown www-data:www-data /run/php /var/lib/php/sessions; \
    chmod 1733 /var/lib/php/sessions; \
    install -d -o www-data -g www-data -m 0700 /var/lib/ska/sessions; \
    printf '%s\n' 'php_value[session.save_path] = /var/lib/ska/sessions' >> "${FPM_DIR}/pool.d/www.conf"

# cron and logrotate ignore configuration files that others than root can write to
RUN chown root:root /etc/cron.d/ska /etc/logrotate.d/ska && \
    chmod 0644 /etc/cron.d/ska /etc/logrotate.d/ska && \
    install -m 0755 ${APP_DIR}/scripts/docker-entrypoint.sh /usr/local/bin/ska-entrypoint

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 CMD curl -fsS -o /dev/null http://127.0.0.1:8080/style.css || exit 1

ENTRYPOINT ["/usr/bin/tini", "--"]
CMD ["/usr/local/bin/ska-entrypoint"]
