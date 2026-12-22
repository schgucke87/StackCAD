<?php
/**
 * StackCAD – einfache Server-Speicherung für Projekte.
 *
 * Endpunkte (vom Frontend in index.html verwendet):
 *   POST api.php?action=save          Body: Projekt-JSON, gzip-komprimiert -> projects/<name>.stackcad
 *                                     (unkomprimiertes JSON geht weiterhin -> projects/<name>.json)
 *   GET  api.php?action=list                              -> [{filename, name, thumbnail}, ...]
 *   GET  api.php?action=delete&file=<dateiname>           -> löscht die Datei
 *   POST api.php?action=rename        Body: {file, name, overwrite?} -> {success, filename}
 *                                     (ändert den Namen in der Datei und den Dateinamen; 409 bei Namenskonflikt)
 *
 * Dateiformate: <name>.stackcad = gzip-komprimiertes Projekt-JSON (aktuell),
 *               <name>.json     = unkomprimiertes Projekt-JSON (ältere Projekte, weiterhin lesbar).
 *
 * Favoriten (wiederverwendbare Objekte, Ordner Favoriten/):
 *   POST api.php?action=fav_save      Body: Favoriten-JSON (gzip oder roh) -> Favoriten/<name>.stackcad bzw. .json (Name wird bei Bedarf eindeutig gemacht)
 *   GET  api.php?action=fav_list                           -> [{filename, name, thumbnail}, ...]
 *   GET  api.php?action=fav_get&file=<dateiname.json>      -> komplette Favoriten-Daten
 *   GET  api.php?action=fav_delete&file=<dateiname.json>   -> löscht den Favoriten
 *
 * KI-Objekte (lib/stackcad-ai.php, Schlüssel in data/ai-settings.json – nie an den Browser zurück):
 *   GET  api.php?action=ai_status                          -> Anbieter, Schlüssel vorhanden (…1234), Modell, Verbrauch, Tageslimit
 *   POST api.php?action=ai_settings   Body: {provider, apiKey?, removeKey?, model?, priceIn?, priceOut?, dailyLimit?, active?}
 *   GET  api.php?action=ai_models&provider=openai|gemini|ollama|openwebui -> verfügbare Modelle beim Anbieter
 *   POST api.php?action=ai_generate   Body: {provider, prompt, context?} -> 202 {job} (PHP-FPM, Hintergrund) bzw. {plan, usage}
 *   GET  api.php?action=ai_job&id=<job>                    -> {status: running|done|error, tokens, phase, elapsed, result|error}
 *
 * Generator-Plugins (JavaScript-Module im Ordner Generatoren/, nur lesend):
 *   GET  api.php?action=gen_list                           -> [{filename, mtime}, ...]
 *
 * Geladen wird ein Projekt direkt über projects/<dateiname> (das Frontend entpackt .stackcad selbst).
 * Hinweis: Es gibt keine Authentifizierung. Nur in vertrauenswürdigen
 * Umgebungen betreiben oder den Zugriff per Webserver absichern.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

// PHP-Warnungen dürfen die JSON-Antwort nicht verfälschen (manche Hoster zeigen sie sonst an).
ini_set('display_errors', '0');
// Schwere Fehler (z. B. Speicherlimit) als lesbare JSON-Meldung zurückgeben statt einer leeren Antwort.
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['error' => 'PHP-Fehler: ' . $e['message']], JSON_UNESCAPED_UNICODE);
    }
});

const PROJECT_DIR  = __DIR__ . '/projects';
const FAVORITE_DIR  = __DIR__ . '/Favoriten';
const GENERATOR_DIR = __DIR__ . '/Generatoren';
const MAX_BYTES   = 1024 * 1024 * 1024; // 1 GB pro Projekt (große Projekte werden gestreamt, siehe saveStreamed)
const DECODE_LIMIT = 8 * 1024 * 1024;   // bis zu dieser Größe wird das JSON vollständig geprüft (größere nur am Anfang/Ende –
                                         // vollständiges Dekodieren bräuchte ein Vielfaches an Speicher, PHP-Standard ist 128 MB)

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
function safeFilename(string $name, string $ext = '.json'): string
{
    $base = (string)preg_replace('/[^a-zA-Z0-9_-]/', '_', $name);
    if ($base === '') {
        $base = 'Unbenannt';
    }
    return substr($base, 0, 200) . $ext;
}

/** Beginnt die Datei mit der gzip-Kennung (1F 8B)? */
function isGzipFile(string $path): bool
{
    $h = @fopen($path, 'rb');
    if (!$h) {
        return false;
    }
    $magic = (string)fread($h, 2);
    fclose($h);
    return $magic === "\x1f\x8b";
}

