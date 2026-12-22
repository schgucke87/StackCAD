<?php
/**
 * StackCAD – KI-Objekte per Text-Prompt (ChatGPT, Gemini, lokal über Ollama oder Open WebUI).
 *
 * Wird nur von api.php eingebunden (Aktionen ai_status, ai_settings, ai_models, ai_generate).
 * Die API-Schlüssel liegen in data/ai-settings.json (Ordner per Webserver gesperrt) und werden
 * nie an den Browser zurückgegeben – nur die letzten vier Zeichen zur Kontrolle.
 *
 * Alle Anbieter bekommen dieselbe Anleitung und dasselbe JSON-Schema: einen Bauplan aus
 * StackCAD-Grundformen. Die Antwort wird hier zusätzlich geprüft und bereinigt.
 */

declare(strict_types=1);

const AI_DATA_DIR      = __DIR__ . '/../data';
const AI_SETTINGS_FILE = AI_DATA_DIR . '/ai-settings.json';
const AI_USAGE_FILE    = AI_DATA_DIR . '/ai-usage.json';
const AI_FX_FILE       = AI_DATA_DIR . '/fx-usd-eur.json';
const AI_JOB_DIR       = AI_DATA_DIR . '/jobs';            // laufende KI-Aufträge (Hintergrund, Abfrage per ai_job)
const AI_ECB_URL       = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';
const AI_PROVIDERS     = ['openai', 'gemini', 'ollama', 'openwebui'];
const AI_LOCAL         = ['ollama', 'openwebui'];          // eigener Server: Adresse statt Cloud, kostenlos, kein Tageslimit
const AI_LOCAL_OUT     = 10000;                            // Antwortlänge lokal in Tokens (Voreinstellung, in den Einstellungen änderbar)
const AI_LOCAL_OUT_MIN = 2000;
const AI_LOCAL_OUT_MAX = 32000;
const AI_LOCAL_PROMPT  = 4096;                             // Platz für Anleitung (~1,5k), Wunsch, Bezugsobjekte und Foto
const AI_MAX_PARTS     = 200;
const AI_MAX_IMAGES    = 4;                                // Fotos je Anfrage
const AI_TIMEOUT_DEFAULT = 30;                               // Minuten je KI-Erzeugung (Einstellung „Zeitlimit“)
const AI_TIMEOUT_MIN     = 1;
const AI_TIMEOUT_MAX     = 120;

// Preise trägt der Nutzer selbst ein (US-Dollar je 1 Mio. Tokens; sie ändern sich häufig).
const AI_DEFAULT_MODELS = ['openai' => '', 'gemini' => '', 'ollama' => '', 'openwebui' => ''];
const AI_DEFAULT_URLS   = ['ollama' => '', 'openwebui' => ''];

// ---------------------------------------------------------------------------------------------
// Einstellungen und Verbrauch (JSON-Dateien, mit Dateisperre)
// ---------------------------------------------------------------------------------------------
function aiEnsureDataDir(): void
{
    if (!is_dir(AI_DATA_DIR) && !@mkdir(AI_DATA_DIR, 0770, true)) {
        respond(500, ['error' => 'Ordner data/ konnte nicht angelegt werden (Schreibrechte?)']);
    }
    // Zusätzlicher Schutz für Apache (nginx sperrt den Ordner über die Konfiguration)
    $ht = AI_DATA_DIR . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
    }
}

function aiReadJson(string $file, array $default): array
{
    if (!is_file($file)) {
        return $default;
    }
    $data = json_decode((string)@file_get_contents($file), true);
    return is_array($data) ? array_replace_recursive($default, $data) : $default;
}

function aiWriteJson(string $file, array $data): void
{
    aiEnsureDataDir();
    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false
        || !@rename($tmp, $file)) {
        respond(500, ['error' => 'Einstellungen konnten nicht gespeichert werden (Schreibrechte für data/?)']);
    }
    @chmod($file, 0600);
}

/** Zeitgrenze für eine KI-Erzeugung in Sekunden (in den Einstellungen in Minuten anpassbar) */
function aiTimeout(array $s): int
{
    return 60 * max(AI_TIMEOUT_MIN, min(AI_TIMEOUT_MAX, (int)($s['timeoutMin'] ?? AI_TIMEOUT_DEFAULT)));
}

/** Antwortlänge lokaler Modelle (Tokens, inkl. Nachdenken); Kontext = Antwort + Platz für die Anleitung */
function aiLocalOut(array $s): int
{
    return max(AI_LOCAL_OUT_MIN, min(AI_LOCAL_OUT_MAX, (int)($s['localOut'] ?? AI_LOCAL_OUT)));
}

function aiSettings(): array
{
    $default = ['dailyLimit' => 50, 'active' => 'openai', 'usdEur' => null, 'timeoutMin' => AI_TIMEOUT_DEFAULT, 'localOut' => AI_LOCAL_OUT, 'providers' => []];
    foreach (AI_PROVIDERS as $p) {
        $default['providers'][$p] = ['key' => '', 'model' => AI_DEFAULT_MODELS[$p], 'priceIn' => null, 'priceOut' => null, 'url' => AI_DEFAULT_URLS[$p] ?? '', 'think' => false];
    }
    $s = aiReadJson(AI_SETTINGS_FILE, $default);
    // Nicht (mehr) unterstützte Anbieter aus älteren Einstellungen ignorieren (z. B. früher hinterlegtes Claude)
    $s['providers'] = array_intersect_key($s['providers'], array_flip(AI_PROVIDERS));
    if (!in_array($s['active'], AI_PROVIDERS, true)) {
        $s['active'] = AI_PROVIDERS[0];
    }
    return $s;
}

/** Schlüssel: gespeicherter Wert, sonst Umgebungsvariable des Containers */
function aiKey(array $settings, string $provider): string
{
    $key = (string)($settings['providers'][$provider]['key'] ?? '');
    if ($key !== '') {
        return $key;
    }
    $env = ['openai' => 'OPENAI_API_KEY', 'gemini' => 'GEMINI_API_KEY', 'ollama' => 'OLLAMA_API_KEY', 'openwebui' => 'OPENWEBUI_API_KEY'][$provider];
    return (string)(getenv($env) ?: '');
}

/** Einsatzbereit? Cloud: Schlüssel nötig. Ollama: Adresse genügt. Open WebUI: Adresse + API-Schlüssel. */
function aiConfigured(array $settings, string $provider): bool
{
    if (!in_array($provider, AI_LOCAL, true)) {
        return aiKey($settings, $provider) !== '';
    }
    $url = (string)($settings['providers'][$provider]['url'] ?? '');
    return $url !== '' && ($provider === 'ollama' || aiKey($settings, $provider) !== '');
}

function aiBaseUrl(array $settings, string $provider): string
{
    return rtrim((string)($settings['providers'][$provider]['url'] ?? ''), '/');
}

function aiPrices(array $settings, string $provider, string $model): ?array
{
    $p = $settings['providers'][$provider] ?? [];
    if (is_numeric($p['priceIn'] ?? null) && is_numeric($p['priceOut'] ?? null)) {
        return [(float)$p['priceIn'], (float)$p['priceOut']];
    }
    return null;
}

function aiUsage(): array
{
    return aiReadJson(AI_USAGE_FILE, ['days' => [], 'months' => []]);
}

// ---------------------------------------------------------------------------------------------
// Umrechnung US-Dollar -> Euro: fester Kurs aus den Einstellungen, sonst Tageskurs der EZB
// (einmal am Tag abgerufen und in data/ zwischengespeichert). Abgerechnet wird weiter in Dollar.
// ---------------------------------------------------------------------------------------------
/** Kurs aus dem EZB-Referenzkurs-XML (1 EUR = x USD) -> Euro je Dollar */
function aiParseEcb(string $xml): ?array
{
    if (!preg_match("/currency=['\"]USD['\"]\s+rate=['\"]([0-9.]+)['\"]/", $xml, $m) || (float)$m[1] <= 0) {
        return null;
    }
    $date = preg_match("/time=['\"](\d{4}-\d{2}-\d{2})['\"]/", $xml, $d) ? $d[1] : date('Y-m-d');
    return ['rate' => round(1 / (float)$m[1], 6), 'date' => $date];
}

