# syntax=docker/dockerfile:1

# ---- Autoload do Composer (sem dependências de produção externas) ----------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json ./
COPY src ./src
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction

# ---- Imagem final: PHP 8.3 + Apache ---------------------------------------
FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql opcache \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers deflate expires

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/ports.conf /etc/apache2/ports.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/entrypoint.sh /usr/local/bin/entrypoint

WORKDIR /var/www/html
COPY --from=vendor /app/vendor ./vendor
COPY bin ./bin
COPY database ./database
COPY public ./public
COPY src ./src
COPY templates ./templates
COPY composer.json ./

RUN chmod +x /usr/local/bin/entrypoint bin/console \
    && sed -ri 's/^ServerTokens .*/ServerTokens Prod/; s/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf

# TRUST_PROXY fica desligado por padrão: ligue só atrás de um proxy confiável (no Render: TRUST_PROXY=true).
ENV APP_ENV=production \
    TRUST_PROXY=false \
    PORT=10000

EXPOSE 10000

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:" . getenv("PORT") . "/health") === false ? 1 : 0);'

ENTRYPOINT ["entrypoint"]
CMD ["apache2-foreground"]