/** Liest die ersten $bytes Zeichen (bei gzip: entpackt) einer Datei. */
function readHead(string $path, int $bytes): string
{
    if (isGzipFile($path)) {
        if (!function_exists('gzopen')) {
            return '';
        }
        $gz = @gzopen($path, 'rb');
        if (!$gz) {
            return '';
        }
        $head = '';
        while (strlen($head) < $bytes && !gzeof($gz)) {
            $chunk = gzread($gz, min(1048576, $bytes - strlen($head)));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $head .= $chunk;
        }
        gzclose($gz);
        return $head;
    }
    return (string)@file_get_contents($path, false, null, 0, $bytes);
}

/** Prüft einen übergebenen Dateinamen und liefert den vollen Pfad oder null. */
function resolveFile(string $file, string $dir = PROJECT_DIR): ?string
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,200}\.(json|stackcad)$/', $file)) {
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

/** Hinweis, wenn der Body leer ankommt, obwohl Daten gesendet wurden (Grenze von Webserver/PHP). */
function bodyTooLargeForPhp(): void
{
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    respond(413, ['error' => 'Die Daten (' . round($len / 1048576, 1) . ' MB) kamen nicht bei api.php an – '
        . 'vermutlich verwirft der Webserver oder PHP so große Anfragen. Siehe README, Abschnitt „Große Projekte“.']);
}

/**
 * Speichert den Request-Body stückweise in eine Datei, ohne ihn komplett in den Speicher zu laden.
 * Liefert den Anfang der Daten (für Name/Prüfung). Kleine Projekte werden zusätzlich vollständig als JSON geprüft.
 */
function saveStreamed(string $target): string
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(405, ['error' => 'POST erforderlich']);
    }
    @set_time_limit(300);
    $in = fopen('php://input', 'rb');
    $tmp = @tempnam(dirname($target), 'upload_');
    $out = $tmp ? @fopen($tmp, 'wb') : false;
    if (!$in || !$out) {
        respond(500, ['error' => 'Temporäre Datei konnte nicht angelegt werden']);
    }
    $total = 0;
    $head = '';
    $tail = '';
    while (!feof($in)) {
        $chunk = fread($in, 1048576);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $total += strlen($chunk);
        if ($total > MAX_BYTES) {
            fclose($out); @unlink($tmp);
            respond(413, ['error' => 'Daten zu groß (über ' . (MAX_BYTES / 1048576) . ' MB)']);
        }
        if (strlen($head) < 65536) {
            $head .= substr($chunk, 0, 65536 - strlen($head));
        }
        $tail = substr($tail . $chunk, -64);
        if (fwrite($out, $chunk) === false) {
            fclose($out); @unlink($tmp);
            respond(500, ['error' => 'Speichern fehlgeschlagen (Speicherplatz?)']);
        }
    }
    fclose($out);
    if ($total === 0) {
        @unlink($tmp);
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            bodyTooLargeForPhp();
        }
        respond(400, ['error' => 'Keine Daten empfangen']);
    }
    if (substr($head, 0, 2) === "\x1f\x8b") {
        // gzip-komprimiert: einmal komplett entpackend durchlesen (prüft die Prüfsumme, braucht kaum Speicher)
        if (!function_exists('gzopen')) {
            @unlink($tmp);
            respond(415, ['error' => 'Komprimierte Projekte werden nicht unterstützt (PHP-Erweiterung zlib fehlt)']);
        }
        $gz = @gzopen($tmp, 'rb');
        $head = '';
        $tail = '';
        $plain = 0;
        $ok = (bool)$gz;
        while ($ok && !gzeof($gz)) {
            $chunk = gzread($gz, 1048576);
            if ($chunk === false) {
                $ok = false;
                break;
            }
            if ($chunk === '') {
                break;
            }
            $plain += strlen($chunk);
            if (strlen($head) < 65536) {
                $head .= substr($chunk, 0, 65536 - strlen($head));
            }
            $tail = substr($tail . $chunk, -64);
        }
        if ($gz) {
            gzclose($gz);
        }
        $ok = $ok && $plain > 0 && ltrim($head)[0] === '{' && substr(rtrim($tail), -1) === '}';
        if ($ok && $plain <= DECODE_LIMIT) {
            $data = json_decode((string)gzdecode((string)file_get_contents($tmp)), true);
            $ok = is_array($data) && isset($data['objects']) && is_array($data['objects']);
        }
    } else {
        // Grundprüfung: ein StackCAD-Projekt ist ein JSON-Objekt mit "objects"
        $ok = ltrim($head)[0] === '{' && substr(rtrim($tail), -1) === '}';
        if ($ok && $total <= DECODE_LIMIT) {
            $data = json_decode((string)file_get_contents($tmp), true);
            $ok = is_array($data) && isset($data['objects']) && is_array($data['objects']);
        }
    }
    if (!$ok) {
        @unlink($tmp);
        respond(400, ['error' => 'Ungültige Daten']);
    }
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        respond(500, ['error' => 'Speichern fehlgeschlagen']);
    }
    return $head;
}

