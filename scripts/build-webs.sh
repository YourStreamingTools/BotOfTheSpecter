#!/usr/bin/env bash
# Rebuild the React dashboard and admin webs: bash /var/www/scripts/build-webs.sh
set -euo pipefail

cd "$(dirname "$(readlink -f "$0")")/../dashboard-ui"

# First run on a server has no packages installed yet
[ -d node_modules ] || npm ci

echo "==> Building dashboard (beta-dashboard)"
npm run build

echo "==> Building admin panel (beta-admin)"
npm run build:admin

echo "==> Done"
