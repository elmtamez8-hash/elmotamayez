#!/usr/bin/env bash
# المنفذانِ ٨٠ و٤٤٣ لا يقبلانِ إلّا Cloudflare.
#
#   sudo bash scripts/cloudflare-only-firewall.sh          # يعرضُ ما سيفعلُه والحالةَ — لا يُغيِّرُ شيئاً
#   sudo bash scripts/cloudflare-only-firewall.sh apply    # يُطبِّقُ القفلَ ويُثبِّتُه بعدَ إعادةِ التشغيل
#   sudo bash scripts/cloudflare-only-firewall.sh undo     # يرفعُه كلَّه
#
# لماذا: قِيسَ في 2026-12-15 أنّ مجموعاتِ عناوينَ (194.116.154-155.x و194.113.248.x) تطرقُ
# عنوانَ الخادمِ مباشرةً وتتركُ الاتّصالَ معلّقاً، متجاوزةً Cloudflare. الزائرُ الحقيقيُّ لا
# يصلُ إلّا عبرَ Cloudflare، وكذلك تجديدُ الشهادة (Let's Encrypt يطلبُ النطاقَ فيمرُّ بها).
#
# ⚠️ `ufw` لا يحمي منفذاً تنشرُه دوكر: الحزمةُ تُحوَّلُ (DNAT) قبلَ INPUT وتمرُّ بـFORWARD.
# مكانُ القاعدةِ سلسلةُ `DOCKER-USER`، ودوكر لا يمسُّها. وتُقيَّدُ بالواجهةِ العامّةِ وحدَها
# (`-i`)، فلا تمسُّ حاوياتٍ تكلِّمُ بعضَها ولا فحصَ النشرِ المحلّيَّ (`--resolve …:127.0.0.1`).
# وIPv6 تخدمُه `docker-proxy` من المضيفِ نفسِه، فيمرُّ بـINPUT في ip6tables.
#
# النطاقاتُ تُقرأُ من `set_real_ip_from` في `docker/nginx.prod.conf` — مصدرٌ واحد: حينَ
# تُضيفُ Cloudflare نطاقاً يُحدَّثُ هناك، ثمّ يُعادُ `apply`. SSH (٢٢) لا يُمَسّ.
set -euo pipefail

MODE=${1:-show}
CHAIN=CF-ONLY
HERE=$(cd "$(dirname "$0")/.." && pwd)
CONF="$HERE/docker/nginx.prod.conf"
UNIT=/etc/systemd/system/cloudflare-only-firewall.service

IFACE=$(ip -4 route get 1.1.1.1 | awk '{for (i = 1; i < NF; i++) if ($i == "dev") print $(i + 1)}')
V4=$(awk '/^set_real_ip_from/ {sub(";", "", $2); print $2}' "$CONF" | grep -v ':' || true)
V6=$(awk '/^set_real_ip_from/ {sub(";", "", $2); print $2}' "$CONF" | grep ':' || true)

[ -n "$IFACE" ] || { echo "✗ لم تُعرَف الواجهةُ العامّة" >&2; exit 1; }
[ "$(echo "$V4" | wc -l)" -ge 10 ] || { echo "✗ نطاقاتُ IPv4 أقلُّ من ١٠ في $CONF — لن أقفلَ بقائمةٍ ناقصة" >&2; exit 1; }

# $1: iptables|ip6tables · $2: السلسلةُ التي تُربَطُ بها · $3: النطاقات · $4: شرطُ المنفذ
build() {
    local tool=$1 parent=$2 ranges=$3 net
    $tool -N "$CHAIN" 2>/dev/null || $tool -F "$CHAIN"
    for net in $ranges; do $tool -A "$CHAIN" -s "$net" -j RETURN; done
    $tool -A "$CHAIN" -j DROP
    shift 3
    $tool -C "$parent" -i "$IFACE" -p tcp "$@" -j "$CHAIN" 2>/dev/null \
        || $tool -I "$parent" -i "$IFACE" -p tcp "$@" -j "$CHAIN"
}

teardown() {
    local tool=$1 parent=$2
    shift 2
    while $tool -D "$parent" -i "$IFACE" -p tcp "$@" -j "$CHAIN" 2>/dev/null; do :; done
    $tool -F "$CHAIN" 2>/dev/null || true
    $tool -X "$CHAIN" 2>/dev/null || true
}

# الاتّصالُ الجديدُ وحدَه: ما بدأَ قبلَ القفلِ يُكمِل، وردودُ اتّصالاتٍ تبدؤها الحاوياتُ
# نحوَ الخارجِ (Bunny، البريد) ليست NEW فلا تُمَسّ. والمنفذُ في DOCKER-USER بعدَ التحويل،
# وهو هنا نفسُه (`80:80`، `443:443` في compose).
V4_MATCH=(-m conntrack --ctstate NEW -m multiport --dports 80,443)
V6_MATCH=(-m conntrack --ctstate NEW -m multiport --dports 80,443)

case "$MODE" in
    show)
        echo "الواجهة: $IFACE · IPv4: $(echo "$V4" | wc -l) نطاقاً · IPv6: $(echo "$V6" | grep -c . || true) نطاقاً"
        echo "سيُقفَلُ ٨٠ و٤٤٣ على الواجهةِ $IFACE لكلِّ مصدرٍ خارجَ هذه النطاقات."
        echo "--- الحالةُ الآن:"
        iptables -S DOCKER-USER | grep "$CHAIN" || echo "  IPv4: غيرُ مقفل"
        ip6tables -S INPUT | grep "$CHAIN" || echo "  IPv6: غيرُ مقفل"
        ;;
    apply)
        build iptables DOCKER-USER "$V4" "${V4_MATCH[@]}"
        [ -n "$V6" ] && build ip6tables INPUT "$V6" "${V6_MATCH[@]}"
        if [ ! -f "$UNIT" ]; then
            cat > "$UNIT" <<EOF
[Unit]
Description=Ports 80/443 accept Cloudflare only
After=docker.service
Requires=docker.service

[Service]
Type=oneshot
ExecStart=/bin/bash $HERE/scripts/cloudflare-only-firewall.sh apply

[Install]
WantedBy=multi-user.target
EOF
            systemctl daemon-reload
            systemctl enable cloudflare-only-firewall.service >/dev/null
        fi
        echo "✓ مقفل: ٨٠ و٤٤٣ على $IFACE لـCloudflare وحدَها، ويُعادُ بعدَ كلِّ إقلاع"
        ;;
    undo)
        teardown iptables DOCKER-USER "${V4_MATCH[@]}"
        teardown ip6tables INPUT "${V6_MATCH[@]}"
        if [ -f "$UNIT" ]; then
            systemctl disable cloudflare-only-firewall.service >/dev/null || true
            rm -f "$UNIT"
            systemctl daemon-reload
        fi
        echo "✓ رُفِعَ القفل"
        ;;
    *) echo "الاستعمال: $0 [show|apply|undo]" >&2; exit 2 ;;
esac
