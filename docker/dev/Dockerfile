# CI builds this on gaia-env:current / gaia-env:next to check the effective PHP config
ARG ENV_IMAGE=ghcr.io/projects4me/gaia-env:8.5.12-phalcon5.23.0
FROM ${ENV_IMAGE}

COPY ./ /var/www/html

# bcmath for the transform language's exact decimals (built into the env image from its next release)
RUN php -m | grep -qi '^bcmath$' || docker-php-ext-install bcmath
# pcntl so a worker handles SIGTERM (WorkerSignals): without it PHP runs as PID 1 with no handler, ignores the signal and
# is killed when the termination grace runs out, mid-job. STOPSIGNAL stays SIGWINCH (Apache's graceful stop) for the web
# pods; the worker gets SIGTERM from its preStop hook (helm/templates/worker.yaml) or stop_signal (docker-compose.yaml).
RUN php -m | grep -qi '^pcntl$' || docker-php-ext-install pcntl

# Deployed image only: OPcache on (built into PHP 8.5, so only enabled when not already loaded), Xdebug and xhprof not loaded (the env-dev base loads them)
RUN (php -m | grep -qi 'zend opcache' || docker-php-ext-enable opcache) \
    && rm -f /usr/local/etc/php/conf.d/*xdebug*.ini /usr/local/etc/php/conf.d/*xhprof*.ini
COPY ./docker/dev/opcache.ini /usr/local/etc/php/conf.d/zz-opcache.ini
COPY ./docker/php/conf.d/custom.ini /usr/local/etc/php/conf.d/zz-custom.ini
# display_errors Off and log_errors On, set explicitly so the base image cannot turn them on
COPY ./docker/php/conf.d/production.ini /usr/local/etc/php/conf.d/zzz-production.ini
# Access log without query strings: a webhook URL's query holds its secret (Integrations D-007)
COPY ./docker/apache/gaia-access-log.conf /etc/apache2/conf-available/gaia-access-log.conf
RUN a2enconf gaia-access-log

ENV HERMES_URL=http://hermes.projects4.me

# Set ownership and permissions for the web root directory
RUN chown -R www-data:www-data /var/www/html
RUN chmod -R 755 /var/www/html

# install dependencies
RUN composer install

# Make the start script executable
RUN chmod +x /var/www/html/docker/dev/start.sh

# Use the start script as the default command
CMD ["/bin/bash", "/var/www/html/docker/dev/start.sh"]