/** Projektname aus dem Anfang der Daten (StackCAD schreibt "name" ganz vorne). */
function nameFromHead(string $head): string
{
    if (preg_match('/^\s*\{.{0,200}?"name"\s*:\s*("(?:[^"\\\\]|\\\\.){0,1000}")/s', $head, $m)) {
        $name = json_decode($m[1]);
        if (is_string($name) && trim($name) !== '') {
            return $name;
        }
    }
    return 'Unbenannt';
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
    if ($raw === '' && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        bodyTooLargeForPhp();
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['objects']) || !is_array($data['objects'])) {
        respond(400, ['error' => 'Ungültige Daten']);
    }
    return ['raw' => $raw, 'data' => $data];
}

/**
 * Liest Name und Vorschaubild einer Projekt-/Favoriten-Datei.
 * Große Dateien werden nicht komplett dekodiert (das bräuchte ein Vielfaches der
 * Dateigröße an Speicher), sondern nur ihr Anfang gelesen: StackCAD schreibt
 * "name" und "thumbnail" immer vor die Objektdaten.
 */
function readMeta(string $path): ?array
{
    $size = @filesize($path);
    if ($size === false || !is_readable($path)) {
        return null;
    }
    if ($size <= 3 * 1024 * 1024 && !isGzipFile($path)) {
        $data = json_decode((string)@file_get_contents($path), true);
        if (!is_array($data)) {
            return null;
        }
        return ['name' => $data['name'] ?? null, 'thumbnail' => $data['thumbnail'] ?? null];
    }

    $head = readHead($path, 2 * 1024 * 1024);
    if ($head === '') {
        return null;
    }
    $name = null;
    if (preg_match('/^\s*\{.{0,200}?"name"\s*:\s*("(?:[^"\\\\]|\\\\.){0,1000}")/s', $head, $m)) {
        $name = json_decode($m[1]);
    }
    $thumb = null;
    $pos = strpos($head, '"thumbnail":"');
    if ($pos !== false) {
        $start = $pos + strlen('"thumbnail":"');
        $end = strpos($head, '"', $start);
        if ($end !== false) {
            $thumb = substr($head, $start, $end - $start);
        }
    }
    return ['name' => $name, 'thumbnail' => $thumb];
}

/** Liste aller Projektdateien (.stackcad und ältere .json) eines Ordners (neueste zuerst) mit Name und Vorschaubild. */
function listDir(string $dir): array
{
    $files = array_merge(glob($dir . '/*.stackcad') ?: [], glob($dir . '/*.json') ?: []);
    usort($files, function ($a, $b) {
        return (int)@filemtime($b) <=> (int)@filemtime($a);
    });
    $list = [];
    foreach ($files as $path) {
        $meta = readMeta($path);
        if ($meta === null) {
            continue; // unlesbare oder kaputte Datei überspringen
        }
        $list[] = [
            'filename'  => basename($path),
            'name'      => cleanName(is_string($meta['name']) ? $meta['name'] : (string)preg_replace('/\.(json|stackcad)$/', '', basename($path))),
            'thumbnail' => cleanThumbnail($meta['thumbnail']),
        ];
    }
    return $list;
}

