#!/usr/bin/env bash
# Builds a fresh website CMS: install minimal -> content model -> export.
# Destroys the local database. Run from site-cms/:  ./scripts/rebuild.sh
#
# SITE_PUBLISHER_PASS sets the publisher account's password (default for the
# local demo: demo-publisher). It is never stored in the repository.
set -euo pipefail
cd "$(dirname "$0")/.."

ddev start
ddev composer install --no-interaction
SETTINGS=web/sites/default/settings.php
grep -q "config_sync_directory'] = '../config/sync'" "$SETTINGS" ||
  printf "\n\$settings['config_sync_directory'] = '../config/sync';\n" >> "$SETTINGS"
# Local demo look: names the website CMS in every browser tab, so it is not
# confused with the CCR (whose admin is dark) on a shared screen.
grep -q "LOCAL DEMO LOOK" "$SETTINGS" || cat >> "$SETTINGS" <<'PHP'

// LOCAL DEMO LOOK: a config override only; nothing here is exported.
$config['system.site']['name'] = 'WEBSITE CMS · published pages';
PHP
ddev drush site:install minimal --account-name=admin --account-pass="${SITE_ADMIN_PASS:-admin}" --site-name="Radiant website CMS" -y
ddev exec "SITE_PUBLISHER_PASS='${SITE_PUBLISHER_PASS:-demo-publisher}' drush php:script scripts/build-model.php"
ddev drush config:export -y
ddev drush cache:rebuild
