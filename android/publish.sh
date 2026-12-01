#!/bin/bash
# Собрать релиз и выложить его на сервер склада — телефоны обновятся сами.
#   ./publish.sh "что нового"
#   SKLAD_INSTANCE=lsf ./publish.sh "что нового"   — приложение «Склад lsF» на sklad-lsf.example.com
# Перед запуском поднять versionCode (и versionName) в app/build.gradle.kts.
# Нужен keystore.properties (ключ подписи, см. docs/android.md). Сервер: SKLAD_HOST=user@host, SKLAD_KEY=путь к ключу ssh,
# адрес и папка хранения — SKLAD_URL, SKLAD_STORAGE, SKLAD_OWNER (пользователь сайта на сервере).
set -euo pipefail
cd "$(dirname "$0")"
NOTES="${1:-}"
HOST="${SKLAD_HOST:?Задайте SKLAD_HOST=user@host}"
KEY="${SKLAD_KEY:-$HOME/.ssh/id_ed25519}"
INSTANCE="${SKLAD_INSTANCE:-}"
case "$INSTANCE" in
  "")  URL=https://sklad.example.com;     STORE=/var/www/sklad/storage;     OWNER=sklad;     APKNAME=sklad ;;
  lsf) URL=https://sklad-lsf.example.com; STORE=/var/www/sklad-lsf/storage; OWNER=sklad-lsf; APKNAME=sklad-lsf ;;
  *)   echo "Неизвестный экземпляр «$INSTANCE»"; exit 1 ;;
esac
URL="${SKLAD_URL:-$URL}"; STORE="${SKLAD_STORAGE:-$STORE}"; OWNER="${SKLAD_OWNER:-$OWNER}"

[ -f keystore.properties ] || { echo "Нет keystore.properties — без ключа подписи телефоны не примут обновление"; exit 1; }

if [ -n "$INSTANCE" ]; then SRV="-PskladLsfServer=$URL"; else SRV="-PskladServer=$URL"; fi
./gradlew assembleRelease --console=plain -q -Psklad="$INSTANCE" "$SRV"
DIR=app/build/outputs/apk/release
APK="$DIR/app-release.apk"
CODE=$(python3 -I -c "import json,sys;print(json.load(open(sys.argv[1]))['elements'][0]['versionCode'])" "$DIR/output-metadata.json")
NAME=$(python3 -I -c "import json,sys;print(json.load(open(sys.argv[1]))['elements'][0]['versionName'])" "$DIR/output-metadata.json")
SIZE=$(wc -c < "$APK" | tr -d ' ')
SHA=$(sha256sum "$APK" | cut -d' ' -f1)

LIVE=$(curl -s "$URL/api/app/version" | python3 -I -c "import json,sys
try: print(json.load(sys.stdin).get('versionCode',0))
except Exception: print(0)")
[ "$CODE" -gt "$LIVE" ] || { echo "versionCode $CODE не больше выложенного ($LIVE) — поднимите его в app/build.gradle.kts"; exit 1; }

python3 -I -c "import json,sys;json.dump({'versionCode':int(sys.argv[1]),'versionName':sys.argv[2],'size':int(sys.argv[3]),'sha256':sys.argv[4],'notes':sys.argv[5]},open(sys.argv[6],'w',encoding='utf-8'),ensure_ascii=False)" \
  "$CODE" "$NAME" "$SIZE" "$SHA" "$NOTES" "$DIR/version.json"

scp -i "$KEY" -q "$APK" "$DIR/version.json" "$HOST:/tmp/"
# Сначала APK, потом version.json: телефон не увидит новую версию раньше, чем файл будет на месте.
ssh -i "$KEY" "$HOST" "sudo D='$STORE/app' O='$OWNER' bash -s" <<'REMOTE'
set -e
install -o "$O" -g "$O" -m 640 /tmp/app-release.apk "$D/sklad.apk.new"
mv "$D/sklad.apk.new" "$D/sklad.apk"
install -o "$O" -g "$O" -m 640 /tmp/version.json "$D/version.json"
rm -f /tmp/app-release.apk /tmp/version.json
REMOTE
cp "$APK" "../$APKNAME-$NAME.apk"
echo "Выложено: $NAME (код $CODE), $((SIZE / 1024 / 1024)) МБ, sha256 $SHA"
curl -s "$URL/api/app/version"; echo
