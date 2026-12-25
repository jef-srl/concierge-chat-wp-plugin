#!/usr/bin/env bash
# Crea in dist/ i file del rilascio: concierge-chat.zip, senza i file elencati in .distignore,
# info.json per gli aggiornamenti dalla bacheca e notes.md con le novità prese da readme.txt.
#
#   scripts/build.sh 0.2.0   verifica anche che la versione sia quella scritta nel plugin
set -euo pipefail
cd "$(dirname "$0")/.."

header() { sed -n "s/^ \* $1: *//p" concierge-chat.php; }
version=$(header Version)
if [[ ${1:-$version} != "$version" ]] || ! grep -qx "Stable tag: $version" readme.txt ||
  ! grep -q "'CONCIERGE_CHAT_VERSION', '$version'" concierge-chat.php; then
  echo "La versione deve essere la stessa in concierge-chat.php, readme.txt e nel rilascio." >&2
  exit 1
fi
notes=$(awk -v title="= $version =" '/^=/ { found = $0 == title; next } found && NF' readme.txt)
if [[ -z $notes ]]; then
  echo "Mancano le novità della versione $version in readme.txt." >&2
  exit 1
fi

folder=$(mktemp -d)
trap 'rm -rf "$folder"' EXIT
rm -rf dist
mkdir dist "$folder/concierge-chat"
tar -c --exclude-from=.distignore . | tar -x -C "$folder/concierge-chat"
(cd "$folder" && zip -qr "$OLDPWD/dist/concierge-chat.zip" concierge-chat)

echo "$notes" >dist/notes.md
repository=$(header 'Update URI')
cat >dist/info.json <<JSON
{
  "name": "$(header 'Plugin Name')",
  "slug": "concierge-chat",
  "version": "$version",
  "homepage": "$repository/releases/tag/v$version",
  "download_url": "$repository/releases/download/v$version/concierge-chat.zip",
  "requires": "$(header 'Requires at least')",
  "requires_php": "$(header 'Requires PHP')",
  "tested": "$(sed -n 's/^Tested up to: *//p' readme.txt)",
  "author": "$(header Author)",
  "last_updated": "$(date -u '+%F %T')",
  "sections": {
    "changelog": "<a href=\"$repository/releases/tag/v$version\">$version</a>"
  }
}
JSON
echo "dist/concierge-chat.zip, versione $version"
