FROM ghcr.io/projects4me/gaia-env:8.5.12-phalcon5.23.0

COPY ./ /var/www/html

# bcmath for the transform language's exact decimals (built into the env image from its next release)
RUN php -m | grep -qi '^bcmath$' || docker-php-ext-install bcmath
# pcntl so a worker handles SIGTERM (WorkerSignals) and stops gracefully
RUN php -m | grep -qi '^pcntl$' || docker-php-ext-install pcntl
COPY ./docker/php/conf.d/custom.ini /usr/local/etc/php/conf.d/zz-custom.ini
# Access log without query strings: a webhook URL's query holds its secret (Integrations D-007)
COPY ./docker/apache/gaia-access-log.conf /etc/apache2/conf-available/gaia-access-log.conf
RUN a2enconf gaia-access-log

# Set ownership and permissions for the web root directory
RUN chown -R www-data:www-data /var/www/html
RUN chmod -R 755 /var/www/html

# install dependencies
RUN composer install