FROM thecodingmachine/php:8.4-v5-cli AS base

ENV PHP_EXTENSION_PDO_PGSQL=1 \
    PHP_EXTENSION_INTL=1 \
    PHP_EXTENSION_AMQP=0 \
    PHP_EXTENSION_PCOV=0

RUN sudo phpenmod -v 8.4 -s cli pdo_pgsql intl
WORKDIR /var/www/html

FROM base AS dev
ENV PHP_EXTENSION_PCOV=1
RUN sudo phpenmod -v 8.4 -s cli pcov

FROM dev AS test
COPY --chown=docker:docker composer.json composer.lock ./
RUN --mount=type=cache,target=/home/docker/.composer/cache,uid=1000,gid=1000 \
    composer install --no-interaction --prefer-dist --no-progress
COPY --chown=docker:docker . .
CMD ["composer", "test:all"]

FROM base AS prod
COPY --chown=docker:docker composer.json composer.lock ./
RUN --mount=type=cache,target=/home/docker/.composer/cache,uid=1000,gid=1000 \
    composer install --no-dev --no-interaction --prefer-dist --no-progress
COPY --chown=docker:docker bin/ bin/
COPY --chown=docker:docker config/ config/
COPY --chown=docker:docker migrations/ migrations/
COPY --chown=docker:docker src/ src/
COPY --chown=docker:docker translations/ translations/
