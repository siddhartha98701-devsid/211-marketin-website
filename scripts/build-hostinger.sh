#!/usr/bin/env bash
# Build a plain static copy of the site for Hostinger (Apache/LiteSpeed + PHP).
# Output: hostinger-dist/  -> upload its CONTENTS into public_html.
set -euo pipefail
export SITE_URL="${SITE_URL:-https://211marketing.com}"
export BUSINESS_EMAIL="${BUSINESS_EMAIL:-contact@211marketing.com}"
npm run build
rm -rf hostinger-dist
cp -a dist hostinger-dist
# Cloudflare-only server files: not used on Hostinger and must not be public
rm -rf hostinger-dist/_worker.js hostinger-dist/_routes.json hostinger-dist/_headers hostinger-dist/_redirects hostinger-dist/screenshots
test -f hostinger-dist/index.html
test -f hostinger-dist/.htaccess
test -f hostinger-dist/api/free-nmc-check.php
echo "Hostinger build ready: hostinger-dist/ (SITE_URL=$SITE_URL)"
