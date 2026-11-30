#!/usr/bin/env bash
# Loads and approves the mock demo data in mock/ (local only; see mock/README.md).
# Run from ccr-d11/:  ./scripts/load-mock.sh
set -euo pipefail
cd "$(dirname "$0")/.."

ddev snapshot --name "pre-mock-$(date +%Y%m%d-%H%M)"
ddev exec "CCR_SEED_PATH=/var/www/html/mock drush ccr:seed"
ddev drush php:script scripts/approve-local.php
