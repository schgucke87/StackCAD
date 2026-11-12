# StackCAD

Einfaches 3D-CAD im Browser: Grundformen platzieren, stapeln, kombinieren
(Boolesche Operationen) und als STL für den 3D-Druck exportieren.

## Starten

**Nur lokal (ohne Server-Speicherung):** `index.html` direkt im Browser öffnen.
Speichern und Laden als JSON-Datei sowie der STL-Export funktionieren auch so.

**Mit Server-Speicherung („Cloud Laden/Speichern“):** Dafür wird PHP benötigt.

```bash
php -S localhost:8000
```

Danach http://localhost:8000 öffnen. Projekte landen im Ordner `projects/`,
Favoriten (Reiter „Favoriten“, Button ⭐) im Ordner `Favoriten/`.

## Bedienung: Projekt, Import und Export

| Toolbar        | Zweck |
|----------------|-------|
| **Neu**        | Leeres Projekt (fragt bei ungespeicherten Änderungen nach) |
| **Öffnen ▾**   | Projekt vom Server (`projects/`) oder als `.json` vom Computer öffnen – ersetzt die Szene |
| **Speichern**  | Speichert dorthin, woher das Projekt stammt (Server, falls `api.php` erreichbar, sonst Datei). Der Pfeil ▾ bietet „Auf Server speichern unter …“ und „Als Datei herunterladen“ |
| **Import ▾**   | Fügt der Szene etwas hinzu: STL/OBJ, SVG (extrudiert), PNG/JPG (Relief) |
| **Export ▾**   | STL der Auswahl oder der ganzen Szene (ohne Bohrungen) |

**Achsen beim Import/Export:** STL- und OBJ-Dateien werden wie in CAD-Programmen und Slicern üblich mit
**Z nach oben** gelesen und geschrieben (StackCAD selbst arbeitet intern mit Y nach oben und rechnet um).
Ein Teil liegt im Slicer also so, wie es auf der Arbeitsfläche steht; die Vorderseite zeigt nach −Y.

**Werkzeuge (Reiter „Tools“):** „Fläche skizzieren“ und „Hohl machen (Gehäuse)“ – macht das
ausgewählte Objekt mit einstellbarer Wandstärke hohl, wahlweise geschlossen, oben oder unten offen.
Die Einstellung bleibt am Objekt gespeichert und lässt sich mit Fase/Rundung kombinieren.

**Modellieren (Reiter „Tools“):** formt das markierte Objekt mit dem Pinsel.
- *Knete*: Auftragen, Eindrücken, Glätten, Abflachen – weich wie Ton; Größe und Stärke einstellbar.
- *Stempel*: drückt eine exakte Kugelform ein (Rille/Mulde) bzw. wölbt sie auf (Wulst); Tiefe = halbe Pinselgröße.
- Das Netz wird unter dem Pinsel automatisch fein unterteilt und bleibt immer geschlossen (druckbar).
- Tasten: Shift kehrt Auftragen/Eindrücken um, `[` `]` Pinselgröße, Strg+Z letzter Strich, Enter fertig, Esc abbrechen.
- Fasen, Rundungen und Hohlräume werden dabei fest in die Form übernommen.

Neben dem Projektnamen zeigt ein Status, ob es ungespeicherte Änderungen gibt.
Tastenkürzel: **Strg+S** speichern, **Strg+Shift+S** speichern unter, **Strg+O** öffnen.

## Tablet, Smartphone und App

**Touch-Gesten:** 1 Finger dreht die Ansicht, Antippen markiert, ein markiertes Objekt mit dem Finger
ziehen verschiebt es. 2 Finger zoomen und verschieben. Lange drücken = Mehrfachauswahl bzw. Auswahlrahmen,
Doppeltipp auf leere Fläche = alles einpassen.

**Kompakte Ansicht:** Auf schmalen Bildschirmen (Tablet hochkant, Smartphone) liegen die Panels hinter
einer Reiterleiste unten (Formen, Objekt, Liste, Ansicht, Einpassen). „Bearbeiten“ bleibt als Leiste oben.

