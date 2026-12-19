#!/usr/bin/env bash
#
# نسخةٌ احتياطيّةٌ خارجَ الخادم: مُشفَّرةٌ هنا، ثمّ إلى حاويةِ Cloudflare R2 منفصلة.
#
#   bash scripts/offsite-backup.sh setup           # مرّةً واحدة، من طرفيّةِ صاحبِ الخادم
#   bash scripts/offsite-backup.sh push  <stamp>   # يناديه backup.sh كلَّ ليلة
#   bash scripts/offsite-backup.sh drill [stamp]   # تجربةُ استعادةٍ كاملةٌ من R2، لا تمسُّ الإنتاج
#
# ⚠️ المفاتيحُ في `docker/.backup.env` لا في `docker/.env`: الثاني `env_file` لحاوياتِ
# التطبيق، فمن يخترقُ التطبيقَ كانَ سيأخذُ مفتاحَ النسخِ معَه. وتغييرُه يُعيدُ إنشاءَها.
#
# ⚠️ الأرشيفُ يحملُ `docker/.env` أيضاً: بلا `APP_KEY` تعودُ القاعدةُ وأسرارُ التحقّقِ
# بخطوتَين فيها لا تُقرَأُ أبداً.
#
# ⛔ كلمةُ التشفيرِ تُحفَظُ **خارجَ الخادم**. إن ضاعَ الخادمُ وهي عليه وحدَه فالنسخُ كلُّها
# ملفّاتٌ لا يفتحُها أحد.
#
# ── الاستعادةُ على خادمٍ جديد ─────────────────────────────────────────────
#   نزِّلْ أحدثَ ملفٍّ من لوحةِ R2، ثمّ (ويسألُك gpg عن كلمةِ التشفير):
#     gpg -d elmotamayez_XXXX.tar.gpg | tar x
#   يخرجُ: `.env` (إلى docker/.env) · db_XXXX.sql.gz · storage_XXXX.tgz — وأمراهما في
#   آخرِ `scripts/backup.sh`.
set -euo pipefail
umask 077

cd "$(dirname "$0")/.."
ROOT=$PWD
KEYS=docker/.backup.env
OUT=${BACKUP_DIR:-/srv/backups}

WORK=$(mktemp -d)
DRILL=elmotamayez-restore-drill
DRILL_STARTED=
cleanup() {
  rm -rf "$WORK"
  if [ -n "$DRILL_STARTED" ]; then docker rm -fv "$DRILL" >/dev/null 2>&1 || true; fi
}
trap cleanup EXIT

die() { echo "✗ $*" >&2; exit 1; }

load_keys() {
  . "$KEYS"
  : "${BACKUP_R2_ENDPOINT:?}" "${BACKUP_R2_BUCKET:?}" "${BACKUP_R2_KEY:?}" "${BACKUP_R2_SECRET:?}" "${BACKUP_PASSPHRASE:?}"
}

# s3 <name> [curl args…] — المفتاحُ من stdin لا من سطرِ الأمر، فلا يظهرُ في `ps`.
s3() {
  local name=$1; shift
  printf 'user = "%s:%s"\n' "$BACKUP_R2_KEY" "$BACKUP_R2_SECRET" \
    | curl -K - -sS --fail --retry 3 --connect-timeout 20 --max-time 1800 \
        --aws-sigv4 "aws:amz:auto:s3" "$@" "${BACKUP_R2_ENDPOINT%/}/$BACKUP_R2_BUCKET/$name"
}

# يرفعُ ويقارنُ بصمةَ ما وصلَ بما أُرسِل: ETag رفعةٍ واحدةٍ هو md5 محتواها.
# ponytail: رفعةٌ واحدةٌ سقفُها ~5GB عندَ R2؛ النسخةُ اليومَ 12MB. بعدَها multipart (rclone).
upload() {
  local file=$1 name=$2 etag
  etag=$(s3 "$name" -T "$file" -D - -o /dev/null | tr -d '\r"' | awk 'tolower($1)=="etag:"{e=$2} END{print e}')
  [ "$etag" = "$(md5sum "$file" | cut -d' ' -f1)" ] || die "البصمةُ لا تطابق بعدَ الرفع: $name"
}