function aiFx(array $settings): ?array
{
    if (is_numeric($settings['usdEur'] ?? null) && (float)$settings['usdEur'] > 0) {
        return ['rate' => (float)$settings['usdEur'], 'source' => 'manuell', 'date' => null];
    }
    $cache = is_file(AI_FX_FILE) ? json_decode((string)@file_get_contents(AI_FX_FILE), true) : null;
    $fresh = is_array($cache) && ($cache['fetched'] ?? 0) > time() - 12 * 3600;
    if (!$fresh && function_exists('curl_init')) {
        $ch = curl_init(AI_ECB_URL);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
        $xml = curl_exec($ch);
        $ok = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($ch);
        $parsed = $ok && is_string($xml) ? aiParseEcb($xml) : null;
        if ($parsed) {
            $cache = $parsed + ['fetched' => time()];
        } elseif (is_array($cache)) {
            $cache['fetched'] = time() - 11 * 3600;   // Fehlschlag: in einer Stunde erneut versuchen, so lange alten Kurs nutzen
        }
        if (is_array($cache)) {
            aiEnsureDataDir();
            @file_put_contents(AI_FX_FILE, json_encode($cache), LOCK_EX);
        }
    }
    return is_array($cache) && ($cache['rate'] ?? 0) > 0 ? ['rate' => (float)$cache['rate'], 'source' => 'EZB', 'date' => $cache['date'] ?? null] : null;
}

function aiStatus(): array
{
    $s = aiSettings();
    $u = aiUsage();
    $today = date('Y-m-d');
    $month = date('Y-m');
    $out = ['dailyLimit' => (int)$s['dailyLimit'], 'usedToday' => (int)($u['days'][$today] ?? 0), 'active' => $s['active'],
        'usdEur' => $s['usdEur'], 'fx' => aiFx($s), 'timeoutMin' => intdiv(aiTimeout($s), 60), 'localOut' => aiLocalOut($s), 'providers' => []];
    foreach (AI_PROVIDERS as $p) {
        $key = aiKey($s, $p);
        $ps = $s['providers'][$p];
        $m = $u['months'][$month][$p] ?? ['requests' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0, 'costKnown' => true];
        $out['providers'][$p] = [
            'local'      => in_array($p, AI_LOCAL, true),
            'configured' => aiConfigured($s, $p),
            'url'        => (string)($ps['url'] ?? ''),
            'think'      => !empty($ps['think']),
            'hasKey'   => $key !== '',
            'keyHint'  => $key !== '' ? '…' . substr($key, -4) : '',
            'fromEnv'  => $key !== '' && (string)$ps['key'] === '',
            'model'    => (string)$ps['model'],
            'priceIn'  => $ps['priceIn'],
            'priceOut' => $ps['priceOut'],
            'month'    => $m,
        ];
    }
    return $out;
}

function aiSaveSettings(array $req): array
{
    $s = aiSettings();
    if (array_key_exists('usdEur', $req)) {
        $v = $req['usdEur'];
        $s['usdEur'] = ($v === null || $v === '' || (float)$v <= 0) ? null : min(10.0, (float)$v);
    }
    if (isset($req['dailyLimit'])) {
        $s['dailyLimit'] = max(0, min(100000, (int)$req['dailyLimit']));
    }
    if (isset($req['localOut'])) {
        $s['localOut'] = max(AI_LOCAL_OUT_MIN, min(AI_LOCAL_OUT_MAX, (int)$req['localOut']));
    }
    if (isset($req['timeoutMin'])) {
        $s['timeoutMin'] = max(AI_TIMEOUT_MIN, min(AI_TIMEOUT_MAX, (int)$req['timeoutMin']));
    }
    if (isset($req['active']) && in_array($req['active'], AI_PROVIDERS, true)) {
        $s['active'] = $req['active'];
    }
    $p = $req['provider'] ?? null;
    if ($p !== null) {
        if (!in_array($p, AI_PROVIDERS, true)) {
            respond(400, ['error' => 'Unbekannter Anbieter']);
        }
        if (!empty($req['removeKey'])) {
            $s['providers'][$p]['key'] = '';
        } elseif (isset($req['apiKey']) && is_string($req['apiKey']) && trim($req['apiKey']) !== '') {
            $s['providers'][$p]['key'] = trim($req['apiKey']);
        }
        if (isset($req['model']) && is_string($req['model'])) {
            $s['providers'][$p]['model'] = substr(trim($req['model']), 0, 120);
        }
        if (array_key_exists('think', $req) && $p === 'ollama') {
            $s['providers'][$p]['think'] = !empty($req['think']);
        }
        if (isset($req['url']) && is_string($req['url']) && in_array($p, AI_LOCAL, true)) {
            $url = rtrim(trim($req['url']), '/');
            if ($url !== '' && !preg_match('#^https?://[^\s/]+(:\d+)?(/[^\s]*)?$#i', $url)) {
                respond(400, ['error' => 'Adresse bitte als http://… bzw. https://… angeben, z. B. http://192.168.1.50:11434']);
            }
            $s['providers'][$p]['url'] = $url;
        }
        foreach (['priceIn', 'priceOut'] as $f) {
            if (array_key_exists($f, $req)) {
                $v = $req[$f];
                $s['providers'][$p][$f] = ($v === null || $v === '') ? null : max(0.0, (float)$v);
            }
        }
    }
    aiWriteJson(AI_SETTINGS_FILE, $s);
    return aiStatus();
}

/** Tageslimit prüfen und Anfrage zählen (vor dem Aufruf, damit Fehlversuche auch zählen) */
function aiCountRequest(array $settings, bool $applyLimit = true): void
{
    aiEnsureDataDir();
    $fh = @fopen(AI_USAGE_FILE, 'c+');
    if (!$fh) {
        respond(500, ['error' => 'Verbrauchsdatei nicht schreibbar (data/)']);
    }
    flock($fh, LOCK_EX);
    $u = json_decode((string)stream_get_contents($fh), true) ?: ['days' => [], 'months' => []];
    $today = date('Y-m-d');
    $used = (int)($u['days'][$today] ?? 0);
    $limit = (int)$settings['dailyLimit'];
    if ($applyLimit && $limit > 0 && $used >= $limit) {
        flock($fh, LOCK_UN); fclose($fh);
        respond(429, ['error' => "Tageslimit erreicht ($limit Anfragen). Im KI-Einstellungsdialog änderbar."]);
    }
    $u['days'] = array_filter($u['days'] ?? [], fn($k) => $k >= date('Y-m-d', strtotime('-40 days')), ARRAY_FILTER_USE_KEY);
    $u['days'][$today] = $used + 1;
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($u, JSON_PRETTY_PRINT));
    flock($fh, LOCK_UN); fclose($fh);
}

function aiRecordUsage(string $provider, int $in, int $out, ?float $cost): void
{
    $fh = @fopen(AI_USAGE_FILE, 'c+');
    if (!$fh) {
        return;
    }
    flock($fh, LOCK_EX);
    $u = json_decode((string)stream_get_contents($fh), true) ?: ['days' => [], 'months' => []];
    $month = date('Y-m');
    $m = $u['months'][$month][$provider] ?? ['requests' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0, 'costKnown' => true];
    $m['requests']++;
    $m['inputTokens'] += $in;
    $m['outputTokens'] += $out;
    if ($cost === null) {
        $m['costKnown'] = false;
    } else {
        $m['cost'] = round($m['cost'] + $cost, 6);
    }
    $u['months'][$month][$provider] = $m;
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($u, JSON_PRETTY_PRINT));
    flock($fh, LOCK_UN); fclose($fh);
}

