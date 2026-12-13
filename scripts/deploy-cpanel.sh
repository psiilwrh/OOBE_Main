#!/bin/bash
# Copy the public website files from this repository into a cPanel web folder.
#   bash scripts/deploy-cpanel.sh /home/<user>/public_html
# Used by .cpanel.yml (cPanel > Git Version Control > Deploy) and to build the upload zip.
# Only website files are copied: no README, scripts, Vercel files or config samples.
# cPanel's own PHP version block in the existing .htaccess is kept.
set -euo pipefail
SRC="$(cd "$(dirname "$0")/.." && pwd)"
DEST="${1:?usage: deploy-cpanel.sh <public_html folder>}"

# Safety: never write over another website. The target must be empty, or already hold oobe.ca.
if [ -e "$DEST/wp-config.php" ] || [ -d "$DEST/wp-content" ]; then
  echo "REFUSED: $DEST holds a WordPress site, not oobe.ca. Check the document root of oobe.ca in cPanel > Domains." >&2
  exit 1
fi
for idx in "$DEST/index.php" "$DEST/index.html" "$DEST/index.htm"; do
  if [ -f "$idx" ] && ! grep -q "Out of Box Experience" "$idx"; then
    echo "REFUSED: $idx belongs to another website. Check the document root of oobe.ca in cPanel > Domains." >&2
    exit 1
  fi
done

mkdir -p "$DEST/api" "$DEST/images" "$DEST/.well-known"

# keep the "php -- BEGIN cPanel-generated handler" block that MultiPHP Manager writes
HANDLER=""
if [ -f "$DEST/.htaccess" ]; then
  HANDLER="$(sed -n '/# php -- BEGIN cPanel-generated handler/,/# php -- END cPanel-generated handler/p' "$DEST/.htaccess")"
fi

cd "$SRC"
cp -f ./*.html styles.css site.js robots.txt sitemap.xml llms.txt site.webmanifest \
      favicon.ico favicon.svg apple-touch-icon.png logo.svg "$DEST/"
cp -f images/* "$DEST/images/"
cp -f .well-known/security.txt "$DEST/.well-known/"
cp -f api/contact.php "$DEST/api/"

cp -f .htaccess "$DEST/.htaccess"
if [ -n "$HANDLER" ]; then
  printf '\n%s\n' "$HANDLER" >> "$DEST/.htaccess"
fi

# permissions only on what this script copied, never on cPanel's own folders (cgi-bin, AutoSSL)
chmod 755 "$DEST/api" "$DEST/images" "$DEST/.well-known" 2>/dev/null || true
( cd "$SRC" && for f in ./*.html styles.css site.js robots.txt sitemap.xml llms.txt site.webmanifest \
    favicon.ico favicon.svg apple-touch-icon.png logo.svg .htaccess api/contact.php .well-known/security.txt images/*; do
    chmod 644 "$DEST/$f" 2>/dev/null || true
  done )
echo "Deployed oobe.ca to $DEST at $(date -u '+%Y-%m-%d %H:%M UTC') from commit $(git -C "$SRC" rev-parse --short HEAD 2>/dev/null || echo unknown)"
