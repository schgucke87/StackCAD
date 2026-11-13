#!/bin/sh
# Baut css/stackcad.css neu (nötig, wenn in index.html neue Tailwind-Klassen verwendet werden).
# Voraussetzung: Node.js. Aufruf aus dem StackCAD-Ordner:  sh tools/build-css.sh
cd "$(dirname "$0")" || exit 1
printf '@tailwind base;\n@tailwind components;\n@tailwind utilities;\n' > /tmp/stackcad-tw-in.css
npx --yes tailwindcss@3.4.19 -c tailwind.config.js -i /tmp/stackcad-tw-in.css -o ../css/stackcad.css --minify
# Lizenzhinweis voranstellen (Tailwind CSS, MIT)
{ printf '/*! tailwindcss v3.4.19 | MIT License | https://tailwindcss.com | Lizenz: vendor/tailwindcss/LICENSE.txt */\n'; cat ../css/stackcad.css; } > /tmp/stackcad-tw-out.css && mv /tmp/stackcad-tw-out.css ../css/stackcad.css
# Versionsnummer (Prüfsumme) an den Link in index.html hängen: Browser laden so nach jeder Änderung die neue Datei,
# auch wenn der Server CSS mehrere Tage zwischenspeichern lässt (z. B. „expires 5d“ bei nginx)
HASH=$(md5sum ../css/stackcad.css | cut -c1-10)
sed -i -E "s#href=\"css/stackcad\.css(\?v=[a-f0-9]+)?\"#href=\"css/stackcad.css?v=$HASH\"#" ../index.html
echo "css/stackcad.css?v=$HASH"