// ---------------------------------------------------------------------------------------------
// Bauplan: Schema und Anleitung (für alle Anbieter gleich)
// ---------------------------------------------------------------------------------------------
/** JSON-Schema der Antwort: flache Felder je Teil (wie in vis-3d) – für alle Anbieter gleich, „strict“-tauglich */
const AI_SHAPES = ['box', 'cylinder', 'sphere', 'hemisphere', 'cone', 'pyramid', 'polygon', 'wedge', 'roof', 'roundRoof', 'torus'];
function aiSchema(): array
{
    $num = ['type' => 'number'];
    $str = ['type' => 'string'];
    return [
        'type' => 'object',
        'properties' => [
            'name'  => $str,
            'note'  => $str,
            'parts' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => $str, 'shape' => ['type' => 'string', 'enum' => AI_SHAPES], 'hole' => ['type' => 'boolean'],
                        'color' => $str, 'group' => $str,
                        'x' => $num, 'y' => $num, 'z' => $num, 'width' => $num, 'height' => $num, 'depth' => $num,
                        'rotX' => $num, 'rotY' => $num, 'rotZ' => $num, 'sides' => ['type' => 'integer'],
                    ],
                    'required' => ['name', 'shape', 'hole', 'color', 'group', 'x', 'y', 'z', 'width', 'height', 'depth', 'rotX', 'rotY', 'rotZ', 'sides'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'required' => ['name', 'note', 'parts'],
        'additionalProperties' => false,
    ];
}

function aiSystemPrompt(): string
{
    return <<<'TXT'
Du entwirfst Objekte für die 3D-CAD-App StackCAD (3D-Druck), aufgebaut aus einfachen Grundformen wie in Tinkercad. Antworte ausschließlich mit JSON nach dem vorgegebenen Schema.

Koordinatensystem und Einheiten:
- Alle Längen in Millimetern, Winkel in Grad.
- Y zeigt nach oben; die Bauplatte ist y = 0. Das Objekt steht mittig auf x = 0, z = 0. Seine Vorderseite zeigt nach +Z (zum Betrachter), die Rückseite liegt bei −Z, die rechte Seite bei +X.
- x, y, z ist der MITTELPUNKT des umgebenden Quaders eines Teils; width (X), height (Y), depth (Z) sind seine Maße vor der Drehung. Ein Teil, das auf der Platte steht, hat y = height / 2.
- Drehung um den Mittelpunkt des Teils (Euler-Winkel, Reihenfolge XYZ). Möglichst nur um eine Achse drehen, meist gar nicht.

Grundformen (jede füllt ihren umgebenden Quader genau aus):
- box: Quader.
- cylinder: Achse entlang Y (stehend), width = depth = Durchmesser. Für eine liegende Stange um 90° um X oder Z drehen.
- sphere: Kugel/Ellipsoid; width = height = depth für eine Kugel.
- hemisphere: Halbkugel, flache Seite unten, Kuppel oben.
- cone: Kegel, Spitze oben (+Y), Grundfläche unten.
- pyramid: vierseitige Pyramide, Spitze oben.
- polygon: stehendes Prisma mit `sides` Seiten (z. B. 6 = Sechskant für Muttern); width = depth = Durchmesser.
- wedge: Keil/Rampe entlang X: volle Höhe links (−X), fällt nach rechts (+X) auf 0 ab; durchgehend in Z.
- roof: dreieckiges Prisma (Satteldach), First oben in der Mitte, verläuft entlang Z.
- roundRoof: halber liegender Zylinder entlang Z, flache Seite unten, Wölbung oben (für abgerundete Oberkanten).
- torus: Ring, steht aufrecht in der X/Y-Ebene (Loch zeigt nach vorne); width = height = Außendurchmesser, depth = Ringdicke. Für einen liegenden Ring um 90° um X drehen.
- `sides` nur für polygon (3–64), sonst 0.

Bohrungen: Ein Teil mit "hole": true wird aus den Festkörpern ausgeschnitten, die DENSELBEN nicht-leeren "group"-Wert haben (z. B. Gehäuse mit Innenraum, Schraubenlöcher in einer Platte, Kabeldurchführung). Bohrungen ohne group wirken nicht. Für gewöhnliche Teile group = "" (leerer Text). Lass Bohrungen ca. 0,5 mm über die Oberfläche hinausragen, damit sauber durchgeschnitten wird. Bohrungen bekommen die Farbe #94a3b8.

Richtlinien:
- Realistische Maße; genannte Maße genau einhalten. Fehlen Maße, sinnvolle Werte wählen und in note nennen.
- Wandstärken mindestens 1,2 mm. Schraubenlöcher: M3 = 3,4 mm, M4 = 4,5 mm, M5 = 5,5 mm Durchmesser.
- JSON kompakt ausgeben (keine Einrückungen, keine Leerzeilen) – spart Platz für mehr Teile.
- So wenige Teile wie für ein erkennbares Modell nötig: meist 3–40, höchstens 80. Teile sollen sich berühren oder leicht überlappen, damit das Objekt geschlossen ist – nichts schwebt.
- Farben als #rrggbb. Jedes Teil bekommt einen kurzen deutschen Namen.
- name: kurzer deutscher Name des Objekts; note: ein bis zwei Sätze, was du gebaut hast und welche Maße du angenommen hast.
- Werden Bezugsobjekte mitgeliefert, plane die neuen Teile passend dazu in denselben Koordinaten; gib die Bezugsobjekte selbst nicht noch einmal aus.
- Ist ein Wunsch mit Grundformen nicht sinnvoll darstellbar, baue eine vereinfachte Version und erkläre das in note.
TXT;
}

/**
 * Angehängte Fotos prüfen: images = [{mime, data(base64)}, …] (bis AI_MAX_IMAGES), ältere Clients: image = {…}.
 * Ergebnis: Liste bereinigter Fotos oder null
 */
function aiCleanImages(array $req): ?array
{
    $list = is_array($req['images'] ?? null) ? array_values($req['images']) : (isset($req['image']) ? [$req['image']] : []);
    if (count($list) > AI_MAX_IMAGES) {
        respond(400, ['error' => 'Höchstens ' . AI_MAX_IMAGES . ' Fotos pro Anfrage.']);
    }
    $out = []; $total = 0;
    foreach ($list as $img) {
        $c = aiCleanImage($img);
        if ($c) {
            $total += strlen($c['data']);
            $out[] = $c;
        }
    }
    if ($total > 16 * 1024 * 1024) {
        respond(400, ['error' => 'Die Fotos sind zusammen zu groß (höchstens ca. 12 MB).']);
    }
    return $out ?: null;
}

/** Ein Foto prüfen: {mime, data(base64)} -> bereinigt oder null */
function aiCleanImage($img): ?array
{
    if (!is_array($img) || !is_string($img['data'] ?? null) || $img['data'] === '') {
        return null;
    }
    $mime = (string)($img['mime'] ?? '');
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        respond(400, ['error' => 'Foto bitte als JPEG, PNG oder WebP anhängen.']);
    }
    if (strlen($img['data']) > 8 * 1024 * 1024 || !preg_match('/^[A-Za-z0-9+\/]+=*$/', $img['data'])) {
        respond(400, ['error' => 'Das Foto ist zu groß oder beschädigt.']);
    }
    return ['mime' => $mime, 'data' => $img['data']];
}

/** Nachrichteninhalt im OpenAI-Format: reiner Text oder Text + Fotos */
function aiOpenAIContent(string $text, ?array $imgs)
{
    if (!$imgs) {
        return $text;
    }
    $c = [['type' => 'text', 'text' => $text]];
    foreach ($imgs as $img) {
        $c[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $img['mime'] . ';base64,' . $img['data']]];
    }
    return $c;
}

/** Meldet ein Anbieter, dass das Modell keine Bilder versteht, einen verständlichen Hinweis geben */
function aiVisionHint(RuntimeException $e, ?array $img, string $examples): RuntimeException
{
    if ($img && preg_match('/image|vision|multimodal|bild/i', $e->getMessage())) {
        return new RuntimeException('Das gewählte Modell kann keine Fotos verarbeiten. Bitte ein Modell mit Bildverständnis wählen' . ($examples ? " (z. B. $examples)" : '') . ' oder das Foto entfernen.');
    }
    return $e;
}

