#!/bin/sh
set -e
# Render mounts persistent disks as root: make the upload dir writable for Apache (www-data).
mkdir -p "${UPLOAD_DIR:-/var/data/uploads}"
chown -R www-data:www-data "${UPLOAD_DIR:-/var/data/uploads}" 2>/dev/null || true
# Create database/tables at boot when possible (also happens lazily on the first request).
su -s /bin/sh www-data -c "php /var/www/html/api.php migrate" || echo "migrate skipped (database not reachable yet)"
exec "$@"
