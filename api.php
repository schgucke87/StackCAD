<?php
/**
 * StackCAD – einfache Server-Speicherung für Projekte.
 *
 * Endpunkte (vom Frontend in index.html verwendet):
 *   POST api.php?action=save          Body: Projekt-JSON  -> speichert projects/<name>.json
 *   GET  api.php?action=list                              -> [{filename, name, thumbnail}, ...]
 *   GET  api.php?action=delete&file=<dateiname.json>      -> löscht die Datei
 *
 * Geladen wird ein Projekt direkt über projects/<dateiname>.json.
 * Hinweis: Es gibt keine Authentifizierung. Nur in vertrauenswürdigen
 * Umgebungen betreiben oder den Zugriff per Webserver absichern.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

const PROJECT_DIR = __DIR__ . '/projects';
const MAX_BYTES   = 20 * 1024 * 1024; // 20 MB pro Projekt

function respond(int $status, $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Projektname -> Dateiname. Jedes Zeichen außer a-z, 0-9, _ und - wird zu "_"
 * (gleiches Schema wie die bisherige api.php, damit bestehende Projekte beim
 * erneuten Speichern überschrieben statt doppelt angelegt werden).
 */
function safeFilename(string $name): string
{
    $base = (string)preg_replace('/[^a-zA-Z0-9_-]/', '_', $name);
    if ($base === '') {
        $base = 'Unbenannt';
    }
    return substr($base, 0, 200) . '.json';
}

/** Prüft einen übergebenen Dateinamen und liefert den vollen Pfad oder null. */
function resolveFile(string $file): ?string
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,200}\.json$/', $file)) {
        return null;
    }
    return PROJECT_DIR . '/' . $file;
}

/** Name als reinen Text ausliefern (das Frontend setzt ihn per innerHTML ein). */
function cleanName(string $name): string
{
    $name = function_exists('mb_substr') ? mb_substr($name, 0, 120, 'UTF-8') : substr($name, 0, 120);
    return htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Nur eingebettete Bilder (data:image/...;base64) als Vorschaubild zulassen. */
function cleanThumbnail($thumb): string
{
    if (!is_string($thumb)) {
        return '';
    }
    foreach (['data:image/jpeg;base64,', 'data:image/png;base64,', 'data:image/webp;base64,'] as $prefix) {
        $len = strlen($prefix);
        if (strncmp($thumb, $prefix, $len) === 0) {
            $body = substr($thumb, $len);
            // strspn statt Regex: robust auch bei großen Bildern
            return strspn($body, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=') === strlen($body)
                ? $thumb : '';
        }
    }
    return '';
}

if (!is_dir(PROJECT_DIR) && !mkdir(PROJECT_DIR, 0775, true)) {
    respond(500, ['error' => 'Projektordner konnte nicht angelegt werden']);
}

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'save':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(405, ['error' => 'POST erforderlich']);
        }
        $raw = file_get_contents('php://input', false, null, 0, MAX_BYTES + 1);
        if ($raw === false || strlen($raw) > MAX_BYTES) {
            respond(413, ['error' => 'Projekt zu groß']);
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['objects']) || !is_array($data['objects'])) {
            respond(400, ['error' => 'Ungültige Projektdaten']);
        }
        $name     = is_string($data['name'] ?? null) ? $data['name'] : 'Unbenannt';
        $filename = safeFilename($name);
        $ok = file_put_contents(PROJECT_DIR . '/' . $filename, $raw, LOCK_EX);
        if ($ok === false) {
            respond(500, ['error' => 'Speichern fehlgeschlagen']);
        }
        respond(200, ['success' => true, 'filename' => $filename]);

    case 'list':
        $files = glob(PROJECT_DIR . '/*.json') ?: [];
        usort($files, function ($a, $b) {
            return filemtime($b) <=> filemtime($a); // neueste zuerst
        });
        $list = [];
        foreach ($files as $path) {
            $data = json_decode((string)file_get_contents($path), true);
            if (!is_array($data)) {
                continue;
            }
            $list[] = [
                'filename'  => basename($path),
                'name'      => cleanName(is_string($data['name'] ?? null) ? $data['name'] : basename($path, '.json')),
                'thumbnail' => cleanThumbnail($data['thumbnail'] ?? null),
            ];
        }
        respond(200, $list);

    case 'delete':
        $path = resolveFile((string)($_GET['file'] ?? ''));
        if ($path === null) {
            respond(400, ['error' => 'Ungültiger Dateiname']);
        }
        if (is_file($path) && !unlink($path)) {
            respond(500, ['error' => 'Löschen fehlgeschlagen']);
        }
        respond(200, ['success' => true]);

    default:
        respond(400, ['error' => 'Unbekannte Aktion']);
}
