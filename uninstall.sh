#!/bin/bash
# Removes DNS Report for CWP.   Usage: bash uninstall.sh [--purge]   (--purge also deletes settings and reports)
set -euo pipefail

ADMIN="${CWP_ADMIN_DIR:-/usr/local/cwpsrv/htdocs/resources/admin}"
DATA="${CWP_DATA_DIR:-/usr/local/cwp/.conf/dnsreport}"
MENU="$ADMIN/include/3rdparty.php"

[ "$(id -u)" -eq 0 ] || { echo "Run this script as root."; exit 1; }

LOCKED=()
unlock() {
    local flags
    [ -e "$1" ] || return 0
    flags="$(lsattr -d "$1" 2>/dev/null | awk '{print $1}' || true)"
    if [[ "$flags" == *i* ]]; then chattr -i "$1"; LOCKED+=("$1"); fi
}
relock() { local p; for p in ${LOCKED[@]+"${LOCKED[@]}"}; do [ -e "$p" ] && chattr +i "$p"; done; return 0; }
trap relock EXIT

for d in "$ADMIN/modules" "$ADMIN/modules/language/en" "$ADMIN/addons/ajax" "$ADMIN/include" "$MENU"; do unlock "$d"; done
rm -rf "$ADMIN/modules/dnsreport"
rm -f "$ADMIN/modules/dnsreport.php" "$ADMIN/modules/language/en/dnsreport.ini" "$ADMIN/addons/ajax/ajax_dnsreport.php"
if grep -qs '<!-- cwp_dnsreport -->' "$MENU" && grep -qs '<!-- end cwp_dnsreport -->' "$MENU"; then
    sed -i.dnsreport.bak '/<!-- cwp_dnsreport -->/,/<!-- end cwp_dnsreport -->/d' "$MENU"
fi

echo "DNS Report was removed."
if [ "${1:-}" = "--purge" ]; then
    rm -rf "$DATA"
    echo "Its settings and reports were deleted."
else
    echo "Settings and reports are still in $DATA. Use --purge to delete them."
fi
echo "Revoke its API token under CWP Settings, API v2."