function aiUserText(string $prompt, array $context, int $images = 0): string
{
    $text = "Aufgabe: " . $prompt;
    if ($context) {
        $lines = [];
        foreach (array_slice($context, 0, 50) as $c) {
            $lines[] = sprintf('- „%s“ (%s): width %.1f × height %.1f × depth %.1f mm, Mittelpunkt x %.1f, y %.1f, z %.1f%s',
                substr((string)($c['name'] ?? 'Objekt'), 0, 80), substr((string)($c['shape'] ?? '?'), 0, 30),
                (float)($c['size']['x'] ?? 0), (float)($c['size']['y'] ?? 0), (float)($c['size']['z'] ?? 0),
                (float)($c['center']['x'] ?? 0), (float)($c['center']['y'] ?? 0), (float)($c['center']['z'] ?? 0),
                !empty($c['hole']) ? ', Bohrung' : '');
        }
        $text .= "\n\nBezugsobjekte (bereits vorhanden, Außenmaße):\n" . implode("\n", $lines);
    }
    if ($images > 1) {
        $text .= "\n\n{$images} Fotos sind angehängt (in dieser Reihenfolge: Foto 1 bis {$images}). Sie zeigen dasselbe Objekt bzw. Teile davon "
            . "aus verschiedenen Blickwinkeln oder als Detail. Kombiniere die Ansichten zu EINEM stimmigen Modell: Form und Aufbau aus allen Fotos, "
            . "Proportionen möglichst aus frontalen Ansichten. Bezieht sich die Aufgabe auf ein bestimmtes Foto (z. B. „Foto 2“), beachte das. "
            . "Maße aus der Aufgabe haben Vorrang; fehlen sie, schätze realistische Größen (z. B. anhand bekannter Gegenstände im Bild) "
            . "und nenne die angenommenen Maße in note.";
    } elseif ($images === 1) {
        $text .= "\n\nEin Foto ist angehängt. Nutze es als Vorlage für Form, Aufbau und Proportionen des Objekts. "
            . "Maße aus der Aufgabe haben Vorrang; fehlen sie, schätze realistische Größen (z. B. anhand bekannter Gegenstände im Bild) "
            . "und nenne die angenommenen Maße in note.";
    }
    return $text;
}

/** Antwort prüfen und bereinigen – egal welcher Anbieter sie geliefert hat */
function aiCleanPlan($plan): array
{
    if (!is_array($plan) || !is_array($plan['parts'] ?? null)) {
        throw new RuntimeException('Die KI hat keinen gültigen Bauplan geliefert.');
    }
    $num = fn($v, $d = 0.0, $min = -10000.0, $max = 10000.0) => is_numeric($v) && is_finite((float)$v) ? max($min, min($max, (float)$v)) : $d;
    $size = fn($v) => $num($v, 10.0, 0.05, 5000.0);
    $parts = [];
    foreach (array_slice($plan['parts'], 0, AI_MAX_PARTS) as $p) {
        if (!is_array($p) || !in_array($p['shape'] ?? '', AI_SHAPES, true)) {
            continue;
        }
        $color = is_string($p['color'] ?? null) && preg_match('/^#?[0-9a-fA-F]{6}$/', $p['color']) ? '#' . ltrim($p['color'], '#') : '#3b82f6';
        $parts[] = [
            'shape'  => $p['shape'],
            'name'   => substr(trim((string)($p['name'] ?? '')), 0, 80) ?: $p['shape'],
            'hole'   => ($p['hole'] ?? false) === true,
            'color'  => $color,
            'group'  => substr(trim((string)($p['group'] ?? '')), 0, 40),
            'x' => $num($p['x'] ?? null), 'y' => $num($p['y'] ?? null), 'z' => $num($p['z'] ?? null),
            'width' => $size($p['width'] ?? null), 'height' => $size($p['height'] ?? null), 'depth' => $size($p['depth'] ?? null),
            'rotX' => $num($p['rotX'] ?? null, 0, -360, 360), 'rotY' => $num($p['rotY'] ?? null, 0, -360, 360), 'rotZ' => $num($p['rotZ'] ?? null, 0, -360, 360),
            'sides'  => max(3, min(64, (int)$num($p['sides'] ?? 6, 6))),
        ];
    }
    if (!array_filter($parts, fn($p) => !$p['hole'])) {
        throw new RuntimeException('Die KI hat kein brauchbares Modell geliefert – bitte die Beschreibung präzisieren.');
    }
    return [
        'name'  => substr(trim((string)($plan['name'] ?? '')), 0, 80) ?: 'KI-Objekt',
        'note'  => substr(trim((string)($plan['note'] ?? '')), 0, 600) . (!empty($plan['_truncated'])
            ? ' ⚠ Die KI-Antwort war zu lang und wurde abgeschnitten – übernommen wurden ' . count($parts) . ' vollständige Teile. Für mehr Details den Wunsch aufteilen oder ein größeres Modell wählen.' : ''),
        'parts' => $parts,
    ];
}

// ---------------------------------------------------------------------------------------------
// Anbieter
// ---------------------------------------------------------------------------------------------
function aiHttp(string $method, string $url, array $headers, ?array $body = null, int $timeout = 240): array
{
    $ch = curl_init($url);
    $h = ['Content-Type: application/json'];
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $h,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('Anbieter nicht erreichbar (Adresse und Port prüfen – muss vom Webserver aus erreichbar sein): ' . $err);
    }
    $data = json_decode((string)$raw, true);
    return [$status, is_array($data) ? $data : null, (string)$raw];
}

function aiHttpError(string $who, int $status, ?array $data, string $raw): RuntimeException
{
    $msg = $data['error']['message'] ?? (is_string($data['error'] ?? null) ? $data['error'] : null)
        ?? (is_string($data['detail'] ?? null) ? $data['detail'] : null) ?? substr(strip_tags($raw), 0, 200);
    $msg = trim(preg_replace('/\s+/', ' ', (string)$msg));
    $hint = $status === 401 || $status === 403 ? ' – API-Schlüssel prüfen' : ($status === 429 ? ' – Anbieter-Limit oder Guthaben erschöpft' : '');
    if (in_array($status, [502, 504, 524], true) && preg_match('/openresty|nginx|cloudflare|gateway/i', $raw)) {
        $hint = ' – ein Reverse-Proxy vor dem Anbieter hat das Warten abgebrochen. Abhilfe: interne Adresse (z. B. http://192.168.x.x:3000) eintragen oder im Proxy „proxy_read_timeout“ erhöhen';
    }
    return new RuntimeException("$who: HTTP $status – $msg$hint");
}

function aiCallOpenAI(string $key, string $model, string $userText, ?array $img = null, int $timeout = 600): array
{
    [$status, $data, $raw] = aiHttp('POST', 'https://api.openai.com/v1/chat/completions', ['Authorization' => 'Bearer ' . $key], [
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => aiSystemPrompt()],
            ['role' => 'user', 'content' => aiOpenAIContent($userText, $img)],
        ],
        'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'stackcad_bauplan', 'strict' => true, 'schema' => aiSchema()]],
        'max_completion_tokens' => 16000,
    ], $timeout);
    if ($status !== 200 || !$data) {
        throw aiVisionHint(aiHttpError('ChatGPT', $status, $data, $raw), $img, '');
    }
    $choice = $data['choices'][0] ?? [];
    if (!empty($choice['message']['refusal'])) {
        throw new RuntimeException('ChatGPT hat die Anfrage abgelehnt: ' . $choice['message']['refusal']);
    }
    $text = (string)($choice['message']['content'] ?? '');
    return ['plan' => ($choice['finish_reason'] ?? '') === 'length' ? aiSalvagePlan($text) : json_decode($text, true),
        'in' => (int)($data['usage']['prompt_tokens'] ?? 0), 'out' => (int)($data['usage']['completion_tokens'] ?? 0), 'model' => (string)($data['model'] ?? $model)];
}

/** Gemini nimmt ein OpenAPI-artiges Schema: dasselbe, nur ohne additionalProperties (wie in vis-3d) */
function aiGeminiSchema($s)
{
    if (!is_array($s)) {
        return $s;
    }
    $out = [];
    foreach ($s as $k => $v) {
        if ($k !== 'additionalProperties') {
            $out[$k] = aiGeminiSchema($v);
        }
    }
    return $out;
}

