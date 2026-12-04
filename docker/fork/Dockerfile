# Image of the fork (Plan column).
#
# The runtime (FrankenPHP, PHP extensions, entrypoint) is taken unchanged from a pinned official solidtime image,
# only the application code is replaced. Pinning the base means the runtime does not change under us:
# to move to a newer solidtime, merge the upstream tag and raise BASE_IMAGE to the same version.
#
# Build with docker/fork/build.sh, which prepares the build context (production vendor + compiled assets).
ARG BASE_IMAGE=solidtime/solidtime:0.23.0
FROM ${BASE_IMAGE}

LABEL org.opencontainers.image.title="solidtime (Plan column fork)"
LABEL org.opencontainers.image.source="https://github.com/Plinsboorg/solidtime"
LABEL org.opencontainers.image.licenses="AGPL-3.0"

USER root

# Replace the application of the base image
RUN find /var/www/html -mindepth 1 -maxdepth 1 -exec rm -rf {} +

COPY --chown=1000:1000 . /var/www/html

RUN mkdir -p \
    storage/framework/sessions storage/framework/views storage/framework/cache storage/framework/testing \
    storage/logs \
    bootstrap/cache \
    && composer dump-autoload --optimize --apcu --no-dev \
    && chown -R 1000:1000 /var/www/html

USER laravel
