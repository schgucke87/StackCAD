#!/bin/sh
# Setzt die Programmversion an beiden Stellen gleich: Anzeige in index.html (neben dem Logo und im
# Hilfe-Fenster) und VERSION im Service Worker (sw.js; neue Version = neuer Cache, Browser laden neu).
#   sh tools/version.sh        -> zählt um eins hoch
#   sh tools/version.sh 40     -> setzt auf v40
set -e
cd "$(dirname "$0")/.."
CUR=$(sed -n "s/^const VERSION = 'stackcad-v\([0-9]*\)';/\1/p" sw.js)
NEW=${1:-$((CUR + 1))}
sed -i "s/^const VERSION = 'stackcad-v[0-9]*';/const VERSION = 'stackcad-v$NEW';/" sw.js
sed -i "s/\(class=\"app-version-text[^>]*>\)v[0-9]*</\1v$NEW</g" index.html
echo "Version: v$CUR -> v$NEW"
grep -o "stackcad-v[0-9]*" sw.js | head -1
grep -o 'app-version-text[^<]*' index.html | sed 's/.*>//'