function aiCallGemini(string $key, string $model, string $userText, ?array $img = null, int $timeout = 600): array
{
    $model = preg_replace('#^models/#', '', $model);
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
    $base = [
        'systemInstruction' => ['parts' => [['text' => aiSystemPrompt()]]],
        'contents' => [['role' => 'user', 'parts' => array_merge([['text' => $userText]],
            array_map(fn($i) => ['inlineData' => ['mimeType' => $i['mime'], 'data' => $i['data']]], $img ?? []))]],
    ];
    // Wie in vis-3d: responseSchema ohne Längenbegrenzung (bei Gemini 2.5 zählen die internen Denk-Tokens mit –
    // eine Grenze schneidet Antworten ab). Bei Ablehnung: neueres Schema-Feld, zuletzt nur „JSON“.
    $variants = [
        ['responseMimeType' => 'application/json', 'responseSchema' => aiGeminiSchema(aiSchema())],
        ['responseMimeType' => 'application/json', 'responseJsonSchema' => aiSchema()],
        ['responseMimeType' => 'application/json'],
    ];
    $last = null;
    foreach ($variants as $i => $gen) {
        $body = $base + ['generationConfig' => $gen];
        if ($i === 2) {
            $body['contents'][0]['parts'][0]['text'] .= "\n\nJSON-Schema der Antwort:\n" . json_encode(aiSchema(), JSON_UNESCAPED_UNICODE);
        }
        [$status, $data, $raw] = aiHttp('POST', $url, ['x-goog-api-key' => $key], $body, $timeout);
        if ($status === 400 && $i < 2) {
            $last = [$status, $data, $raw];
            continue;
        }
        if ($status !== 200 || !$data) {
            throw aiHttpError('Gemini', $status, $data, $raw);
        }
        $cand = $data['candidates'][0] ?? null;
        if (!$cand) {
            $why = $data['promptFeedback']['blockReason'] ?? 'keine Antwort';
            throw new RuntimeException("Gemini hat die Anfrage abgelehnt ($why).");
        }
        $text = '';
        foreach ($cand['content']['parts'] ?? [] as $part) {
            $text .= (string)($part['text'] ?? '');
        }
        $text = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/', '', $text);
        return ['plan' => ($cand['finishReason'] ?? '') === 'MAX_TOKENS' ? aiSalvagePlan($text) : json_decode((string)$text, true),
            'in' => (int)($data['usageMetadata']['promptTokenCount'] ?? 0), 'out' => (int)($data['usageMetadata']['candidatesTokenCount'] ?? 0) + (int)($data['usageMetadata']['thoughtsTokenCount'] ?? 0),
            'model' => (string)($data['modelVersion'] ?? $model)];
    }
    throw aiHttpError('Gemini', $last[0], $last[1], $last[2]);
}

