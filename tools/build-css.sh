#!/bin/sh
# Baut css/stackcad.css neu (nötig, wenn in index.html neue Tailwind-Klassen verwendet werden).
# Voraussetzung: Node.js. Aufruf aus dem StackCAD-Ordner:  sh tools/build-css.sh
cd "$(dirname "$0")" || exit 1
printf '@tailwind base;\n@tailwind components;\n@tailwind utilities;\n' > /tmp/stackcad-tw-in.css
npx --yes tailwindcss@3.4.19 -c tailwind.config.js -i /tmp/stackcad-tw-in.css -o ../css/stackcad.css --minify
# Lizenzhinweis voranstellen (Tailwind CSS, MIT)
{ printf '/*! tailwindcss v3.4.19 | MIT License | https://tailwindcss.com | Lizenz: vendor/tailwindcss/LICENSE.txt */\n'; cat ../css/stackcad.css; } > /tmp/stackcad-tw-out.css && mv /tmp/stackcad-tw-out.css ../css/stackcad.css
