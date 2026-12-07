#!/usr/bin/env bash
# Builds a fresh CCR from Composer plus the ccr_model recipe (spec 18, 20):
#   install minimal -> apply recipe -> OAuth keys and clients -> seed -> readiness.
# Destroys the local database. Run from ccr-d11/:  ./scripts/rebuild.sh
set -euo pipefail
cd "$(dirname "$0")/.."

ddev composer install --no-interaction
# Config sync lives in ccr-d11/config/sync (spec 18). settings.php is
# site-specific and not committed, so set it here; this line runs after the
# DDEV include and wins over its default.
SETTINGS=web/sites/default/settings.php
grep -q "config_sync_directory'] = '../config/sync'" "$SETTINGS" ||
  printf "\n\$settings['config_sync_directory'] = '../config/sync';\n" >> "$SETTINGS"
# Local demo look: the CCR's admin is dark and names itself in every tab, so
# it is not confused with the website CMS on a shared screen (overrides only).
grep -q "LOCAL DEMO LOOK" "$SETTINGS" || cat >> "$SETTINGS" <<'PHP'

// LOCAL DEMO LOOK: config overrides only; nothing here is exported.
$config['system.site']['name'] = 'CCR · facts and rules';
$config['gin.settings']['enable_darkmode'] = '1';
$config['gin.settings']['preset_accent_color'] = 'green';
PHP
ddev drush site:install minimal --account-name=admin --account-pass="${CCR_ADMIN_PASS:-admin}" --site-name="Radiant CCR" -y
ddev drush recipe ../recipes/ccr_model
mkdir -p keys
ddev drush simple-oauth:generate-keys /var/www/html/keys
ddev exec chmod 600 /var/www/html/keys/private.key
ddev drush cset simple_oauth.settings public_key /var/www/html/keys/public.key -y
ddev drush cset simple_oauth.settings private_key /var/www/html/keys/private.key -y
ddev drush ccr:oauth-clients
ddev drush ccr:seed
ddev drush ccr:readiness
# Snapshot of the built site's configuration for config-based deploys. It is
# generated output: change model/*.yml, never config/sync by hand.
ddev drush config:export -y
