#!/usr/bin/env bash
# Loads and approves the radiant.digital home page content in homepage/
# (local only; see homepage/README.md). Run after ./scripts/load-mock.sh if
# the mock deck data is wanted too: both write the shared records, and the
# one that runs last wins.
# Run from ccr-d11/:  ./scripts/load-homepage.sh
set -euo pipefail
cd "$(dirname "$0")/.."

ddev snapshot --name "pre-homepage-$(date +%Y%m%d-%H%M)"
ddev exec "CCR_SEED_PATH=/var/www/html/homepage drush ccr:seed"
ddev exec "CCR_APPROVE_PATH=/var/www/html/homepage \
  CCR_APPROVE_LOG='LOCAL DEMO: approved by scripts/approve-local.php for the 1 Dec 2026 demo, from the design preview (homepage/README.md). Not an owner approval.' \
  CCR_APPROVE_CONFIDENCE=self_reported \
  CCR_APPROVE_LOGO_LABEL='PLACEHOLDER LOGO' \
  drush php:script scripts/approve-local.php"
