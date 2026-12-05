# --- Stage 1: build frontend assets con Vite ---
FROM node:20-alpine AS node-builder
WORKDIR /app
COPY package*.json ./
RUN npm install
COPY vite.config.js ./
COPY resources/ ./resources/
COPY public/ ./public/
RUN npm run build

# --- Stage 2: dipendenze PHP con Composer ---
# Si usa la stessa immagine php:8.2-fpm-alpine dello stage finale (non
# l'immagine standalone "composer:2", che porta con sé un PHP proprio e può
# cambiarne la versione senza preavviso, causando incompatibilità col
# composer.lock del progetto). Composer viene copiato come binario.
FROM php:8.2-fpm-alpine AS composer-builder
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
# phpoffice/phpspreadsheet (import calendario) richiede ext-gd ed ext-zip anche in fase di install
RUN apk add --no-cache libpng-dev libzip-dev \
    && docker-php-ext-install gd zip
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist
COPY . .
# storage/ runtime è escluso da .dockerignore (permessi 0700 dei file scritti dal container): le cartelle
# vanno ricreate, altrimenti `artisan package:discover` (post-autoload-dump) fallisce con
# "Please provide a valid cache path" perché storage/framework/views non esiste.
RUN mkdir -p storage/app/private storage/app/public storage/logs \
        storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache
RUN composer dump-autoload --optimize --no-dev

# --- Stage 3: icone del sito (favicon, apple-touch, manifest) ---
# Genera tutte le varianti a partire da public/icon.svg (script in
# docker/icons/generate-icons.sh). Copia solo SVG, script e .env-overrides (per la
# versione negli URL del manifest), quindi le icone vengono rigenerate solo quando
# uno dei tre cambia (cioè anche a ogni release).
FROM debian:bookworm-slim AS icon-builder
RUN apt-get update \
    && apt-get install -y --no-install-recommends librsvg2-bin imagemagick \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /work
COPY docker/icons/generate-icons.sh /usr/local/bin/generate-icons.sh
COPY public/icon.svg /work/icon.svg
COPY .env-overrides /work/.env-overrides
RUN sed -i 's/\r$//' /usr/local/bin/generate-icons.sh /work/.env-overrides \
    && . /work/.env-overrides \
    && ICON_VERSION="$APP_VERSION" sh /usr/local/bin/generate-icons.sh /work/icon.svg /out/icons

# --- Stage 4: immagine finale PHP-FPM ---
FROM php:8.2-fpm-alpine

RUN apk add --no-cache \
    libpng-dev libzip-dev libxml2-dev oniguruma-dev supervisor \
    && docker-php-ext-install pdo_mysql mbstring bcmath xml gd zip

WORKDIR /var/www/html

COPY --from=composer-builder /app /var/www/html
# Copia "sorgente" immutabile, usata dall'entrypoint per rinfrescare
# public/build ad ogni avvio (necessario perché in dev quel path è
# coperto da un bind mount che nasconde il contenuto dell'immagine)
COPY --from=node-builder /app/public/build /opt/build-assets
COPY --from=node-builder /app/public/build /var/www/html/public/build
# Icone generate dallo stage icon-builder: stesso percorso di consegna degli asset
# Vite (public/build/icons, servite da nginx su /build/icons/*), quindi l'entrypoint
# le rinfresca insieme a loro
COPY --from=icon-builder /out/icons /opt/build-assets/icons
COPY --from=icon-builder /out/icons /var/www/html/public/build/icons

RUN chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["entrypoint.sh"]
EXPOSE 9000
CMD ["php-fpm"]
