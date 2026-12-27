# syntax=docker/dockerfile:1.7
ARG COMPOSER_IMAGE=docker.io/library/composer:2@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0
ARG PHP_IMAGE=docker.io/library/php:8.5-cli-trixie@sha256:50956f094e90a716d43bea28087d447555ad80510e386ab8c9c10d8c70d781a9

FROM ${COMPOSER_IMAGE} AS composer
FROM ${PHP_IMAGE}

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN export DEBIAN_FRONTEND=noninteractive \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        bash ca-certificates curl git jq procps python3 python3-jsonschema \
        sqlite3 unzip zip libicu-dev libzip-dev libsqlite3-dev libonig-dev libxml2-dev \
    && docker-php-ext-install -j"$(nproc)" intl mbstring pdo_sqlite zip \
    && apt-get purge -y --auto-remove libicu-dev libzip-dev libsqlite3-dev libonig-dev libxml2-dev \
    && apt-get install -y --no-install-recommends libicu76 libzip5 libsqlite3-0 libonig5 libxml2 \
    && rm -rf /var/lib/apt/lists/*

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    XDG_CACHE_HOME=/tmp/symantics-cache

WORKDIR /workspace
CMD ["bash"]
