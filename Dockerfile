# Calight – gemeinsames Image für Entwicklung (calight:dev) und Produktion (calight:<Version>).
# Gebaut ausschließlich lokal auf OMV mit deploy/build-image.sh (kein Docker Hub, kein „latest“).
# Basisimages bewusst festgelegt (OPS-004); Aktualisierung = neuer Release mit geänderter Version hier.
ARG PHP_IMAGE=php:8.4.27-apache
ARG COMPOSER_IMAGE=composer:2.11

FROM ${COMPOSER_IMAGE} AS composer
FROM ${PHP_IMAGE}

RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev libsqlite3-dev libjpeg62-turbo-dev libpng-dev tzdata \
    && docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install mbstring pdo_sqlite gd opcache \
    && a2enmod headers rewrite \
    && rm -rf /var/lib/apt/lists/*

ENV TZ=Europe/Berlin
COPY docker/php-calight.ini /usr/local/etc/php/conf.d/zz-calight.ini

ENV APACHE_DOCUMENT_ROOT=/var/www/app/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf
COPY docker/apache-calight.conf /etc/apache2/conf-available/calight.conf
RUN a2enconf calight

COPY docker/entrypoint.sh /usr/local/bin/calight-entrypoint
RUN chmod 0755 /usr/local/bin/calight-entrypoint

WORKDIR /var/www/app
COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY app/composer.json app/composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --classmap-authoritative
COPY app/ ./
RUN mkdir -p /var/www/data/database /var/www/data/offers /var/www/data/documents /var/www/data/backups /var/www/data/sessions \
    && chown -R www-data:www-data /var/www/data /var/www/app/var \
    && chmod 700 /var/www/data/backups /var/www/data/sessions

# Programmversion und Herkunft (Gesamtsicherung, Anzeige, docker image inspect). Gesetzt von deploy/build-image.sh.
ARG APP_VERSION=""
ARG APP_REVISION=""
ARG APP_CREATED=""
ENV APP_VERSION=${APP_VERSION}
LABEL org.opencontainers.image.title="Calight" \
      org.opencontainers.image.version="${APP_VERSION}" \
      org.opencontainers.image.revision="${APP_REVISION}" \
      org.opencontainers.image.created="${APP_CREATED}"

# Als www-data über HTTP: legt nie root-eigene SQLite-Nebendateien (-wal/-shm) an.
HEALTHCHECK --interval=60s --timeout=10s --start-period=30s --retries=3 \
    CMD curl -fsS -o /dev/null http://127.0.0.1/health || exit 1

EXPOSE 80
ENTRYPOINT ["calight-entrypoint"]
CMD ["apache2-foreground"]
