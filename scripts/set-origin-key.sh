#!/usr/bin/env bash
#
# Saves the key Cloudflare adds to every request (`X-Origin-Key`) and makes nginx ask for it.
#
#   ssh -t root@<server> 'cd /srv/elmotamayez && bash scripts/set-origin-key.sh'
#
# Nothing typed is shown, and nothing is passed as an argument. If the site does not
# answer through Cloudflare with the new key, the previous settings come back by themselves.
# To turn the check off: type  off
set -euo pipefail

cd "$(dirname "$0")/.."
ENV_FILE=docker/.env
COMPOSE="docker compose -f docker/docker-compose.prod.yml --env-file $ENV_FILE"
DOMAIN_NAME=$(sed -n 's/^DOMAIN=//p' "$ENV_FILE" | head -1)

grep -q 'origin_refused' docker/nginx.prod.conf || { echo "التعديل لم يصل إلى الخادم بعد."; exit 1; }

read -rsp "الصق الكلمة ثم Enter (لن تظهر): " KEY; echo
[ "$KEY" = off ] && KEY=""
if [ -n "$KEY" ] && ! [[ "$KEY" =~ ^[A-Za-z0-9]{32,128}$ ]]; then
  echo "حروف وأرقام إنجليزية فقط، من 32 إلى 128. لم يتغيّر شيء."; exit 1
fi

umask 077
OLD=$(mktemp docker/.env.bak.XXXXXX)
cp "$ENV_FILE" "$OLD"
restart() { $COMPOSE up -d --no-deps --force-recreate nginx >/dev/null 2>&1; }
restore() { cat "$OLD" > "$ENV_FILE"; rm -f "$OLD"; restart; echo "$1 رجع كل شيء كما كان."; exit 1; }
trap 'restore "توقّف قبل أن يكتمل."' INT TERM HUP

{ grep -v '^ORIGIN_KEY=' "$OLD" || true; printf 'ORIGIN_KEY=%s\n' "$KEY"; } > "$ENV_FILE"
restart || restore "لم يعمل nginx."

# Through Cloudflare, as a visitor comes: this server's own resolver does not know the name.
for attempt in 1 2 3 4 5 6; do
  sleep 3
  code=$(curl -s -o /dev/null -w '%{http_code}' -m 20 --doh-url https://1.1.1.1/dns-query "https://${DOMAIN_NAME}/login?check=$RANDOM" || true)
  echo "محاولة $attempt: $code"
  if [ "$code" = 200 ]; then trap - INT TERM HUP; rm -f "$OLD"; echo "تم. الموقع يعمل بالإعداد الجديد."; exit 0; fi
done
restore "الموقع لم يجب عبر Cloudflare (الكلمة غالباً غير مطابقة)."
