#!/usr/bin/env bash
# Crea concierge-chat.zip, senza i file elencati in .distignore.
#
#   scripts/build.sh 0.2.0   verifica anche che la versione sia quella scritta nel plugin
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(sed -n 's/^ \* Version: *//p' concierge-chat.php)
if [[ ${1:-$version} != "$version" ]] || ! grep -qx "Stable tag: $version" readme.txt ||
  ! grep -q "'CONCIERGE_CHAT_VERSION', '$version'" concierge-chat.php; then
  echo "La versione deve essere la stessa in concierge-chat.php, readme.txt e nel tag." >&2
  exit 1
fi

folder=$(mktemp -d)
trap 'rm -rf "$folder"' EXIT
mkdir "$folder/concierge-chat"
tar -c --exclude-from=.distignore --exclude='*.zip' . | tar -x -C "$folder/concierge-chat"
rm -f concierge-chat.zip
(cd "$folder" && zip -qr "$OLDPWD/concierge-chat.zip" concierge-chat)
echo "concierge-chat.zip, versione $version"