/**
 * Benennt ein Projekt um: schreibt den neuen Namen in die Datei (bei gzip entpackend/neu packend,
 * stückweise – auch für sehr große Projekte) und legt sie unter dem passenden Dateinamen ab.
 */
function renameProject(string $file, string $newName, bool $overwrite): string
{
    $src = resolveFile($file, PROJECT_DIR);
    if ($src === null || !is_file($src)) {
        respond(404, ['error' => 'Projekt nicht gefunden']);
    }
    $newName = trim($newName);
    if ($newName === '') {
        respond(400, ['error' => 'Name darf nicht leer sein']);
    }
    $gzip = isGzipFile($src);
    if ($gzip && !function_exists('gzopen')) {
        respond(415, ['error' => 'PHP-Erweiterung zlib fehlt']);
    }
    $target = PROJECT_DIR . '/' . safeFilename($newName, $gzip ? '.stackcad' : '.json');
    $other  = PROJECT_DIR . '/' . safeFilename($newName, $gzip ? '.json' : '.stackcad');
    $same   = realpath($target) !== false && realpath($target) === realpath($src);
    if (!$same && !$overwrite && (is_file($target) || is_file($other))) {
        respond(409, ['error' => 'Es gibt bereits ein Projekt mit diesem Namen']);
    }
    @set_time_limit(300);
    $in  = $gzip ? @gzopen($src, 'rb') : @fopen($src, 'rb');
    $tmp = @tempnam(PROJECT_DIR, 'upload_');
    $out = $tmp ? ($gzip ? @gzopen($tmp, 'wb6') : @fopen($tmp, 'wb')) : false;
    if (!$in || !$out) {
        respond(500, ['error' => 'Datei konnte nicht bearbeitet werden']);
    }
    $read  = $gzip ? 'gzread' : 'fread';
    $write = $gzip ? 'gzwrite' : 'fwrite';
    $eof   = $gzip ? 'gzeof' : 'feof';
    $close = $gzip ? 'gzclose' : 'fclose';
    // Anfang lesen und den ersten "name" ersetzen (StackCAD schreibt ihn ganz vorne)
    $head = '';
    while (strlen($head) < 65536 && !$eof($in)) {
        $chunk = $read($in, 65536 - strlen($head));
        if ($chunk === false || $chunk === '') {
            break;
        }
        $head .= $chunk;
    }
    $json = json_encode($newName, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $count = 0;
    $head = (string)preg_replace_callback('/^(\s*\{.{0,200}?"name"\s*:\s*)"(?:[^"\\\\]|\\\\.){0,1000}"/s',
        function ($m) use ($json) { return $m[1] . $json; }, $head, 1, $count);
    if ($count === 0) {
        $p = strpos($head, '{');
        if ($p === false || trim(substr($head, 0, $p)) !== '') {
            $close($in); $close($out); @unlink($tmp);
            respond(400, ['error' => 'Keine gültige Projektdatei']);
        }
        $rest = ltrim(substr($head, $p + 1));
        $head = substr($head, 0, $p + 1) . '"name":' . $json . ($rest !== '' && $rest[0] === '}' ? '' : ',') . substr($head, $p + 1);
    }
    $ok = $write($out, $head) !== false;
    while ($ok && !$eof($in)) {
        $chunk = $read($in, 1048576);
        if ($chunk === false) {
            $ok = false;
            break;
        }
        if ($chunk === '') {
            break;
        }
        $ok = $write($out, $chunk) !== false;
    }
    $close($in);
    $close($out);
    if (!$ok || !@rename($tmp, $target)) {
        @unlink($tmp);
        respond(500, ['error' => 'Umbenennen fehlgeschlagen']);
    }
    if (!$same && realpath($src) !== false) {
        @unlink($src);
    }
    if (is_file($other) && realpath($other) !== realpath($target)) {
        @unlink($other);
    }
    return basename($target);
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
        // erst in eine temporäre Datei streamen, dann unter dem Projektnamen ablegen
        $tmpTarget = PROJECT_DIR . '/.upload_' . bin2hex(random_bytes(6)) . '.part';
        $head      = saveStreamed($tmpTarget);
        $gzip      = isGzipFile($tmpTarget);
        $filename  = safeFilename(nameFromHead($head), $gzip ? '.stackcad' : '.json');
        if (!@rename($tmpTarget, PROJECT_DIR . '/' . $filename)) {
            @unlink($tmpTarget);
            respond(500, ['error' => 'Speichern fehlgeschlagen']);
        }
        // Ältere Fassung desselben Projekts im jeweils anderen Format entfernen (sonst doppelt in der Liste)
        $other = PROJECT_DIR . '/' . safeFilename(nameFromHead($head), $gzip ? '.json' : '.stackcad');
        if (is_file($other)) {
            @unlink($other);
        }
        respond(200, ['success' => true, 'filename' => $filename]);

    case 'list':
        ensureDir(PROJECT_DIR);
        respond(200, listDir(PROJECT_DIR));

    case 'delete':
        deleteIn(PROJECT_DIR);

    case 'rename':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(405, ['error' => 'POST erforderlich']);
        }
        $req = json_decode((string)file_get_contents('php://input', false, null, 0, 10000), true);
        if (!is_array($req) || !is_string($req['file'] ?? null) || !is_string($req['name'] ?? null)) {
            respond(400, ['error' => 'Ungültige Anfrage']);
        }
        $filename = renameProject($req['file'], $req['name'], !empty($req['overwrite']));
        respond(200, ['success' => true, 'filename' => $filename, 'name' => cleanName(trim($req['name']))]);

    // ---------------- Favoriten ----------------
    case 'fav_save':
        // Wie Projekte: gestreamt (auch sehr große Favoriten ohne viel Arbeitsspeicher), gzip oder JSON
        ensureDir(FAVORITE_DIR);
        $tmpTarget = FAVORITE_DIR . '/.upload_' . bin2hex(random_bytes(6)) . '.part';
        $head      = saveStreamed($tmpTarget);
        $ext       = isGzipFile($tmpTarget) ? '.stackcad' : '.json';
        $name      = nameFromHead($head);
        $base      = safeFilename($name === 'Unbenannt' ? 'Favorit' : $name, '');
        // Vorhandene Favoriten nie überschreiben: Name_2, Name_3, ... (über beide Formate hinweg)
        $taken = fn(string $b) => file_exists(FAVORITE_DIR . "/$b.json") || file_exists(FAVORITE_DIR . "/$b.stackcad");
        $final = $base;
        for ($i = 2; $taken($final); $i++) {
            $final = $base . '_' . $i;
        }
        if (!@rename($tmpTarget, FAVORITE_DIR . '/' . $final . $ext)) {
            @unlink($tmpTarget);
            respond(500, ['error' => 'Speichern fehlgeschlagen (Schreibrechte für Favoriten/?)']);
        }
        respond(200, ['success' => true, 'filename' => $final . $ext]);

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

    // ---------------- KI-Objekte ----------------
    case 'ai_status':
    case 'ai_settings':
    case 'ai_models':
    case 'ai_generate':
    case 'ai_job':
        require_once __DIR__ . '/lib/stackcad-ai.php';
        if ($action === 'ai_job') {
            respond(200, aiJobStatus((string)($_GET['id'] ?? '')));
        }
        if ($action === 'ai_status') {
            respond(200, aiStatus());
        }
        if ($action === 'ai_models') {
            $p = (string)($_GET['provider'] ?? '');
            if (!in_array($p, AI_PROVIDERS, true)) {
                respond(400, ['error' => 'Unbekannter Anbieter']);
            }
            respond(200, ['models' => aiListModels($p)]);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            respond(405, ['error' => 'POST erforderlich']);
        }
        $req = json_decode((string)file_get_contents('php://input', false, null, 0, 24 * 1024 * 1024), true);   // mit bis zu 4 Fotos
        if (!is_array($req)) {
            respond(400, ['error' => 'Ungültige Anfrage']);
        }
        respond(200, $action === 'ai_settings' ? aiSaveSettings($req) : aiGenerate($req));

    default:
        respond(400, ['error' => 'Unbekannte Aktion']);
}
