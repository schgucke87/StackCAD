# StackCAD

Einfaches 3D-CAD im Browser: Grundformen platzieren, stapeln, kombinieren
(Boolesche Operationen) und als STL für den 3D-Druck exportieren.

## Starten

**Nur lokal (ohne Server-Speicherung):** `index.html` direkt im Browser öffnen.
Speichern und Laden als Projektdatei (`.stackcad`) sowie der STL-Export funktionieren auch so.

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
| **Öffnen**    | Öffnet die Projektliste vom Server (`projects/`), ohne Server die Datei-Auswahl. Der Pfeil ▾ bietet zusätzlich „Datei vom Computer“ (`.stackcad`, ältere `.json`) – ersetzt die Szene |
| **Speichern**  | Speichert dorthin, woher das Projekt stammt (Server, falls `api.php` erreichbar, sonst Datei). Der Pfeil ▾ bietet „Auf Server speichern unter …“ und „Als Datei herunterladen“ |
| **Import ▾**   | Fügt der Szene etwas hinzu: STL, OBJ (+MTL), GLB, STEP/STP und IGES (Bauteile mit Namen und Farben, Einheiten werden in mm umgerechnet), Tinkercad-ZIP (in Einzelteile zerlegt, Farben übernommen), SVG (extrudiert), PNG/JPG (Umrisse als eigene Objekte mit scharfen Kanten, oder Relief) |
| **Export ▾**   | Auswahl oder ganze Szene (ohne Bohrungen) als **STL** (Slicer), **OBJ** (ZIP mit .obj + .mtl, mit Farben) oder **GLB** (glTF, mit Farben und Teilen, in Metern) – Format oben im Menü wählen |

