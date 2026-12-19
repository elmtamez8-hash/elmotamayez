#!/usr/bin/env bash
#
# نسخةٌ احتياطيّةٌ يوميّة: قاعدةُ البيانات + المرفوعات.
#
#   bash scripts/backup.sh          # يدويّاً
#   (وفي crontab يوميّاً — انظر أسفلَ الملفّ)
#
# ⚠️ يقرأُ `docker/.env` **عندَ كلِّ تشغيل**، لا نسخةً محفوظةً وقتَ الإعداد.
# كلمةُ مرورِ القاعدةِ تُدوَّرُ يوماً ما، وكلمةٌ منسوخةٌ هنا تجعلُ كلَّ نسخةٍ
# بعدَها تفشلُ — بصمتٍ، لأنّ أحداً لا يقرأُ نجاحَ نسخةٍ احتياطيّة.
set -euo pipefail
umask 077

# ⚠️ ليلةٌ فاشلةٌ سطرٌ في سجلٍّ لا يفتحُه أحد، فتُرسَلُ إلى بريدِ المشغِّلِ نفسِه الذي
# يستقبلُ أعطالَ الطابور. ولا تُغيِّرُ رمزَ الخروج إن تعذّرَ البريد.
alert() {
  local code=$?
  [ "$code" -eq 0 ] && return
  docker compose -f docker/docker-compose.prod.yml --env-file docker/.env exec -T backend \
    php artisan tinker --execute='if ($to = config("horizon.notification_email")) { Mail::raw("فشلت النسخة الاحتياطية الليلية. السبب في آخر /var/log/elmotamayez-backup.log على الخادم.", fn ($m) => $m->to($to)->subject("فشل النسخ الاحتياطي")); }' \
    >/dev/null 2>&1 || echo "✗ وتعذّرَ إرسالُ التنبيه" >&2
  exit "$code"
}
trap alert EXIT

cd "$(dirname "$0")/.."
OUT=${BACKUP_DIR:-/srv/backups}
KEEP_DAYS=${BACKUP_KEEP_DAYS:-14}
STAMP=$(date +%Y-%m-%d_%H%M)

set -a; . docker/.env; set +a
: "${DB_ROOT_PASSWORD:?DB_ROOT_PASSWORD مفقود في docker/.env}"
: "${DB_DATABASE:?DB_DATABASE مفقود في docker/.env}"

mkdir -p "$OUT"
chmod 700 "$OUT"

DB_FILE="$OUT/db_${STAMP}.sql.gz"
ST_FILE="$OUT/storage_${STAMP}.tgz"

# ⚠️ `--single-transaction` وإلّا قُفِلَتِ الجداولُ أثناءَ الحفظِ ووقفَ الموقعُ
# دقائقَ كلَّ ليلة. و`--routines --triggers` لأنّ التفريغَ بدونها ينجحُ ويعودُ
# ناقصاً — والنقصُ لا يظهرُ إلّا يومَ الاستعادة.
docker compose -f docker/docker-compose.prod.yml --env-file docker/.env \
  exec -T mysql mysqldump \
    -u root -p"$DB_ROOT_PASSWORD" \
    --single-transaction --routines --triggers --quick \
    "$DB_DATABASE" | gzip -9 > "$DB_FILE"

# المرفوعات: إيصالاتُ الدفعِ والصورُ وما رُفِعَ محلّيّاً. من المُجلَّدِ مباشرةً،
# فلا يعتمدُ على كونِ التطبيقِ يعمل.
docker run --rm \
  -v elmotamayez_storage:/data:ro \
  -v "$OUT":/out \
  alpine tar czf "/out/$(basename "$ST_FILE")" -C /data . 2>/dev/null

# ⚠️ فحصٌ لا زينة. نسخةٌ لا تُقرَأُ ليست نسخة: تفريغٌ فاشلٌ يُنتِجُ ملفّاً
# بحجمِ صفرٍ أو gzip مقطوعاً، ويبقى في المُجلَّدِ شهراً يبدو كنسخةٍ سليمة.
for f in "$DB_FILE" "$ST_FILE"; do
  gzip -t "$f" 2>/dev/null || { echo "✗ تالفة: $f" >&2; exit 1; }
done
[ "$(stat -c%s "$DB_FILE")" -gt 10240 ] || { echo "✗ تفريغُ القاعدةِ صغيرٌ للشكّ: $DB_FILE" >&2; exit 1; }

find "$OUT" -maxdepth 1 -name 'db_*.sql.gz'   -mtime +"$KEEP_DAYS" -delete
find "$OUT" -maxdepth 1 -name 'storage_*.tgz' -mtime +"$KEEP_DAYS" -delete

echo "✓ $(date +%F\ %T)  $(du -h "$DB_FILE" | cut -f1) قاعدة  ·  $(du -h "$ST_FILE" | cut -f1) مرفوعات"

# آخراً: إن فشلَ الرفعُ فالنسخةُ المحلّيّةُ قائمةٌ وسليمة، والتنبيهُ يُرسَل.
bash scripts/offsite-backup.sh push "$STAMP"

# ── الاستعادة ────────────────────────────────────────────────────────────
#   gunzip -c /srv/backups/db_XXXX.sql.gz | docker compose -f docker/docker-compose.prod.yml \
#     --env-file docker/.env exec -T mysql mysql -u root -p"$DB_ROOT_PASSWORD" "$DB_DATABASE"
#   docker run --rm -v elmotamayez_storage:/data -v /srv/backups:/in alpine \
#     tar xzf /in/storage_XXXX.tgz -C /data
#
# ── التنصيب في cron ──────────────────────────────────────────────────────
#   (crontab -l 2>/dev/null; echo '17 3 * * * cd /srv/elmotamayez && bash scripts/backup.sh >> /var/log/elmotamayez-backup.log 2>&1') | crontab -
#
# هذه النسخُ على **نفسِ القرصِ** الذي تحمي بياناتِه؛ ما يحمي من ضياعِ الخادمِ هو
# `scripts/offsite-backup.sh` — والاستعادةُ على خادمٍ جديدٍ مشروحةٌ في أوّلِه.
