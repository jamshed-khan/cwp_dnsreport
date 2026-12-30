#!/bin/bash
# Installs or updates DNS Report for CWP.   Usage: bash install.sh [--no-token]
set -euo pipefail

ADMIN="${CWP_ADMIN_DIR:-/usr/local/cwpsrv/htdocs/resources/admin}"
WEB="${CWP_WEB_DIR:-/usr/local/cwpsrv/htdocs/admin/admin}"
DATA="${CWP_DATA_DIR:-/usr/local/cwp/.conf/dnsreport}"
API2="${CWP_API2:-/scripts/cwp_api2}"
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/module"
MENU="$ADMIN/include/3rdparty.php"

[ "$(id -u)" -eq 0 ] || { echo "Run this script as root."; exit 1; }
[ -d "$ADMIN/modules" ] || { echo "CWP was not found in $ADMIN."; exit 1; }

# CWP protects some folders with the immutable flag. Lift it only where needed, and put it back on exit.
LOCKED=()
unlock() {
    local flags
    [ -e "$1" ] || return 0
    flags="$(lsattr -d "$1" 2>/dev/null | awk '{print $1}' || true)"
    if [[ "$flags" == *i* ]]; then chattr -i "$1"; LOCKED+=("$1"); fi
}
relock() { local p; for p in ${LOCKED[@]+"${LOCKED[@]}"}; do [ -e "$p" ] && chattr +i "$p"; done; return 0; }
trap relock EXIT

mkdir -p "$DATA/reports" "$DATA/jobs"
chmod 700 "$DATA" "$DATA/reports" "$DATA/jobs"
# The updater in the module pulls new versions into this folder.
dirname "$SRC" > "$DATA/source"
rm -f "$DATA/update.json"

# Version 1.x: keep its reports, remove its files.
if [ -d "$ADMIN/modules/dnsreport/reports" ]; then
    mkdir -p "$DATA/old-reports"
    cp -a "$ADMIN/modules/dnsreport/reports/." "$DATA/old-reports/"
fi
if grep -qs 'modules/dnsreport/reports' "$WEB/downloadreport.php"; then
    unlock "$WEB"; unlock "$WEB/downloadreport.php"
    rm -f "$WEB/downloadreport.php"
fi

for d in "$ADMIN/modules" "$ADMIN/modules/language" "$ADMIN/modules/language/en" "$ADMIN/addons" "$ADMIN/addons/ajax" "$ADMIN/include" "$MENU"; do unlock "$d"; done
mkdir -p "$ADMIN/modules/language/en" "$ADMIN/addons/ajax" "$ADMIN/include"
rm -rf "$ADMIN/modules/dnsreport"
cp -R "$SRC/dnsreport" "$ADMIN/modules/dnsreport"
install -m 644 "$SRC/dnsreport.php" "$ADMIN/modules/dnsreport.php"
install -m 644 "$SRC/language/en/dnsreport.ini" "$ADMIN/modules/language/en/dnsreport.ini"
install -m 644 "$SRC/ajax/ajax_dnsreport.php" "$ADMIN/addons/ajax/ajax_dnsreport.php"

# Menu entry: replace our own block, leave everything else in the file alone.
touch "$MENU"
if grep -q '<!-- cwp_dnsreport -->' "$MENU"; then
    grep -q '<!-- end cwp_dnsreport -->' "$MENU" || { echo "The menu block in $MENU has no end marker. Fix it by hand, then run this again."; exit 1; }
    sed -i.dnsreport.bak '/<!-- cwp_dnsreport -->/,/<!-- end cwp_dnsreport -->/d' "$MENU"
fi
# Start on a new line, so that our block never shares one with another module.
[ -z "$(tail -c1 "$MENU")" ] || echo >> "$MENU"
cat >> "$MENU" <<'HTML'
<!-- cwp_dnsreport -->
<li id="dnsreport-menu"><a href="index.php?module=dnsreport"><span aria-hidden="true" class="icon16 icomoon-icon-arrow-right-3"></span>DNS Report</a></li>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var sub = document.getElementById('mn-15-sub'), item = document.getElementById('dnsreport-menu');
    if (sub && item) sub.appendChild(item);
});
</script>
<!-- end cwp_dnsreport -->
HTML

# API token: read-only, and usable only from this server.
PHP=""
for p in /usr/local/cwp/php71/bin/php "$(command -v php || true)"; do [ -n "$p" ] && [ -x "$p" ] && { PHP="$p"; break; }; done
token_note="Create an API v2 token (accounts:read, domains:read, server:read; allowed IP 127.0.0.1) and save it in DNS Report, Settings."
if grep -qsE '"token": "cwp2_' "$DATA/config.json"; then
    token_note="The saved API token was kept."
elif [ "${1:-}" != "--no-token" ] && [ -x "$API2" ] && [ -n "$PHP" ]; then
    out="$("$API2" token create --name "DNS Report" --scopes accounts:read,domains:read,server:read --ip 127.0.0.1 --expires-days 365 2>&1 || true)"
    token="$(grep -oE 'cwp2_[0-9a-f]{12}_[A-Za-z0-9]{20,64}' <<<"$out" | head -n1 || true)"
    if [ -n "$token" ] && DR_TOKEN="$token" "$PHP" -r '
        require $argv[1] . "/bootstrap.php";
        $c = new \CwpDnsReport\Config($argv[2]);
        $v = $c->publicView();
        $v["token"] = getenv("DR_TOKEN");
        $c->update($v);' "$ADMIN/modules/dnsreport" "$DATA"; then
        token_note="A read-only API token was created. It works from this server only and is valid for one year."
    fi
fi

echo "DNS Report is installed. Open the CWP admin panel and choose DNS Report in the menu."
echo "$token_note"
