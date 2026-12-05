#!/usr/bin/env bash
# Sao lưu thư mục ảnh tải lên (storage/app/public: ảnh tin tức, slide trang chủ, ảnh bằng chứng phiếu báo lỗi).
#   Cron: 30 1 * * *  /var/www/greenlife/deploy/backup-files.sh >> /var/log/greenlife-backup.log 2>&1
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/greenlife}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/greenlife}"
KEEP_DAYS="${KEEP_DAYS:-14}"
SRC_DIR="$APP_DIR/storage/app/public"

mkdir -p "$BACKUP_DIR" "$SRC_DIR"
chmod 700 "$BACKUP_DIR"
FILE="$BACKUP_DIR/files-$(date +%Y%m%d-%H%M%S).tar.gz"

tar -czf "$FILE.part" -C "$APP_DIR/storage/app" public
mv "$FILE.part" "$FILE"

gzip -t "$FILE"
find "$BACKUP_DIR" -name 'files-*.tar.gz' -mtime +"$KEEP_DAYS" -delete
echo "$(date '+%F %T') OK $FILE ($(du -h "$FILE" | cut -f1))"

