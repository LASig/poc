#!/usr/bin/env bash
#
# Rebuild the proof-of-concept site from this repository.
#
# WARNING: this ERASES the site's database and reinstalls it from config/sync.
# Run it only on the test site, as the site's own account (not root), from
# anywhere inside the repository:
#
#   scripts/build.sh            # reinstall and load the sample events
#   scripts/build.sh --no-ai    # same, without calling the AI
#
# Not in Git, so set up once by hand: web/sites/default/settings.php and the
# AI key file that config/sync points to.

set -euo pipefail
cd "$(git rev-parse --show-toplevel)"

NO_AI=""
[ "${1:-}" = "--no-ai" ] && NO_AI="--no-generate"

if ! ls config/sync/*.yml >/dev/null 2>&1; then
  echo "config/sync is empty. Export the site's configuration first: vendor/bin/drush config:export" >&2
  exit 1
fi

read -r -p "This erases the site's database and reinstalls it. Type YES to continue: " answer
[ "$answer" = "YES" ] || { echo "Stopped."; exit 1; }

composer install --no-interaction
vendor/bin/drush site:install --existing-config -y
# Harmless if config/sync already includes the module.
vendor/bin/drush pm:install lasig_event -y
vendor/bin/drush cache:rebuild
vendor/bin/drush lasig-event:load-samples scripts/sample-events.json $NO_AI

echo "Done. Set an admin password with: vendor/bin/drush user:password admin 'NEW-PASSWORD'"
