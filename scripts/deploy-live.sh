#!/bin/bash
# Deploys the application code to the LIVE site (edu.besedi.mk).
# Run only after the demo site has been deployed and verified:
#   bash ~/repositories/StudentHub/scripts/deploy-live.sh
set -e

REPO=/home/besekgei/repositories/StudentHub
LIVE=/home/besekgei/edu.besedi.mk

# Same protections as the demo deployment:
# never touches .env, config/database.php, uploads/storage, vendor,
# the frontend build, or runtime caches. Never deletes existing files.
/bin/rsync -rt \
  --exclude=.git \
  --exclude=.github \
  --exclude=.cpanel.yml \
  --exclude=scripts \
  --exclude=.env \
  --exclude=config/database.php \
  --exclude=public/storage \
  --exclude=public/build \
  --exclude=storage \
  --exclude=bootstrap/cache \
  --exclude=vendor \
  --exclude=node_modules \
  --exclude=tests \
  "$REPO"/ "$LIVE"/

# Refresh caches so the new code is active.
php "$LIVE"/artisan config:clear
php "$LIVE"/artisan route:clear
php "$LIVE"/artisan view:clear

echo ""
echo "Live site updated successfully."
