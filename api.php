<?php
/**
 * StackCAD – einfache Server-Speicherung für Projekte.
 *
 * Endpunkte (vom Frontend in index.html verwendet):
 *   POST api.php?action=save          Body: Projekt-JSON  -> speichert projects/<name>.json
 *   GET  api.php?action=list                              -> [{filename, name, thumbnail}, ...]
 *   GET  api.php?action=delete&file=<dateiname.json>      -> löscht die Datei
 *
 * Favoriten (wiederverwendbare Objekte, Ordner Favoriten/):
 *   POST api.php?action=fav_save      Body: Favoriten-JSON -> Favoriten/<name>.json (Name wird bei Bedarf eindeutig gemacht)
 *   GET  api.php?action=fav_list                           -> [{filename, name, thumbnail}, ...]
 *   GET  api.php?action=fav_get&file=<dateiname.json>      -> komplette Favoriten-Daten
 *   GET  api.php?action=fav_delete&file=<dateiname.json>   -> löscht den Favoriten
 *
 * Generator-Plugins (JavaScript-Module im Ordner Generatoren/, nur lesend):
 *   GET  api.php?action=gen_list                           -> [{filename, mtime}, ...]
 *
 * Geladen wird ein Projekt direkt über projects/<dateiname>.json.
 * Hinweis: Es gibt keine Authentifizierung. Nur in vertrauenswürdigen
 * Umgebungen betreiben oder den Zugriff per Webserver absichern.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

const PROJECT_DIR  = __DIR__ . '/projects';
const FAVORITE_DIR  = __DIR__ . '/Favoriten';
const GENERATOR_DIR = __DIR__ . '/Generatoren';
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
function resolveFile(string $file, string $dir = PROJECT_DIR): ?string
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,200}\.json$/', $file)) {
        return null;
    }
    return $dir . '/' . $file;
}

function ensureDir(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        respond(500, ['error' => 'Ordner ' . basename($dir) . ' konnte nicht angelegt werden']);
    }
}

/** Liest den JSON-Body eines POST-Requests und prüft die Grundstruktur. */
function readJsonBody(): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(405, ['error' => 'POST erforderlich']);
    }
    $raw = file_get_contents('php://input', false, null, 0, MAX_BYTES + 1);
    if ($raw === false || strlen($raw) > MAX_BYTES) {
        respond(413, ['error' => 'Daten zu groß']);
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['objects']) || !is_array($data['objects'])) {
        respond(400, ['error' => 'Ungültige Daten']);
    }
    return ['raw' => $raw, 'data' => $data];
}

/** Liste aller JSON-Dateien eines Ordners (neueste zuerst) mit Name und Vorschaubild. */
function listDir(string $dir): array
{
    $files = glob($dir . '/*.json') ?: [];
    usort($files, function ($a, $b) {
        return filemtime($b) <=> filemtime($a);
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
    return $list;
}

function deleteIn(string $dir): void
{
    $path = resolveFile((string)($_GET['file'] ?? ''), $dir);
    if ($path === null) {
        respond(400, ['error' => 'Ungültiger Dateiname']);
    }
    if (is_file($path) && !unlink($path)) {
        respond(500, ['error' => 'Löschen fehlgeschlagen']);
    }
    respond(200, ['success' => true]);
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

$action = $_GET['action'] ?? '';

switch ($action) {
    // ---------------- Projekte ----------------
    case 'save':
        ensureDir(PROJECT_DIR);
        $body     = readJsonBody();
        $name     = is_string($body['data']['name'] ?? null) ? $body['data']['name'] : 'Unbenannt';
        $filename = safeFilename($name);
        if (file_put_contents(PROJECT_DIR . '/' . $filename, $body['raw'], LOCK_EX) === false) {
            respond(500, ['error' => 'Speichern fehlgeschlagen']);
        }
        respond(200, ['success' => true, 'filename' => $filename]);

    case 'list':
        ensureDir(PROJECT_DIR);
        respond(200, listDir(PROJECT_DIR));

    case 'delete':
        deleteIn(PROJECT_DIR);

    // ---------------- Favoriten ----------------
    case 'fav_save':
        ensureDir(FAVORITE_DIR);
        $body = readJsonBody();
        $name = is_string($body['data']['name'] ?? null) && trim($body['data']['name']) !== '' ? $body['data']['name'] : 'Favorit';
        // Vorhandene Favoriten nie überschreiben: Name_2, Name_3, ...
        $base     = substr(safeFilename($name), 0, -5);
        $filename = $base . '.json';
        for ($i = 2; file_exists(FAVORITE_DIR . '/' . $filename); $i++) {
            $filename = $base . '_' . $i . '.json';
        }
        $handle = @fopen(FAVORITE_DIR . '/' . $filename, 'x'); // 'x' = nur neu anlegen
        if ($handle === false || fwrite($handle, $body['raw']) === false) {
            respond(500, ['error' => 'Speichern fehlgeschlagen']);
        }
        fclose($handle);
        respond(200, ['success' => true, 'filename' => $filename]);

    case 'fav_list':
        ensureDir(FAVORITE_DIR);
        respond(200, listDir(FAVORITE_DIR));

    case 'fav_get':
        $path = resolveFile((string)($_GET['file'] ?? ''), FAVORITE_DIR);
        if ($path === null || !is_file($path)) {
            respond(404, ['error' => 'Favorit nicht gefunden']);
        }
        http_response_code(200);
        readfile($path);
        exit;

    case 'fav_delete':
        deleteIn(FAVORITE_DIR);

    // ---------------- Generator-Plugins ----------------
    case 'gen_list':
        // Nur auflisten: Plugins werden bewusst nicht über die API hochgeladen,
        // da sie als JavaScript im Browser ausgeführt werden.
        $list = [];
        foreach (glob(GENERATOR_DIR . '/*.js') ?: [] as $path) {
            $file = basename($path);
            if (preg_match('/^[A-Za-z0-9_-]+\.js$/', $file)) {
                $list[] = ['filename' => $file, 'mtime' => filemtime($path)];
            }
        }
        respond(200, $list);

    default:
        respond(400, ['error' => 'Unbekannte Aktion']);
}
