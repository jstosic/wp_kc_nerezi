#!/bin/bash
# Phase 0 backup for the nerezi WordPress (asusP5B). Application-consistent DB dump +
# webroot tarball + crash-consistent mysql volume copy. Usage: ./backup-wordpress.sh <tag>
set -euo pipefail
TAG="${1:?usage: backup-wordpress.sh <tag> e.g. pre-modernization}"
DIR="$HOME/dockerapp/wordpress/Backup/$TAG"
mkdir -p "$DIR"

echo "[1/4] mysqldump (inside container, app-consistent)"
docker exec wordpress_mysql-server_1 sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines wordpress' \
  > "$DIR/db.sql" 2> "$DIR/mysqldump.stderr"
gzip -f "$DIR/db.sql"

echo "[2/4] webroot tarball (wp-content + core files)"
tar -C "$HOME/dockerapp/wordpress" -czf "$DIR/webroot.tar.gz" wordpress/

echo "[3/4] mysql data volume (crash-consistent safety copy)"
docker run --rm -v wordpress_mysql-data:/data:ro -v "$DIR":/backup alpine \
  tar -czf /backup/mysql-volume.tar.gz -C / data

echo "[4/4] integrity"
gzip -t "$DIR/db.sql.gz" && gzip -t "$DIR/webroot.tar.gz" && gzip -t "$DIR/mysql-volume.tar.gz"
sha256sum "$DIR"/*.gz | tee "$DIR/SHA256SUMS"
ls -la "$DIR"
echo "BACKUP OK -> $DIR"
