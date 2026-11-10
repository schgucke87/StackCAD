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

**Werkzeuge (Reiter „Tools“):** „Fläche skizzieren“ und „Hohl machen (Gehäuse)“ – macht das
ausgewählte Objekt mit einstellbarer Wandstärke hohl, wahlweise geschlossen, oben oder unten offen.
Die Einstellung bleibt am Objekt gespeichert und lässt sich mit Fase/Rundung kombinieren.

Neben dem Projektnamen zeigt ein Status, ob es ungespeicherte Änderungen gibt.
Tastenkürzel: **Strg+S** speichern, **Strg+Shift+S** speichern unter, **Strg+O** öffnen.

## Aufbau

| Datei         | Zweck                                                       |
|---------------|-------------------------------------------------------------|
| `index.html`  | Komplette Anwendung (UI, 3D-Ansicht, Werkzeuge)             |
| `api.php`     | Speichern, Auflisten und Löschen von Projekten auf dem Server |
| `projects/`   | Gespeicherte Projekte (JSON)                                |
| `Generatoren/` | Generator-Plugins (JavaScript), siehe `Generatoren/README.md` |
| `Favoriten/`  | Gespeicherte Favoriten-Objekte (JSON), legt `api.php` bei Bedarf an |

## Abhängigkeiten (per CDN geladen)

- [three.js](https://threejs.org) 0.164.0 – 3D-Darstellung
- [three-mesh-bvh](https://github.com/gkjohnson/three-mesh-bvh) 0.7.3 und
  [three-bvh-csg](https://github.com/gkjohnson/three-bvh-csg) 0.0.18 – Boolesche Operationen
- [Tailwind CSS](https://tailwindcss.com) (Play-CDN) – Oberfläche

## Hinweise

- `api.php` hat keine Anmeldung. Öffentlich nur hinter einem Zugriffsschutz betreiben.
- Das Tailwind-Play-CDN ist laut Tailwind nicht für den Produktivbetrieb gedacht.
  Für eine Veröffentlichung sollte das CSS einmal gebaut und lokal eingebunden werden.
