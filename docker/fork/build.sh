#!/usr/bin/env bash
# Builds the image of the fork from the committed state of the current branch.
#
#   docker/fork/build.sh [image tag]            (default tag: solidtime-plan:<version>-<commit>)
#
# Needs only docker. PHP and Node run in containers; nothing is installed on the host.
# What it does (the same steps as the upstream release workflow, minus the runtime build):
#   1. exports HEAD into a clean build directory (uncommitted changes are NOT part of the image)
#   2. installs the production composer dependencies
#   3. compiles the frontend assets
#   4. builds docker/fork/Dockerfile on top of the pinned official image
set -euo pipefail

REPO_ROOT="$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"
BASE_IMAGE="${BASE_IMAGE:-solidtime/solidtime:0.23.0}"
NODE_IMAGE="${NODE_IMAGE:-node:26.3.0}"
BUILD_DIR="${BUILD_DIR:-$REPO_ROOT/.fork-build}"
CACHE_DIR="${CACHE_DIR:-$HOME/.cache/solidtime-fork-build}"

COMMIT="$(git -C "$REPO_ROOT" rev-parse --short=8 HEAD)"
BASE_VERSION="$(git -C "$REPO_ROOT" describe --tags --abbrev=0 --match 'v[0-9]*' 2>/dev/null | sed 's/^v//' || true)"
BASE_VERSION="${BASE_VERSION:-0.0.0}"
VERSION="${BASE_VERSION}-plan"
TAG="${1:-solidtime-plan:${VERSION}-${COMMIT}}"

if [ -n "$(git -C "$REPO_ROOT" status --porcelain --untracked-files=no)" ]; then
    echo "note: uncommitted changes are not part of the image (the build uses HEAD = $COMMIT)" >&2
fi

echo "==> exporting $COMMIT to $BUILD_DIR"
rm -rf "$BUILD_DIR"
mkdir -p "$BUILD_DIR" "$CACHE_DIR/composer" "$CACHE_DIR/npm"
git -C "$REPO_ROOT" archive HEAD | tar -x -C "$BUILD_DIR"

cd "$BUILD_DIR"
cp .env.production .env
rm -f .env.production .env.ci .env.example
sed -i "s/^APP_VERSION=.*/APP_VERSION=${VERSION}/; s/^APP_BUILD=.*/APP_BUILD=${COMMIT}/" .env

echo "==> composer install (production)"
docker run --rm -u "$(id -u):$(id -g)" \
    -v "$BUILD_DIR":/var/www/html -v "$CACHE_DIR/composer":/tmp/composer \
    -e COMPOSER_HOME=/tmp/composer -e HOME=/tmp -w /var/www/html \
    --entrypoint composer "$BASE_IMAGE" \
    install --no-dev --no-ansi --no-interaction --no-progress --prefer-dist --classmap-authoritative

echo "==> npm ci + build"
docker run --rm -u "$(id -u):$(id -g)" \
    -v "$BUILD_DIR":/app -v "$CACHE_DIR/npm":/tmp/npm \
    -e npm_config_cache=/tmp/npm -e HOME=/tmp -w /app \
    "$NODE_IMAGE" sh -c 'npm ci --no-audit --no-fund && npm run build'
rm -rf node_modules

echo "==> docker build $TAG"
# The upstream .dockerignore drops everything the runtime does not need (tests, docs, build configs)
docker build --build-arg BASE_IMAGE="$BASE_IMAGE" -f docker/fork/Dockerfile -t "$TAG" .

cd "$REPO_ROOT"
rm -rf "$BUILD_DIR"
echo "==> built $TAG (version $VERSION, build $COMMIT)"