crypt() { gpg --batch --quiet --yes --no-symkey-cache --pinentry-mode loopback --passphrase-fd 3 "$@" 3<<<"$BACKUP_PASSPHRASE"; }

push() {
  local stamp=${1:?stamp} name
  if [ ! -f "$KEYS" ]; then
    echo "⚠ خارجَ الخادم: غيرُ مُهيَّأ — النسخةُ على القرصِ نفسِه وحدَه (bash scripts/offsite-backup.sh setup)"
    return 0
  fi
  load_keys
  name="elmotamayez_${stamp}.tar.gpg"
  tar cf - -C "$OUT" "db_${stamp}.sql.gz" "storage_${stamp}.tgz" -C "$ROOT/docker" .env \
    | crypt --symmetric --cipher-algo AES256 -o "$WORK/$name"
  upload "$WORK/$name" "$name"
  echo "✓ $(date +%F\ %T)  خارجَ الخادم: $name ($(du -h "$WORK/$name" | cut -f1))"
}

# ⚠️ نسخةٌ لم تُستعَدْ ليست نسخة. هذا ينزّلُ من R2 نفسِها، ويفكُّ التشفير، ويُحمِّلُ القاعدةَ
# في MySQL مؤقّتٍ بلا شبكةٍ وبنفسِ صورةِ الإنتاج، ثمّ يحذفُه.
drill() {
  local stamp=${1:-} image expected tables users
  [ -f "$KEYS" ] || die "غيرُ مُهيَّأ: bash scripts/offsite-backup.sh setup"
  load_keys
  if [ -z "$stamp" ]; then
    stamp=$(ls -1 "$OUT" | sed -n 's/^db_\(.*\)\.sql\.gz$/\1/p' | sort | tail -1)
  fi

  echo "▸ تنزيلُ نسخةِ $stamp من R2 وفكُّ تشفيرِها"
  s3 "elmotamayez_${stamp}.tar.gpg" -o "$WORK/archive"
  crypt -d "$WORK/archive" | tar xf - -C "$WORK"
  grep -q '^APP_KEY=.' "$WORK/.env" || die "لا APP_KEY في النسخة"
  tar tzf "$WORK/storage_${stamp}.tgz" > "$WORK/files"
  # آخرُ سطرٍ يكتبُه mysqldump حينَ يُكمِل؛ تفريغٌ مقطوعٌ في gzip سليمٍ لا يحملُه.
  gunzip -c "$WORK/db_${stamp}.sql.gz" | tail -1 | grep -q 'Dump completed' || die "تفريغُ القاعدةِ مقطوع"
  expected=$(gunzip -c "$WORK/db_${stamp}.sql.gz" | grep -c '^CREATE TABLE')

  echo "▸ تحميلُ القاعدةِ في MySQL مؤقّت"
  image=$(sed -n 's/^ *image: *\(mysql:.*\)$/\1/p' docker/docker-compose.prod.yml | head -1)
  docker run -d --name "$DRILL" --network none -e MYSQL_ROOT_PASSWORD=drill -e MYSQL_DATABASE=drill "$image" >/dev/null
  DRILL_STARTED=1
  # ⚠️ 127.0.0.1 لا المقبس: الخادمُ المؤقّتُ أثناءَ التهيئةِ يُجيبُ على المقبسِ ثمّ يُطفَأ.
  for _ in $(seq 1 90); do
    docker exec -e MYSQL_PWD=drill "$DRILL" mysqladmin ping -h127.0.0.1 --silent >/dev/null 2>&1 && break
    sleep 2
  done
  gunzip -c "$WORK/db_${stamp}.sql.gz" | docker exec -i -e MYSQL_PWD=drill "$DRILL" mysql -h127.0.0.1 -uroot drill

  q() { docker exec -e MYSQL_PWD=drill "$DRILL" mysql -h127.0.0.1 -uroot -N -e "$1" drill; }
  tables=$(q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='drill' AND table_type='BASE TABLE'")
  users=$(q "SELECT COUNT(*) FROM users")
  [ "$tables" -eq "$expected" ] || die "عادَ $tables جدولاً من $expected"
  [ "$users" -gt 0 ] || die "جدولُ المستخدمينَ عادَ فارغاً"
  echo "✓ الاستعادةُ نجحت من نسخةِ $stamp: $tables جدولاً · $users مستخدماً · $(q 'SELECT COUNT(*) FROM orders') طلباً · $(grep -vc '/$' "$WORK/files") ملفّاً مرفوعاً"
}

setup() {
  local default_endpoint egress_bucket typed stamp
  # مفاتيحُ قائمةٌ لا تُستبدَلُ كلمةُ تشفيرِها: النسخُ القديمةُ لا تُفتَحُ إلّا بها.
  if [ -f "$KEYS" ]; then . "$KEYS"; fi
  default_endpoint=$(sed -n 's/^LIVEKIT_EGRESS_ENDPOINT=//p' docker/.env | tr -d "\"'" | head -1)
  egress_bucket=$(sed -n 's/^LIVEKIT_EGRESS_BUCKET=//p' docker/.env | tr -d "\"'" | head -1)

  read -rp "اسمُ حاويةِ النسخ (bucket) [elmotamayez-backups]: " BACKUP_R2_BUCKET
  BACKUP_R2_BUCKET=${BACKUP_R2_BUCKET:-elmotamayez-backups}
  [ "$BACKUP_R2_BUCKET" != "$egress_bucket" ] || die "هذه حاويةُ التسجيلات. النسخُ تحتاجُ حاويةً وحدَها."
  read -rp "Endpoint [$default_endpoint]: " BACKUP_R2_ENDPOINT
  BACKUP_R2_ENDPOINT=${BACKUP_R2_ENDPOINT:-$default_endpoint}
  read -rsp "Access Key ID (لا يظهرُ أثناءَ اللصق): " BACKUP_R2_KEY; echo
  read -rsp "Secret Access Key (لا يظهرُ أثناءَ اللصق): " BACKUP_R2_SECRET; echo
  [ -n "$BACKUP_R2_KEY" ] && [ -n "$BACKUP_R2_SECRET" ] || die "مفتاحٌ فارغ — لم يُكتَبْ شيء."

  echo "▸ تجربةُ المفاتيح"
  echo probe > "$WORK/probe"
  upload "$WORK/probe" "probe_$(date +%s).txt"
  echo "  ✓ الكتابةُ تعمل"

  if [ -z "${BACKUP_PASSPHRASE:-}" ]; then
    BACKUP_PASSPHRASE=$(openssl rand -hex 24)
    printf '\n⛔ كلمةُ التشفير — انسخْها الآنَ إلى مديرِ كلماتِ المرورِ عندَك، خارجَ هذا الخادم.\n   بدونِها لا تُفتَحُ نسخةٌ واحدة:\n\n   %s\n\n' "$BACKUP_PASSPHRASE"
    read -rp "بعدَ حفظِها اكتبْ آخرَ ٦ خاناتٍ منها: " typed
    [ "$typed" = "${BACKUP_PASSPHRASE: -6}" ] || die "لا تطابق — لم يُكتَبْ شيء. أعِدِ التشغيل."
  fi

  printf '%s=%q\n' \
    BACKUP_R2_ENDPOINT "$BACKUP_R2_ENDPOINT" BACKUP_R2_BUCKET "$BACKUP_R2_BUCKET" \
    BACKUP_R2_KEY "$BACKUP_R2_KEY" BACKUP_R2_SECRET "$BACKUP_R2_SECRET" \
    BACKUP_PASSPHRASE "$BACKUP_PASSPHRASE" > "$WORK/keys"
  install -m 600 "$WORK/keys" "$KEYS"

  echo "▸ أوّلُ نسخةٍ ثمّ تجربةُ استعادتِها"
  bash scripts/backup.sh
  drill
}

case "${1:-}" in
  setup) setup ;;
  push)  push "${2:-}" ;;
  drill) drill "${2:-}" ;;
  *) echo "الاستعمال: $0 setup | push <stamp> | drill [stamp]" >&2; exit 2 ;;
esac