/** JSON aus einer Modellantwort holen – kleine Modelle umrahmen es gern mit ```json … ``` oder <think> … </think> */
function aiJsonFromText(string $text)
{
    $text = aiStripReasoning($text);
    $text = trim(preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/', '', (string)$text));
    $data = json_decode($text, true);
    if (!is_array($data) && preg_match('/\{.*\}/s', $text, $m)) {
        $data = json_decode($m[0], true);   // Text vor/nach dem JSON ignorieren
    }
    return $data;
}

/**
 * Abgeschnittene Antwort (Token-Grenze erreicht) retten: bis zum letzten vollständigen Teil kürzen, offene
 * Klammern schließen, doppelte Teile (Wiederholungsschleife kleiner Modelle) entfernen. Ergebnis trägt „_truncated“.
 */
function aiSalvagePlan(string $text, array $diag = [])
{
    $orig = $text;
    $thinkText = preg_match_all('#<think>(.*?)(</think>|$)#s', $text, $mm) ? implode('', $mm[1]) : '';
    $text = aiStripReasoning($text);
    $start = strpos($text, '{');
    if ($start === false) {
        throw aiTruncatedError($orig, $diag + ['thinkChars' => strlen($thinkText)], false);
    }
    $text = substr($text, $start);
    $stack = []; $inStr = false; $esc = false; $cuts = [];
    $n = strlen($text);
    for ($i = 0; $i < $n; $i++) {
        $c = $text[$i];
        if ($inStr) {
            if ($esc) { $esc = false; } elseif ($c === '\\') { $esc = true; } elseif ($c === '"') { $inStr = false; }
            continue;
        }
        if ($c === '"') { $inStr = true; }
        elseif ($c === '{' || $c === '[') { $stack[] = $c; }
        elseif ($c === '}' || $c === ']') {
            array_pop($stack);
            if ($c === '}' && end($stack) === '[') {      // ein Objekt in einer Liste ist fertig
                $cuts[] = [$i + 1, $stack];
            }
        }
    }
    foreach (array_reverse($cuts) as [$pos, $st]) {
        $close = '';
        foreach (array_reverse($st) as $o) {
            $close .= $o === '{' ? '}' : ']';
        }
        $plan = json_decode(substr($text, 0, $pos) . $close, true);
        if (is_array($plan) && !empty($plan['parts']) && is_array($plan['parts'])) {
            $seen = []; $parts = [];
            foreach ($plan['parts'] as $p) {
                $k = json_encode($p);
                if (!isset($seen[$k])) { $seen[$k] = true; $parts[] = $p; }
            }
            $plan['parts'] = $parts;
            $plan['_truncated'] = true;
            return $plan;
        }
    }
    throw aiTruncatedError($orig, $diag + ['thinkChars' => strlen($thinkText)], true);
}

/** Denk-Abschnitte entfernen (<think>…</think>, Open WebUI: <details type="reasoning">…</details>), auch unvollständige */
function aiStripReasoning(string $text): string
{
    $text = preg_replace('#<think>.*?(</think>|$)#s', '', $text);
    return preg_replace('#<details[^>]*type="reasoning"[^>]*>.*?(</details>|$)#s', '', (string)$text);
}

/** Endlosschleife kleiner Modelle erkennen: lange Leerraum-Folge oder derselbe Abschnitt mehrfach hintereinander */
function aiLooping(string $content): bool
{
    $n = strlen($content);
    if ($n > 400 && trim(substr($content, -400)) === '') {
        return true;
    }
    if ($n >= 4000) {
        $tail = substr($content, -600);
        return substr_count(substr($content, -4000), $tail) >= 3;
    }
    return false;
}

/** Verständliche Meldung, warum eine abgeschnittene Antwort keinen Bauplan ergab (+ Rohtext für „Bauplan ansehen“) */
function aiTruncatedError(string $text, array $d, bool $hadJson): AiPlanError
{
    $thinking = (int)($d['thinking'] ?? 0) + intdiv((int)($d['thinkChars'] ?? 0), 4);
    $visible = trim(aiStripReasoning($text));
    if (!empty($d['loop'])) {
        $msg = 'Das Modell hat sich in einer Endlosschleife verfangen (wiederholt denselben Text bzw. nur Leerzeichen) und wurde abgebrochen. '
            . 'Bekanntes Problem kleiner Modelle – bitte erneut versuchen, den Wunsch kürzer fassen oder ein anderes Modell wählen.';
    } elseif ($thinking > 200 && strlen($visible) < 200) {
        $msg = "Das Modell hat seine ganze Antwortlänge zum Nachdenken verbraucht (ca. {$thinking} Denk-Tokens) und keinen Bauplan geschrieben. "
            . 'Abhilfe: in den KI-Einstellungen die „Antwortlänge (lokal)“ erhöhen, bei Ollama „Nachdenken“ ausschalten, '
            . 'in Open WebUI beim Modell den Parameter „think“ deaktivieren, oder ein Modell ohne Denkmodus wählen.';
    } else {
        $msg = ($hadJson ? 'Die Antwort war zu lang und ließ sich nicht retten' : 'Die Antwort war zu lang und ist abgebrochen, bevor ein Teil fertig war')
            . '. Bitte den Wunsch vereinfachen oder in Etappen bauen lassen (z. B. erst das Gestell, dann die Details).';
    }
    $excerpt = strlen($text) > 6000 ? substr($text, 0, 4000) . "\n\n[… " . (strlen($text) - 5500) . " Zeichen ausgelassen …]\n\n" . substr($text, -1500) : $text;
    return new AiPlanError($msg . ' („Bauplan ansehen“ zeigt die Antwort.)', $excerpt === '' ? '(leere Antwort)' : $excerpt);
}

function aiSchemaHint(): string
{
    return "\n\nAntworte nur mit JSON nach diesem Schema (keine Erklärung außerhalb):\n" . json_encode(aiSchema(), JSON_UNESCAPED_UNICODE);
}

/**
 * Ollama (lokal): /api/chat mit JSON-Schema im Feld „format“ – das Modell kann dann nur gültiges JSON erzeugen.
 * Die Antwort wird gestreamt gelesen, damit der Fortschritt (Tokens) angezeigt werden kann. „Nachdenken“
 * (Qwen3 & Co.) ist standardmäßig aus: es kostet auf einer Mittelklasse-GPU leicht mehrere Minuten.
 */
function aiCallOllama(string $base, string $key, string $model, string $userText, bool $think = false, ?callable $progress = null, bool $sendThink = true, ?array $img = null, int $timeout = 1200, int $out = AI_LOCAL_OUT): array
{
    $body = [
        'model' => $model,
        'stream' => true,
        'format' => aiSchema(),
        'options' => ['num_ctx' => $out + AI_LOCAL_PROMPT, 'num_predict' => $out, 'temperature' => 0.2],
        'messages' => [
            ['role' => 'system', 'content' => aiSystemPrompt()],
            ['role' => 'user', 'content' => $userText] + ($img ? ['images' => array_column($img, 'data')] : []),
        ],
    ];
    if ($sendThink) {
        $body['think'] = $think;
    }
    $content = ''; $thinking = 0; $tokens = 0; $final = null; $buf = ''; $raw = ''; $lastReport = 0.0; $loop = false; $checked = 0;
    $ch = curl_init($base . '/api/chat');
    $h = ['Content-Type: application/json'];
    if ($key !== '') {
        $h[] = 'Authorization: Bearer ' . $key;
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => $timeout,             // Obergrenze insgesamt (Einstellung „Zeitlimit“)
        CURLOPT_LOW_SPEED_LIMIT => 1,            // abbrechen, wenn lange gar nichts kommt (z. B. Modell hängt) –
        CURLOPT_LOW_SPEED_TIME => min($timeout, max(300, intdiv($timeout, 2))),   // großzügig: Laden + Prompt mit Foto dauern
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$content, &$thinking, &$tokens, &$final, &$buf, &$raw, &$lastReport, &$loop, &$checked, $progress) {
            $buf .= $chunk;
            if (strlen($raw) < 2000) {
                $raw .= $chunk;
            }
            while (($nl = strpos($buf, "\n")) !== false) {
                $line = substr($buf, 0, $nl);
                $buf = substr($buf, $nl + 1);
                $d = json_decode($line, true);
                if (!is_array($d)) {
                    continue;
                }
                if (!empty($d['message']['thinking'])) {
                    $thinking++;
                }
                if (isset($d['message']['content']) && $d['message']['content'] !== '') {
                    $content .= $d['message']['content'];
                    $tokens++;
                }
                if (!empty($d['done'])) {
                    $final = $d;
                }
            }
            if (strlen($content) - $checked > 300 && aiLooping($content)) {
                $loop = true;
                return 0;                                       // Schleife: Übertragung abbrechen, Rest retten
            }
            if (strlen($content) - $checked > 300) {
                $checked = strlen($content);
            }
            if ($progress && microtime(true) - $lastReport > 1.5) {
                $lastReport = microtime(true);
                $progress(['tokens' => $tokens, 'thinking' => $thinking, 'phase' => $tokens ? 'schreibt den Bauplan' : ($thinking ? 'denkt nach' : 'lädt das Modell')]);
            }
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    $errno = curl_errno($ch);
    curl_close($ch);
    if ($status !== 200) {
        $data = json_decode(trim($raw), true);
        $msg = is_array($data) ? (string)($data['error'] ?? '') : '';
        if ($sendThink && stripos($msg, 'think') !== false) {      // ältere Ollama-Version / Modell ohne Denkmodus
            return aiCallOllama($base, $key, $model, $userText, false, $progress, false, $img, $timeout, $out);
        }
        if ($status === 404) {
            throw new RuntimeException("Ollama: Modell „{$model}“ nicht gefunden – mit „ollama pull {$model}“ laden oder „Modelle laden“ verwenden.");
        }
        if ($ok === false && $status === 0) {
            throw new RuntimeException('Anbieter nicht erreichbar (Adresse und Port prüfen – muss vom Webserver aus erreichbar sein): ' . $err);
        }
        throw aiVisionHint(aiHttpError('Ollama', $status, is_array($data) ? $data : null, $raw), $img, 'gemma3, qwen2.5vl, llava');
    }
    if ($ok === false && !$loop) {
        throw new RuntimeException($errno === CURLE_OPERATION_TIMEDOUT
            ? 'Ollama hat zu lange gebraucht (Zeitlimit ' . intdiv($timeout, 60) . ' min, in den KI-Einstellungen änderbar). Tipp: kleineres Modell wählen oder „Nachdenken“ ausschalten.'
            : 'Ollama: Verbindung abgebrochen – ' . $err);
    }
    return ['plan' => $loop || ($final['done_reason'] ?? '') === 'length' ? aiSalvagePlan($content, ['thinking' => $thinking, 'loop' => $loop]) : aiJsonFromText($content),
        'in' => (int)($final['prompt_eval_count'] ?? 0), 'out' => (int)($final['eval_count'] ?? $tokens), 'model' => (string)($final['model'] ?? $model)];
}

/**
 * OpenAI-kompatible Schnittstelle (Open WebUI: /api/chat/completions). Ob das feste Antwortformat bis zum
 * Modell durchgereicht wird, hängt von der Einrichtung ab – daher Ausweichstufen: Schema -> „nur JSON“ -> Schema als Text.
 */
function aiCallOpenAICompatible(string $who, string $url, string $key, string $model, string $userText, int $timeout = 300, ?array $img = null, ?callable $progress = null, int $out = AI_LOCAL_OUT): array
{
    $messages = [
        ['role' => 'system', 'content' => aiSystemPrompt()],
        ['role' => 'user', 'content' => $userText],
    ];
    $variants = [
        ['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'stackcad_bauplan', 'strict' => true, 'schema' => aiSchema()]]],
        ['response_format' => ['type' => 'json_object'], 'hint' => true],
        ['hint' => true],
    ];
    $headers = $key !== '' ? ['Authorization' => 'Bearer ' . $key] : [];
    $ollamaOpts = true;
    $lastErr = null;
    foreach ($variants as $v) {
        $msgs = $messages;
        $msgs[1]['content'] = aiOpenAIContent($userText . (!empty($v['hint']) ? aiSchemaHint() : ''), $img);
        // Gestreamt: laufend fließende Daten halten vorgeschaltete Reverse-Proxys (oft 60–90 s Wartezeit) offen
        $body = ['model' => $model, 'messages' => $msgs, 'stream' => true, 'stream_options' => ['include_usage' => true],
            'max_tokens' => $out, 'temperature' => 0.2];
        if ($ollamaOpts) {      // Open WebUI reicht „options“ an Ollama durch (sonst oft nur 2–4k Kontext -> Antwort abgeschnitten)
            // Denkmodus aus: verbraucht sonst die ganze Antwortlänge. Auf mehreren Wegen, weil je nach Version
            // unterschiedlich durchgereicht wird (oben, in options, als Vorlagen-Schalter für llama.cpp/vLLM)
            $body['options'] = ['num_ctx' => $out + AI_LOCAL_PROMPT, 'num_predict' => $out, 'think' => false];
            $body['think'] = false;
            $body['chat_template_kwargs'] = ['enable_thinking' => false];
        }
        if (isset($v['response_format'])) {
            $body['response_format'] = $v['response_format'];
        }
        $r = aiStreamChat($who, $url, $headers, $body, $timeout, $progress);
        if ($ollamaOpts && in_array($r['status'], [400, 422], true) && preg_match('/option|think/i', $r['raw'])) {
            $ollamaOpts = false;                                 // Gegenstelle kennt „options“/„think“ nicht -> ohne wiederholen
            unset($body['options'], $body['think'], $body['chat_template_kwargs']);
            $r = aiStreamChat($who, $url, $headers, $body, $timeout, $progress);
        }
        if (in_array($r['status'], [400, 422], true)) {          // Format nicht unterstützt -> nächste Stufe
            $lastErr = aiVisionHint(aiHttpError($who, $r['status'], $r['data'], $r['raw']), $img, 'gemma3, qwen2.5vl, llava');
            continue;
        }
        if ($r['status'] !== 200) {
            throw aiVisionHint(aiHttpError($who, $r['status'], $r['data'], $r['raw']), $img, 'gemma3, qwen2.5vl, llava');
        }
        $plan = $r['finish'] === 'length' ? aiSalvagePlan($r['content'], ['thinking' => $r['thinking'], 'loop' => $r['loop']]) : aiJsonFromText($r['content']);
        if (!is_array($plan) || !isset($plan['parts'])) {     // kein brauchbares JSON -> nächste Stufe
            $lastErr = new RuntimeException("$who: Antwort war kein gültiger Bauplan.");
            continue;
        }
        return ['plan' => $plan, 'in' => (int)($r['usage']['prompt_tokens'] ?? 0), 'out' => (int)($r['usage']['completion_tokens'] ?? $r['tokens']),
            'model' => $r['model'] !== '' ? $r['model'] : $model];
    }
    throw $lastErr ?? new RuntimeException("$who: keine Antwort");
}

/**
 * OpenAI-kompatibler Chat-Aufruf mit Streaming (Server-Sent Events). Liefert Status, gesammelten Text,
 * finish_reason, usage; bei Fehlern die Rohantwort. Antwortet der Server trotzdem ohne Streaming, wird das erkannt.
 */
function aiStreamChat(string $who, string $url, array $headers, array $body, int $timeout, ?callable $progress): array
{
    $content = ''; $tokens = 0; $thinking = 0; $finish = ''; $usage = []; $model = ''; $buf = ''; $raw = ''; $lastReport = 0.0; $loop = false; $checked = 0;
    $h = ['Content-Type: application/json', 'Accept: text/event-stream'];
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_LOW_SPEED_LIMIT => 1,
        CURLOPT_LOW_SPEED_TIME => min($timeout, max(300, intdiv($timeout, 2))),
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$content, &$tokens, &$thinking, &$finish, &$usage, &$model, &$buf, &$raw, &$lastReport, &$loop, &$checked, $progress) {
            if (strlen($raw) < 4000) {
                $raw .= $chunk;
            }
            $buf .= $chunk;
            while (($nl = strpos($buf, "\n")) !== false) {
                $line = trim(substr($buf, 0, $nl));
                $buf = substr($buf, $nl + 1);
                if (strncmp($line, 'data:', 5) !== 0) {
                    continue;
                }
                $d = json_decode(trim(substr($line, 5)), true);
                if (!is_array($d)) {
                    continue;                                   // z. B. „data: [DONE]“
                }
                $c = $d['choices'][0] ?? [];
                $delta = $c['delta'] ?? [];
                if (isset($delta['content']) && $delta['content'] !== '') {
                    $content .= $delta['content'];
                    $tokens++;
                }
                if (!empty($delta['reasoning_content']) || !empty($delta['reasoning'])) {
                    $thinking++;
                }
                if (!empty($c['finish_reason'])) {
                    $finish = (string)$c['finish_reason'];
                }
                if (!empty($d['usage'])) {
                    $usage = $d['usage'];
                }
                if (!empty($d['model'])) {
                    $model = (string)$d['model'];
                }
            }
            if (strlen($content) - $checked > 300 && aiLooping(aiStripReasoning($content))) {
                $loop = true;
                return 0;                                       // Schleife: Übertragung abbrechen, Rest retten
            }
            if (strlen($content) - $checked > 300) {
                $checked = strlen($content);
            }
            if ($progress && microtime(true) - $lastReport > 1.5) {
                $lastReport = microtime(true);
                $progress(['tokens' => $tokens, 'thinking' => $thinking, 'phase' => $tokens ? 'schreibt den Bauplan' : ($thinking ? 'denkt nach' : 'lädt das Modell')]);
            }
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    $errno = curl_errno($ch);
    curl_close($ch);
    if ($ok === false && $status === 0) {
        throw new RuntimeException('Anbieter nicht erreichbar (Adresse und Port prüfen – muss vom Webserver aus erreichbar sein): ' . $err);
    }
    if ($loop) {
        $finish = 'length';
    } elseif ($ok === false && $status === 200) {
        throw new RuntimeException($errno === CURLE_OPERATION_TIMEDOUT
            ? "$who hat zu lange gebraucht (Zeitlimit " . intdiv($timeout, 60) . ' min, in den KI-Einstellungen änderbar).'
            : "$who: Verbindung abgebrochen – " . $err);
    }
    $data = json_decode(trim($raw), true);
    if ($status === 200 && $content === '' && is_array($data) && isset($data['choices'])) {   // Server hat nicht gestreamt
        $content = (string)($data['choices'][0]['message']['content'] ?? '');
        $finish = (string)($data['choices'][0]['finish_reason'] ?? '');
        $usage = $data['usage'] ?? [];
        $model = (string)($data['model'] ?? '');
    }
    return ['status' => $status, 'data' => is_array($data) ? $data : null, 'raw' => $raw, 'content' => $content,
        'finish' => $finish, 'usage' => $usage, 'model' => $model, 'tokens' => $tokens, 'thinking' => $thinking, 'loop' => $loop];
}

function aiListModels(string $provider): array
{
    $s = aiSettings();
    $key = aiKey($s, $provider);
    if (!aiConfigured($s, $provider)) {
        respond(400, ['error' => in_array($provider, AI_LOCAL, true)
            ? ($provider === 'openwebui' ? 'Zuerst Adresse und API-Schlüssel von Open WebUI hinterlegen' : 'Zuerst die Adresse des Ollama-Servers hinterlegen')
            : 'Zuerst einen API-Schlüssel hinterlegen']);
    }
    try {
        if ($provider === 'ollama') {
            [$status, $data, $raw] = aiHttp('GET', aiBaseUrl($s, 'ollama') . '/api/tags', $key !== '' ? ['Authorization' => 'Bearer ' . $key] : [], null, 15);
            if ($status !== 200 || !$data) {
                throw aiHttpError('Ollama', $status, $data, $raw);
            }
            $ids = array_map(fn($m) => (string)($m['name'] ?? $m['model'] ?? ''), $data['models'] ?? []);
            $ids = array_values(array_filter($ids, fn($id) => $id !== '' && !preg_match('/embed/i', $id)));
            sort($ids);
            return $ids;
        }
        if ($provider === 'openwebui') {
            [$status, $data, $raw] = aiHttp('GET', aiBaseUrl($s, 'openwebui') . '/api/models', ['Authorization' => 'Bearer ' . $key], null, 15);
            if ($status !== 200 || !$data) {
                throw aiHttpError('Open WebUI', $status, $data, $raw);
            }
            $ids = array_map(fn($m) => (string)($m['id'] ?? ''), $data['data'] ?? (array_is_list($data) ? $data : []));
            $ids = array_values(array_filter($ids, fn($id) => $id !== '' && !preg_match('/embed/i', $id)));
            sort($ids);
            return $ids;
        }
        if ($provider === 'openai') {
            [$status, $data, $raw] = aiHttp('GET', 'https://api.openai.com/v1/models', ['Authorization' => 'Bearer ' . $key], null, 30);
            if ($status !== 200 || !$data) {
                throw aiHttpError('ChatGPT', $status, $data, $raw);
            }
            $ids = array_map(fn($m) => (string)$m['id'], $data['data'] ?? []);
            // Nur Chat-Modelle (keine Bild-, Audio-, Embedding-Modelle)
            $ids = array_values(array_filter($ids, fn($id) => preg_match('/^(gpt|o\d|chatgpt)/', $id) && !preg_match('/(audio|realtime|image|tts|transcribe|embedding|search|instruct)/', $id)));
            rsort($ids);
            return $ids;
        }
        [$status, $data, $raw] = aiHttp('GET', 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=200', ['x-goog-api-key' => $key], null, 30);
        if ($status !== 200 || !$data) {
            throw aiHttpError('Gemini', $status, $data, $raw);
        }
        $ids = [];
        foreach ($data['models'] ?? [] as $m) {
            if (in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true) && preg_match('/gemini/', (string)$m['name'])) {
                $ids[] = preg_replace('#^models/#', '', (string)$m['name']);
            }
        }
        rsort($ids);
        return $ids;
    } catch (\Throwable $e) {
        respond(502, ['error' => aiShortError($e)]);
    }
}

/** Fehlermeldung ohne Stack-Trace und ohne interne Pfade */
function aiShortError(\Throwable $e): string
{
    $m = $e->getMessage();
    if (preg_match('/"message":\s*"([^"]+)"/', $m, $mm)) {
        $m = $mm[1];
    }
    $m = preg_replace('/\s+in \/.*$/s', '', $m);
    return substr(trim((string)$m), 0, 300);
}

function aiGenerate(array $req): array
{
    $s = aiSettings();
    $provider = in_array($req['provider'] ?? '', AI_PROVIDERS, true) ? $req['provider'] : $s['active'];
    $prompt = trim((string)($req['prompt'] ?? ''));
    if ($prompt === '' || mb_strlen($prompt) > 4000) {
        respond(400, ['error' => 'Bitte einen Wunsch eingeben (höchstens 4000 Zeichen).']);
    }
    $key = aiKey($s, $provider);
    $local = in_array($provider, AI_LOCAL, true);
    if (!aiConfigured($s, $provider)) {
        respond(400, ['error' => $local ? 'Für diesen lokalen Anbieter fehlt die Adresse (bzw. bei Open WebUI der API-Schlüssel).' : 'Für diesen Anbieter ist kein API-Schlüssel hinterlegt.']);
    }
    $model = (string)($s['providers'][$provider]['model'] ?? '');
    if ($model === '') {
        respond(400, ['error' => 'Bitte im KI-Einstellungsdialog ein Modell wählen („Modelle laden“).']);
    }
    $img = aiCleanImages($req);   // vor dem Zählen prüfen: ungültige Fotos verbrauchen kein Kontingent (Liste oder null)
    aiCountRequest($s, !$local);   // lokale Anbieter kosten nichts -> zählen, aber kein Tageslimit
    $userText = aiUserText($prompt, is_array($req['context'] ?? null) ? $req['context'] : [], $img ? count($img) : 0);
    $run = fn(?callable $progress) => aiRunGeneration($s, $provider, $key, $model, $userText, $progress, $img);

    // Als Hintergrundauftrag: sofort antworten, der Browser fragt den Stand per ai_job ab. So bricht kein
    // vorgeschalteter Reverse-Proxy (oft 60 s Zeitlimit) lange KI-Antworten ab. Nur mit PHP-FPM möglich.
    if (function_exists('fastcgi_finish_request')) {
        $job = bin2hex(random_bytes(8));
        aiJobWrite($job, ['status' => 'running', 'provider' => $provider, 'started' => time(), 'tokens' => 0, 'phase' => 'startet', 'limit' => aiTimeout($s)]);
        http_response_code(202);
        echo json_encode(['job' => $job], JSON_UNESCAPED_UNICODE);
        ignore_user_abort(true);
        fastcgi_finish_request();
        @set_time_limit(aiTimeout($s) + 300);
        try {
            $result = $run(function (array $p) use ($job, $provider, $s) {
                $prev = aiJobRead($job) ?? [];
                aiJobWrite($job, ['status' => 'running', 'provider' => $provider] + $p + ['started' => $prev['started'] ?? time(), 'limit' => $prev['limit'] ?? aiTimeout($s)]);
            });
            aiJobWrite($job, ['status' => 'done', 'result' => $result]);
        } catch (\Throwable $e) {
            aiJobWrite($job, ['status' => 'error', 'error' => $e instanceof RuntimeException ? $e->getMessage() : aiShortError($e)]
                + ($e instanceof AiPlanError ? ['raw' => $e->raw] : []));
        }
        exit;
    }
    @set_time_limit(aiTimeout($s) + 60);
    try {
        return $run(null);
    } catch (\Throwable $e) {
        respond(502, ['error' => $e instanceof RuntimeException ? $e->getMessage() : aiShortError($e)]
            + ($e instanceof AiPlanError ? ['raw' => $e->raw] : []));
    }
}

function aiRunGeneration(array $s, string $provider, string $key, string $model, string $userText, ?callable $progress, ?array $img = null): array
{
    $local = in_array($provider, AI_LOCAL, true);
    $r = match ($provider) {
        'openai' => aiCallOpenAI($key, $model, $userText, $img, aiTimeout($s)),
        'gemini' => aiCallGemini($key, $model, $userText, $img, aiTimeout($s)),
        'ollama' => aiCallOllama(aiBaseUrl($s, 'ollama'), $key, $model, $userText, !empty($s['providers']['ollama']['think']), $progress, true, $img, aiTimeout($s), aiLocalOut($s)),
        'openwebui' => aiCallOpenAICompatible('Open WebUI', aiBaseUrl($s, 'openwebui') . '/api/chat/completions', $key, $model,
            $userText . (preg_match('/qwen3/i', $model) ? "\n\n/no_think" : ''), aiTimeout($s), $img, $progress, aiLocalOut($s)),   // Qwen3: Denk-Schalter im Text
    };
    $prices = $local ? [0.0, 0.0] : aiPrices($s, $provider, $model);
    $cost = $prices ? ($r['in'] * $prices[0] + $r['out'] * $prices[1]) / 1e6 : null;
    aiRecordUsage($provider, $r['in'], $r['out'], $cost);
    try {
        $plan = aiCleanPlan($r['plan']);     // wirft RuntimeException mit verständlicher Meldung
    } catch (RuntimeException $e) {
        throw new AiPlanError($e->getMessage(), $r['plan']);
    }
    return ['success' => true, 'provider' => $provider, 'model' => $r['model'], 'plan' => $plan, 'raw' => $r['plan'],
        'usage' => ['inputTokens' => $r['in'], 'outputTokens' => $r['out'], 'cost' => $cost], 'fx' => aiFx($s)];
}

/** Unbrauchbarer Bauplan: die rohe KI-Antwort wird mitgegeben („Bauplan ansehen“ zur Fehlersuche) */
class AiPlanError extends RuntimeException
{
    public $raw;
    public function __construct(string $message, $raw)
    {
        parent::__construct($message);
        $this->raw = $raw;
    }
}

// ---- Hintergrundaufträge (eine kleine JSON-Datei je Auftrag in data/jobs) ----
function aiJobFile(string $job): string
{
    return AI_JOB_DIR . '/' . $job . '.json';
}
function aiJobRead(string $job): ?array
{
    $d = is_file(aiJobFile($job)) ? json_decode((string)@file_get_contents(aiJobFile($job)), true) : null;
    return is_array($d) ? $d : null;
}
function aiJobWrite(string $job, array $data): void
{
    if (!is_dir(AI_JOB_DIR)) {
        aiEnsureDataDir();
        @mkdir(AI_JOB_DIR, 0770, true);
    }
    $data['updated'] = time();
    $tmp = aiJobFile($job) . '.tmp';
    if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE)) !== false) {
        @rename($tmp, aiJobFile($job));
    }
}
/** Stand eines Auftrags; fertige Aufträge werden nach dem Abholen gelöscht, verwaiste nach 2 Stunden */
function aiJobStatus(string $job): array
{
    if (!preg_match('/^[a-f0-9]{16}$/', $job)) {
        respond(400, ['error' => 'Ungültiger Auftrag']);
    }
    foreach (glob(AI_JOB_DIR . '/*.json') ?: [] as $f) {
        if (@filemtime($f) < time() - 7200) {
            @unlink($f);
        }
    }
    $d = aiJobRead($job);
    if ($d === null) {
        respond(404, ['error' => 'Auftrag nicht gefunden (abgelaufen oder Server neu gestartet)']);
    }
    if (in_array($d['status'] ?? '', ['done', 'error'], true)) {
        @unlink(aiJobFile($job));
    } elseif (($d['updated'] ?? 0) < time() - (int)($d['limit'] ?? 1200) - 300) {   // Zeitlimit + Puffer ohne Lebenszeichen
        @unlink(aiJobFile($job));
        respond(200, ['status' => 'error', 'error' => 'Der KI-Auftrag wurde auf dem Server abgebrochen (Zeitlimit – in den KI-Einstellungen änderbar, ggf. auch PHP „request_terminate_timeout“ prüfen).']);
    }
    $d['elapsed'] = time() - (int)($d['started'] ?? time());
    return $d;
}
