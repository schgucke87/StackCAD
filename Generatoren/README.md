# Generator-Plugins

Jede `.js`-Datei in diesem Ordner erscheint in StackCAD im Reiter **Generatoren**.
Der Dateiname darf nur `A-Z a-z 0-9 _ -` enthalten (z. B. `schraube_m3.js`).
Nach dem Hinzufügen oder Ändern einer Datei im Reiter auf **↻ Neu laden** klicken.

> Plugins sind JavaScript und laufen mit vollen Rechten in der Seite.
> Nur Dateien aus vertrauenswürdiger Quelle hier ablegen.

## Aufbau

```js
export default {
    name: 'Mein Generator',          // Pflicht: Name auf dem Button
    icon: '🧩',                      // optional: Emoji
    description: 'Kurze Erklärung',  // optional: Tooltip und Text im Dialog
    preview: true,                   // optional: Live-Vorschau im Dialog (false bei sehr rechenintensiven Generatoren)
    params: [                        // optional: Eingabefelder im Dialog
        { key: 'breite', label: 'Breite (mm)', type: 'number', default: 20, min: 1, max: 200, step: 1 }
    ],

    // Pflicht: liefert eine THREE.BufferGeometry oder { geometry, name }.
    // Darf async sein. Ein geworfener Fehler wird im Dialog angezeigt.
    generate(params, ctx) {
        const { THREE } = ctx;
        return new THREE.BoxGeometry(params.breite, 10, 10);
    }
};
```

Die Geometrie sollte in X/Z mittig um den Ursprung liegen (z. B. mit `geometry.center()`).
StackCAD setzt das Objekt anschließend automatisch auf die Arbeitsfläche.

### Feldtypen (`params`)

| `type`     | Wert in `params`   | weitere Angaben                        |
|------------|--------------------|----------------------------------------|
| `number`   | Zahl               | `min`, `max`, `step` (Werte werden auf min/max begrenzt) |
| `text`     | Text               |                                        |
| `textarea` | Text (mehrzeilig)  | `rows`                                 |
| `select`   | Text               | `options: ['a', 'b']` oder `[{ value, label }]` |
| `checkbox` | `true` / `false`   |                                        |

Alle Felder haben `key` (Pflicht), `label` und `default`.

### Was in `ctx` steht

| Name                  | Inhalt                                                    |
|-----------------------|-----------------------------------------------------------|
| `THREE`               | three.js (0.164)                                          |
| `BufferGeometryUtils` | z. B. `mergeGeometries(...)`                              |
| `TextGeometry`        | 3D-Text-Geometrie                                         |
| `loadFont(datei)`     | lädt eine three.js-Schrift, z. B. `'helvetiker_bold.typeface.json'` |
| `Brush`, `Evaluator`, `ADDITION`, `SUBTRACTION` | Boolesche Operationen (three-bvh-csg) |
| `gridStep()`          | aktuelles Raster in mm                                    |

## Ohne PHP

Normalerweise listet `api.php` den Ordner auf. Läuft kein PHP, liest StackCAD
stattdessen `Generatoren/index.json`, eine Liste der Dateinamen:

```json
["text.js", "zahnrad.js"]
```