**Als App installieren:** StackCAD ist eine installierbare Web-App (Manifest + Service Worker).
Voraussetzung ist der Aufruf über **HTTPS** (oder `localhost`).
- Chrome/Edge/Android: Button **📲 Installieren** in der Kopfzeile bzw. „App installieren“ im Browsermenü.
- iPhone/iPad (Safari): Teilen → „Zum Home-Bildschirm“ (der 📲-Button zeigt die Anleitung).

Die App startet danach im eigenen Fenster und auch ohne Internet (zuletzt geladene Version,
Bibliotheken aus dem Cache). Projekte auf dem Server (`api.php`) brauchen weiterhin eine Verbindung.
Nach Änderungen an `sw.js` die `VERSION` darin erhöhen, damit alte Caches entfernt werden.

## Aufbau

| Datei         | Zweck                                                       |
|---------------|-------------------------------------------------------------|
| `index.html`  | Komplette Anwendung (UI, 3D-Ansicht, Werkzeuge)             |
| `api.php`     | Speichern, Auflisten und Löschen von Projekten auf dem Server |
| `projects/`   | Gespeicherte Projekte (JSON)                                |
| `Generatoren/` | Generator-Plugins (JavaScript), siehe `Generatoren/README.md` |
| `Favoriten/`  | Gespeicherte Favoriten-Objekte (JSON), legt `api.php` bei Bedarf an |
| `manifest.webmanifest`, `sw.js`, `appicons/` | Installierbare Web-App: Manifest, Service Worker (Offline-Cache), App-Icons |
| `.htaccess`, `.user.ini` | Server-Einstellungen für Apache bzw. PHP (große Projekte, Sicherheit, Cache) |

## Abhängigkeiten (per CDN geladen)

- [three.js](https://threejs.org) 0.164.0 – 3D-Darstellung
- [three-mesh-bvh](https://github.com/gkjohnson/three-mesh-bvh) 0.7.3 und
  [three-bvh-csg](https://github.com/gkjohnson/three-bvh-csg) 0.0.18 – Boolesche Operationen
- [Tailwind CSS](https://tailwindcss.com) (Play-CDN) – Oberfläche

## Große Projekte

Projekte werden kompakt gespeichert (Koordinaten auf 0,0001 mm gerundet). `api.php` nimmt Projekte bis
**1 GB** an und schreibt sie stückweise auf die Platte – dafür reicht das übliche PHP-Speicherlimit.
**Apache:** Die mitgelieferte `.htaccess` erlaubt Anfragen bis 1 GB, setzt bei PHP als Apache-Modul die
nötigen PHP-Werte, sperrt Verzeichnis-Listings und interne Dateien, liefert die Web-App-Dateien mit den
richtigen Typen aus und komprimiert die Übertragung. Bei PHP-FPM/FastCGI (die meisten Hoster) gelten
stattdessen die Werte aus `.user.ini`. Beide Dateien beginnen mit einem Punkt – beim Hochladen per FTP
darauf achten, dass versteckte Dateien mit übertragen werden.

**NGINX mit Docker-Image `richarvey/nginx-php-fpm` (z. B. Unraid):** fertige Konfiguration und Anleitung
in `server/nginx-php-fpm/` (Umgebungsvariablen für PHP, `conf/nginx/` für die Upload-Grenze).

Kommt trotzdem „Daten zu groß“ bzw. „kamen nicht bei api.php an“, begrenzt meist der **Webserver**:

- **Nginx:** im `server`- oder `location`-Block `client_max_body_size 1024m;` (Standard: nur 1 MB)
- **Apache:** `LimitRequestBody 0` (unbegrenzt) in der Konfiguration bzw. `.htaccess`, falls gesetzt
- **PHP-FPM / Hoster:** ggf. `max_execution_time` erhöhen (Upload dauert bei langsamer Leitung);
  in vielen Hosting-Paketen gibt es dafür eine `.user.ini` oder eine Einstellung im Kundenmenü.

Die genaue Fehlermeldung zeigt StackCAD nach einem fehlgeschlagenen Speichern unten am Bildschirm an.

## Hinweise

- `api.php` hat keine Anmeldung. Öffentlich nur hinter einem Zugriffsschutz betreiben.
- Das Tailwind-Play-CDN ist laut Tailwind nicht für den Produktivbetrieb gedacht.
  Für eine Veröffentlichung sollte das CSS einmal gebaut und lokal eingebunden werden.
