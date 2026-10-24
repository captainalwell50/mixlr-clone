#!/usr/bin/env bash
# Generic sync helper — requires explicit target host and remote path.
# For canonical SoundMix production deployment, use: ./deploy/hostgator/deploy.sh
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

if [ -z "${DEPLOY_HOST:-}" ]; then
  echo "ERROR: DEPLOY_HOST is required. Accidental deployment to stale default hosts is disabled." >&2
  echo "" >&2
  echo "To deploy to SoundMix production, use the canonical HostGator deploy script:" >&2
  echo "  ./deploy/hostgator/deploy.sh" >&2
  echo "" >&2
  echo "Or provide an explicit target:" >&2
  echo "  DEPLOY_HOST=<user@host> DEPLOY_PATH=<path> ./deploy/sync-app.sh" >&2
  exit 1
fi

if [ -z "${DEPLOY_PATH:-}" ]; then
  echo "ERROR: DEPLOY_PATH is required." >&2
  echo "Example: DEPLOY_HOST=root@50.6.201.98 DEPLOY_PATH=/var/www/app ./deploy/sync-app.sh" >&2
  exit 1
fi

HOST="${DEPLOY_HOST}"
REMOTE="${DEPLOY_PATH}"
DEPLOY_USER="${DEPLOY_USER:-www-data}"
DEPLOY_GROUP="${DEPLOY_GROUP:-www-data}"

echo "=========================================="
echo "DEPLOY TARGET:"
echo "host: $HOST"
echo "path: $REMOTE"
echo "=========================================="

rsync -az \
  --exclude-from="$ROOT/deploy/rsync-excludes.txt" \
  "$ROOT/" \
  "$HOST:$REMOTE/"

ssh "$HOST" "cd $REMOTE && \
  sudo chown -R ${DEPLOY_USER}:${DEPLOY_GROUP} database storage bootstrap/cache && \
  sudo find storage bootstrap/cache -type d -exec chmod 2775 {} + && \
  sudo find storage bootstrap/cache -type f -exec chmod 664 {} + && \
  sudo chmod 2775 database && \
  sudo chmod 664 database/database.sqlite 2>/dev/null || true && \
  (test -L public/storage || php artisan storage:link) && \
  php artisan migrate --force && \
  php artisan view:clear && \
  php artisan route:clear && \
  php artisan config:clear && \
  php artisan cache:clear"

echo "Deployed to $HOST:$REMOTE (database + storage preserved)."