**Wasserdichte Exporte:** Gruppen (Vereinigen, Bohrungen) werden mit [Manifold](https://github.com/elalish/manifold)
berechnet – das Ergebnis ist geschlossen, Slicer melden keine „non-manifold edges“. Gruppen aus älteren Projekten werden
beim Export aus ihren Teilen neu berechnet; außerdem werden entartete Dreiecke entfernt und T-Kreuzungen geschlossen.

**Achsen beim Import/Export:** STL- und OBJ-Dateien werden wie in CAD-Programmen und Slicern üblich mit
**Z nach oben** gelesen und geschrieben (StackCAD selbst arbeitet intern mit Y nach oben und rechnet um).
Ein Teil liegt im Slicer also so, wie es auf der Arbeitsfläche steht; die Vorderseite zeigt nach −Y.

**Werkzeuge (Reiter „Tools“):** „Fläche skizzieren“ und „Hohl machen (Gehäuse)“ – macht das
ausgewählte Objekt mit einstellbarer Wandstärke hohl, wahlweise geschlossen, oben oder unten offen.
Die Einstellung bleibt am Objekt gespeichert und lässt sich mit Fase/Rundung kombinieren.
Sehr detaillierte Objekte (über 60.000 Dreiecke, z. B. große STL-Dateien) und Objekte mit dünnen Stellen werden
im Raster-Verfahren hohl gemacht (wie in Slicern): geschlossener Hohlraum, dünne Stellen bleiben massiv.

**Vereinfachen (Reiter „Tools“):** verringert die Dreieckszahl der markierten Objekte bei möglichst gleicher Form
(Quadric-Edge-Collapse wie im OrcaSlicer). Detailgrad von „Extra hoch“ (75 %) bis „Extra niedrig“ (3 %) oder
eine genaue Ziel-Dreieckszahl. Hohlräume werden danach neu berechnet; rückgängig mit Strg+Z.

**Modellieren (Reiter „Tools“):** formt das markierte Objekt mit dem Pinsel.
- *Knete*: Auftragen, Eindrücken, Glätten, Abflachen – weich wie Ton; Größe und Stärke einstellbar.
- *Stempel*: drückt eine exakte Kugelform ein (Rille/Mulde) bzw. wölbt sie auf (Wulst); Tiefe = halbe Pinselgröße.
- Das Netz wird unter dem Pinsel automatisch fein unterteilt und bleibt immer geschlossen (druckbar).
- Tasten: Shift kehrt Auftragen/Eindrücken um, `[` `]` Pinselgröße, Strg+Z letzter Strich, Enter fertig, Esc abbrechen.
- Fasen, Rundungen und Hohlräume werden dabei fest in die Form übernommen.

**Schnittansicht (✂️ Schnitt, unten in der Leiste):** schneidet die Ansicht entlang X, Y oder Z auf, um z. B.
die Passgenauigkeit eines Gehäuses zu prüfen. Lage per Schieberegler oder in mm, „⇄ Seite“ zeigt die andere Hälfte,
„Nur Auswahl“ schneidet nur die beim Anhaken markierten Objekte auf. Angeschnittene Wände sind schraffiert. Nur Anzeige –
Objekte, Speichern und Export bleiben unverändert; weggeschnittene Teile sind nicht anklickbar.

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

Liegt StackCAD hinter einer Anmeldung (Zugangsliste im Proxy, Authelia, Basic Auth …), lädt der Browser
das Manifest dank `crossorigin="use-credentials"` mit den Anmelde-Cookies – sonst bekäme er die Login-Seite
und könnte nicht installieren. Der „Web-App-Status“ im Info-Dialog zeigt, ob das der Fall ist.

Die App startet danach im eigenen Fenster und auch ohne Internet (zuletzt geladene Version,
Bibliotheken aus dem Cache). Projekte auf dem Server (`api.php`) brauchen weiterhin eine Verbindung.
Nach Änderungen an `sw.js` die `VERSION` darin erhöhen, damit alte Caches entfernt werden.

## Aufbau

| Datei         | Zweck                                                       |
|---------------|-------------------------------------------------------------|
| `index.html`  | Komplette Anwendung (UI, 3D-Ansicht, Werkzeuge)             |
| `api.php`     | Speichern, Auflisten und Löschen von Projekten auf dem Server |
| `projects/`   | Gespeicherte Projekte (`.stackcad` = gzip-komprimiertes JSON; ältere `.json` bleiben lesbar) |
| `Generatoren/` | Generator-Plugins (JavaScript), siehe `Generatoren/README.md` |
| `Favoriten/`  | Gespeicherte Favoriten-Objekte (JSON), legt `api.php` bei Bedarf an |
| `vendor/`, `css/`, `tools/` | Bibliotheken mit Lizenzen, fertiges CSS, Skript zum Neubauen des CSS |
| `manifest.webmanifest`, `sw.js`, `appicons/` | Installierbare Web-App: Manifest, Service Worker (Offline-Cache), App-Icons |
| `.htaccess`, `.user.ini` | Server-Einstellungen für Apache bzw. PHP (große Projekte, Sicherheit, Cache) |
| `lib/stackcad-ai.php` | KI-Objekte: Anbindung an ChatGPT, Gemini, Ollama und Open WebUI (ohne Zusatzbibliotheken); per Webserver gesperrt |
| `data/` | Legt `api.php` an: KI-Einstellungen mit API-Schlüsseln und Verbrauch – **nie öffentlich**, per Webserver gesperrt |

## Abhängigkeiten (lokal in `vendor/`)

Alle Bibliotheken liegen auf dem eigenen Server – StackCAD lädt **nichts von fremden Servern**
(keine Weitergabe von IP-Adressen an CDNs, kein Cookie-/Einwilligungs-Thema).

| Komponente | Version | Lizenz | Ordner |
|---|---|---|---|
| [three.js](https://threejs.org) (nur die genutzten Module) | 0.164.0 | MIT | `vendor/three/` |
| [three-mesh-bvh](https://github.com/gkjohnson/three-mesh-bvh) | 0.7.3 | MIT | `vendor/three-mesh-bvh/` |
| [three-bvh-csg](https://github.com/gkjohnson/three-bvh-csg) | 0.0.18 | MIT | `vendor/three-bvh-csg/` |
| [Manifold](https://github.com/elalish/manifold) (Boolesche Operationen, wasserdicht) | 3.5.4 | Apache 2.0 | `vendor/manifold/` |
| [occt-import-js](https://github.com/kovacsv/occt-import-js) (Open CASCADE, STEP/IGES-Import, wird erst bei Bedarf geladen) | 0.0.23 | LGPL 2.1 | `vendor/occt/` |
| [Tailwind CSS](https://tailwindcss.com) (fertig gebaut) | 3.4.19 | MIT | `css/stackcad.css`, Lizenz in `vendor/tailwindcss/` |
| Schriften Helvetiker, Optimer, Gentilis | – | MgOpen | `vendor/three/examples/fonts/` |
| Schriften Droid Sans/Serif | – | Apache 2.0 | `vendor/three/examples/fonts/droid/` |

Die Lizenztexte liegen jeweils daneben (`LICENSE*.txt`, `NOTICE.txt`); in der App unter
„Tipps zur Steuerung“ → **ℹ️ Über StackCAD & Lizenzen**.

**Version:** Die Programmversion steht neben dem Logo (und im Hilfe-Fenster) und ist zugleich die Cache-Version
des Service Workers. Nach Änderungen `sh tools/version.sh` ausführen – das zählt beide Stellen gemeinsam hoch.

**CSS neu bauen:** `css/stackcad.css` enthält nur die Tailwind-Klassen, die StackCAD verwendet.
Werden in `index.html` neue Klassen eingesetzt, einmal `sh tools/build-css.sh` ausführen (braucht Node.js).

## KI-Objekte (Generatoren → 🤖 KI-Objekt)

Objekte per Text beschreiben, z. B. *„Handyhalter, 75 mm breit, 15° geneigt, mit Kabelloch“*. Die KI liefert
einen Bauplan aus StackCAD-Grundformen (Quader, Zylinder, Keil … und Bohrungen); StackCAD baut daraus normale,
bearbeitbare Objekte, auf Wunsch zu einer Gruppe zusammengefasst. Die KI ordnet Teile Untergruppen zu;
nur Untergruppen mit Bohrungen werden verschmolzen (Bohrungen ausgeschnitten), alles andere bleibt als eigene
Teile erhalten – so geht beim Zusammenfügen nichts verloren. Koordinaten wie in der 3D-Ansicht (Y oben, vorne +Z).

- **Anbieter:** ChatGPT (OpenAI) oder Gemini (Google) in der Cloud, oder **lokal** über **Ollama** bzw. **Open WebUI**
  auf dem eigenen Server (z. B. Unraid mit Grafikkarte) – kostenlos, nichts verlässt das eigene Netz, kein Tageslimit.
  Im Dialog ⚙️ Schlüssel bzw. Adresse und Modell eintragen; „Modelle laden“ fragt die verfügbaren Modelle ab.
- **Lokal einrichten:** Ollama: Adresse `http://<Server-IP>:11434` (ohne Schlüssel). Open WebUI: Adresse
  `http://<Server-IP>:<Port>` und einen API-Schlüssel aus Open WebUI (Einstellungen → Konto → API-Schlüssel).
  Die Adresse muss vom **Webserver** aus erreichbar sein – bei getrennten Docker-Containern die IP des Hosts
  statt `localhost` verwenden. Bei Ollama ist „Nachdenken“ (Denkmodelle wie Qwen3) standardmäßig aus – es macht
  Antworten auf einer Mittelklasse-GPU oft mehrere Minuten langsamer; im Dialog ⚙️ einschaltbar.
- **Lange Antworten:** Mit PHP-FPM läuft die KI als Hintergrundauftrag (die App fragt alle 1,5 s nach dem Stand
  und zeigt den Fortschritt). Ein vorgeschalteter Reverse-Proxy mit kurzem Zeitlimit bricht dadurch nichts ab. Kleine lokale Modelle (8–14 B) liefern bei einfachen Objekten brauchbare
  Ergebnisse, bei komplexen Konstruktionen deutlich schwächere als die großen Cloud-Modelle.
- **Zeitlimit:** In den KI-Einstellungen einstellbar (1–120 Minuten je Erzeugung, Voreinstellung 30). Gilt für alle
  Anbieter. Läuft PHP-FPM mit `request_terminate_timeout`, muss dieser Wert mindestens so groß sein.
- **Schlüssel** liegen in `data/ai-settings.json` auf dem Server und werden nie an den Browser geschickt.
  Alternativ als Umgebungsvariable `OPENAI_API_KEY`, `GEMINI_API_KEY`, `OLLAMA_API_KEY` bzw. `OPENWEBUI_API_KEY`.
- **Kosten:** Preise selbst eintragen (US-Dollar je 1 Mio. Tokens, siehe Preisseite des Anbieters). Der Dialog zeigt den Verbrauch des laufenden Monats **in Euro** – umgerechnet mit dem
  Tageskurs der EZB (vom Server einmal täglich abgerufen) oder einem fest eingetragenen Kurs; ist beides nicht
  vorhanden, in Dollar. Das **Tageslimit** (Anfragen pro Tag, Voreinstellung 50) schützt vor Überraschungen.
- **Fotos als Vorlage:** Bis zu 4 Fotos (z. B. Vorderansicht, Seite, Detail) über „📷 Fotos anhängen“, per Einfügen
  (Strg+V) oder Hineinziehen. Jedes Bild wird im Browser auf höchstens 1536 px verkleinert; die KI kombiniert die
  Ansichten zu einem Modell, im Wunsch kann man sich auf „Foto 2“ usw. beziehen. Lokal kostet jedes Foto Antwortlänge. Lokal braucht es ein Modell mit Bildverständnis (z. B. `gemma3`,
  `qwen2.5vl`, `llava`) – reine Textmodelle wie `qwen3` melden sonst einen Hinweis.
- **Datenschutz:** Prompt, angehängte Fotos und – falls angehakt – Maße der markierten Objekte gehen an den
  gewählten Anbieter (bei Ollama/Open WebUI nur an den eigenen Server).
- **nginx:** `server/nginx-php-fpm/conf/nginx/nginx-site.conf` sperrt `data/` und `lib/`. Bei eigener
  Konfiguration diese beiden Ordner unbedingt sperren. PHP braucht Schreibrechte, um `data/` anzulegen.

## Hinweise

- `api.php` hat keine Anmeldung. Öffentlich nur hinter einem Zugriffsschutz betreiben.
- Das CSS ist fest gebaut (`css/stackcad.css`), es wird kein Tailwind-Skript im Browser ausgeführt.

## Lizenz

StackCAD steht unter der [MIT-Lizenz](LICENSE). Die mitgelieferten Bibliotheken in `vendor/` behalten ihre
eigenen Lizenzen (siehe Abschnitt „Abhängigkeiten“).
