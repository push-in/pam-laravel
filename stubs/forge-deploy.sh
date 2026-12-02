#!/usr/bin/env bash
set -euo pipefail

$CREATE_RELEASE()
cd "$FORGE_RELEASE_DIRECTORY"

pam composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
pam artisan optimize
pam artisan pam:check-production
pam artisan migrate --force --no-interaction

$ACTIVATE_RELEASE()
$RESTART_QUEUES()

cd "$FORGE_SITE_PATH"
# Zero-downtime reload of the running `pam start` cluster (SIGHUP to its master).
pam artisan pam:reload
