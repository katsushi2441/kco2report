#!/usr/bin/env bash
# 配布用の zip を作る（設定の見本・説明書つき。合言葉・データ・デモの設定と見本は入れない）
set -euo pipefail
cd "$(dirname "$0")/.."
out=outputs/kurage-co2report.zip; tmp=$(mktemp -d); d="$tmp/kurage-co2report"
mkdir -p "$d/docs"
cp public/kco2report.php public/kco2report_seido.php public/kco2report_print.php public/kco2report_mcp.php public/kco2report_config.php.example public/kco2report-mascot.png public/.htaccess README.md LICENSE "$d/"
cp data/NOTICE.md "$d/NOTICE.md"
cp docs/01_setup.md docs/02_ai_mcp.md "$d/docs/"
for f in kco2report.php kco2report_seido.php kco2report_print.php kco2report_mcp.php; do php -l "$d/$f" >/dev/null; done
[ ! -e "$d/kco2report_config.php" ] && [ ! -e "$d/kco2report_data" ] && [ ! -e "$d/demo_seed" ] || { echo "設定かデータが混ざった。止める" >&2; exit 1; }
if find "$d" -name '*.sqlite*' | grep -q .; then echo "データベースが混ざった。止める" >&2; exit 1; fi
if grep -rqE 'sk-[A-Za-z0-9]{20}|KC_API_TOKEN'"'"', *'"'"'[0-9a-f]{16}' "$d"; then echo "鍵らしい文字がある。止める" >&2; exit 1; fi
rm -f "$out"; (cd "$tmp" && zip -qr - kurage-co2report) > "$out"; rm -rf "$tmp"
unzip -l "$out" | tail -3
