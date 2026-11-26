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
const AI_LOCAL_CTX     = 8192;                             // Kontextlänge für Ollama (Anleitung + Bauplan; passt in 12 GB neben einem 14B-Modell)
const AI_MAX_PARTS     = 200;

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

function aiSettings(): array
{
    $default = ['dailyLimit' => 50, 'active' => 'openai', 'usdEur' => null, 'providers' => []];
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
        'usdEur' => $s['usdEur'], 'fx' => aiFx($s), 'providers' => []];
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
function aiVec(string $desc): array
{
    return [
        'type' => 'object', 'description' => $desc, 'additionalProperties' => false,
        'required' => ['x', 'y', 'z'],
        'properties' => ['x' => ['type' => 'number'], 'y' => ['type' => 'number'], 'z' => ['type' => 'number']],
    ];
}

function aiSchema(): array
{
    return [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['name', 'note', 'parts'],
        'properties' => [
            'name'  => ['type' => 'string', 'description' => 'Kurzer deutscher Name des Objekts'],
            'note'  => ['type' => 'string', 'description' => 'Ein bis zwei Sätze: Annahmen und Maße, die du gewählt hast'],
            'parts' => [
                'type' => 'array',
                'description' => 'Grundformen, aus denen das Objekt besteht',
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['shape', 'name', 'size', 'position', 'rotation', 'color', 'hole', 'sides'],
                    'properties' => [
                        'shape'    => ['type' => 'string', 'enum' => ['box', 'cylinder', 'sphere', 'hemisphere', 'cone', 'pyramid', 'polygon', 'wedge', 'roof', 'roundRoof', 'torus']],
                        'name'     => ['type' => 'string', 'description' => 'Kurzer deutscher Name des Teils'],
                        'size'     => aiVec('Außenmaße in mm vor der Drehung: x = Breite, y = Tiefe, z = Höhe'),
                        'position' => aiVec('Mittelpunkt der Außenmaße in mm'),
                        'rotation' => aiVec('Drehung in Grad um die Achsen X, Y, Z (in dieser Reihenfolge)'),
                        'color'    => ['type' => 'string', 'description' => 'Farbe als #RRGGBB'],
                        'hole'     => ['type' => 'boolean', 'description' => 'true = Bohrung (wird aus den Festkörpern ausgeschnitten)'],
                        'sides'    => ['type' => 'integer', 'description' => 'Nur für polygon: Anzahl Seiten (3–64), sonst 0'],
                    ],
                ],
            ],
        ],
    ];
}

function aiSystemPrompt(): string
{
    return <<<'TXT'
Du bist der Konstruktionsassistent der 3D-CAD-App StackCAD (für 3D-Druck). Du beschreibst Objekte als Bauplan aus Grundformen. Antworte ausschließlich mit JSON nach dem vorgegebenen Schema.

Koordinaten (alle Maße in Millimetern):
- X = links (−) nach rechts (+), Y = vorne (−) nach hinten (+), Z = unten nach oben (+). Die Bauplatte liegt bei Z = 0.
- position ist der Mittelpunkt der Außenmaße eines Teils. Ein Teil, das auf der Platte steht, hat also position.z = size.z / 2.
- rotation in Grad um X, dann Y, dann Z; meist 0.

Grundformen (Ausrichtung bei Drehung 0; size gibt immer die Außenmaße an):
- box: Quader.
- cylinder: Zylinder mit senkrechter Achse (rund in X/Y, Höhe = size.z). Für einen liegenden Zylinder um X oder Y um 90° drehen.
- sphere: Kugel bzw. Ellipsoid.
- hemisphere: Halbkugel, flache Seite unten.
- cone: Kegel, Spitze oben.
- pyramid: vierseitige Pyramide, Spitze oben.
- polygon: senkrechtes Prisma mit `sides` Seiten (z. B. 6 = Sechskant für Muttern).
- wedge: Keil/Rampe – links (−X) volle Höhe, fällt nach rechts (+X) auf 0 ab, durchgehend in Y.
- roof: dreieckiges Prisma (Satteldach), First oben in der Mitte, verläuft in Y-Richtung.
- roundRoof: halber liegender Zylinder (gewölbt oben, flach unten), Achse in Y-Richtung.
- torus: Ring, steht aufrecht in der X/Z-Ebene (Loch zeigt nach vorne/hinten); size.x und size.z = Außendurchmesser, size.y = Ringdicke. Für einen liegenden Ring um X um 90° drehen.

Bohrungen: Teile mit hole = true werden aus allen Festkörpern ausgeschnitten (z. B. Schraubenlöcher, Aussparungen, Hohlräume). Lass Bohrungen ca. 0,5 mm über die Oberfläche hinausragen, damit sauber durchgeschnitten wird. Für ein Gehäuse: massiver Quader + etwas kleinerer Quader als Bohrung.

Regeln:
- Teile sollen sich berühren oder leicht überlappen, damit ein zusammenhängendes, druckbares Objekt entsteht. Keine schwebenden Teile ohne Verbindung.
- Halte dich an genannte Maße. Fehlen Maße, wähle realistische Werte und nenne sie in note.
- Wandstärken mindestens 1,2 mm, Schraubenlöcher: M3 = 3,4 mm, M4 = 4,5 mm, M5 = 5,5 mm Durchmesser.
- Verwende so wenige Teile wie nötig (höchstens 200). Farben passend wählen, Bohrungen bekommen #94A3B8.
- Werden Bezugsobjekte mitgeliefert, plane die neuen Teile passend dazu in denselben Koordinaten; gib die Bezugsobjekte selbst nicht noch einmal aus.
- Ist ein Wunsch mit Grundformen nicht sinnvoll darstellbar, baue eine vereinfachte Version und erkläre das in note.
TXT;
}

function aiUserText(string $prompt, array $context): string
{
    $text = "Aufgabe: " . $prompt;
    if ($context) {
        $lines = [];
        foreach (array_slice($context, 0, 50) as $c) {
            $lines[] = sprintf('- „%s“ (%s): Größe %.1f × %.1f × %.1f mm, Mittelpunkt (%.1f, %.1f, %.1f)%s',
                substr((string)($c['name'] ?? 'Objekt'), 0, 80), substr((string)($c['shape'] ?? '?'), 0, 30),
                (float)($c['size']['x'] ?? 0), (float)($c['size']['y'] ?? 0), (float)($c['size']['z'] ?? 0),
                (float)($c['center']['x'] ?? 0), (float)($c['center']['y'] ?? 0), (float)($c['center']['z'] ?? 0),
                !empty($c['hole']) ? ', Bohrung' : '');
        }
        $text .= "\n\nBezugsobjekte (bereits vorhanden, Außenmaße):\n" . implode("\n", $lines);
    }
    return $text;
}

/** Antwort prüfen und bereinigen – egal welcher Anbieter sie geliefert hat */
function aiCleanPlan($plan): array
{
    if (!is_array($plan) || !is_array($plan['parts'] ?? null)) {
        throw new RuntimeException('Die KI hat keinen gültigen Bauplan geliefert.');
    }
    $shapes = ['box', 'cylinder', 'sphere', 'hemisphere', 'cone', 'pyramid', 'polygon', 'wedge', 'roof', 'roundRoof', 'torus'];
    $num = fn($v, $d = 0.0) => is_numeric($v) && is_finite((float)$v) ? (float)$v : $d;
    $vec = fn($v, $d, $min, $max) => [
        'x' => max($min, min($max, $num($v['x'] ?? null, $d))),
        'y' => max($min, min($max, $num($v['y'] ?? null, $d))),
        'z' => max($min, min($max, $num($v['z'] ?? null, $d))),
    ];
    $parts = [];
    foreach (array_slice($plan['parts'], 0, AI_MAX_PARTS) as $p) {
        if (!is_array($p) || !in_array($p['shape'] ?? '', $shapes, true)) {
            continue;
        }
        $color = is_string($p['color'] ?? null) && preg_match('/^#?[0-9a-fA-F]{6}$/', $p['color']) ? '#' . ltrim($p['color'], '#') : '#3B82F6';
        $parts[] = [
            'shape'    => $p['shape'],
            'name'     => substr(trim((string)($p['name'] ?? '')), 0, 80) ?: $p['shape'],
            'size'     => $vec($p['size'] ?? [], 10, 0.05, 5000),
            'position' => $vec($p['position'] ?? [], 0, -10000, 10000),
            'rotation' => $vec($p['rotation'] ?? [], 0, -3600, 3600),
            'color'    => $color,
            'hole'     => !empty($p['hole']),
            'sides'    => max(3, min(64, (int)$num($p['sides'] ?? 6, 6))),
        ];
    }
    if (!$parts) {
        throw new RuntimeException('Der Bauplan enthält keine verwendbaren Teile.');
    }
    if (!array_filter($parts, fn($p) => !$p['hole'])) {
        throw new RuntimeException('Der Bauplan enthält nur Bohrungen, keinen Festkörper.');
    }
    return [
        'name'  => substr(trim((string)($plan['name'] ?? '')), 0, 80) ?: 'KI-Objekt',
        'note'  => substr(trim((string)($plan['note'] ?? '')), 0, 600),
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
    $hint = $status === 401 || $status === 403 ? ' – API-Schlüssel prüfen' : ($status === 429 ? ' – Anbieter-Limit oder Guthaben erschöpft' : '');
    return new RuntimeException("$who: HTTP $status – $msg$hint");
}

function aiCallOpenAI(string $key, string $model, string $userText): array
{
    [$status, $data, $raw] = aiHttp('POST', 'https://api.openai.com/v1/chat/completions', ['Authorization' => 'Bearer ' . $key], [
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => aiSystemPrompt()],
            ['role' => 'user', 'content' => $userText],
        ],
        'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'stackcad_bauplan', 'strict' => true, 'schema' => aiSchema()]],
        'max_completion_tokens' => 16000,
    ]);
    if ($status !== 200 || !$data) {
        throw aiHttpError('ChatGPT', $status, $data, $raw);
    }
    $choice = $data['choices'][0] ?? [];
    if (!empty($choice['message']['refusal'])) {
        throw new RuntimeException('ChatGPT hat die Anfrage abgelehnt: ' . $choice['message']['refusal']);
    }
    if (($choice['finish_reason'] ?? '') === 'length') {
        throw new RuntimeException('Die Antwort war zu lang (zu viele Teile). Bitte den Wunsch vereinfachen.');
    }
    return ['plan' => json_decode((string)($choice['message']['content'] ?? ''), true),
        'in' => (int)($data['usage']['prompt_tokens'] ?? 0), 'out' => (int)($data['usage']['completion_tokens'] ?? 0), 'model' => (string)($data['model'] ?? $model)];
}

/** Gemini kennt (je nach Version) responseJsonSchema oder das ältere responseSchema (OpenAPI-Teilmenge) */
function aiGeminiSchema(array $s): array
{
    unset($s['additionalProperties']);
    if (isset($s['type'])) {
        $s['type'] = strtoupper($s['type']);
    }
    if (isset($s['properties'])) {
        foreach ($s['properties'] as $k => $v) {
            $s['properties'][$k] = aiGeminiSchema($v);
        }
    }
    if (isset($s['items'])) {
        $s['items'] = aiGeminiSchema($s['items']);
    }
    return $s;
}

function aiCallGemini(string $key, string $model, string $userText): array
{
    $model = preg_replace('#^models/#', '', $model);
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
    $base = [
        'systemInstruction' => ['parts' => [['text' => aiSystemPrompt()]]],
        'contents' => [['role' => 'user', 'parts' => [['text' => $userText]]]],
    ];
    // Erst das aktuelle JSON-Schema-Feld, bei Ablehnung das ältere, zuletzt nur „JSON“ ohne Schema
    $variants = [
        ['responseMimeType' => 'application/json', 'responseJsonSchema' => aiSchema(), 'maxOutputTokens' => 16000],
        ['responseMimeType' => 'application/json', 'responseSchema' => aiGeminiSchema(aiSchema()), 'maxOutputTokens' => 16000],
        ['responseMimeType' => 'application/json', 'maxOutputTokens' => 16000],
    ];
    $last = null;
    foreach ($variants as $i => $gen) {
        $body = $base + ['generationConfig' => $gen];
        if ($i === 2) {
            $body['contents'][0]['parts'][0]['text'] .= "\n\nJSON-Schema der Antwort:\n" . json_encode(aiSchema(), JSON_UNESCAPED_UNICODE);
        }
        [$status, $data, $raw] = aiHttp('POST', $url, ['x-goog-api-key' => $key], $body);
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
        if (($cand['finishReason'] ?? '') === 'MAX_TOKENS') {
            throw new RuntimeException('Die Antwort war zu lang (zu viele Teile). Bitte den Wunsch vereinfachen.');
        }
        $text = '';
        foreach ($cand['content']['parts'] ?? [] as $part) {
            $text .= (string)($part['text'] ?? '');
        }
        $text = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/', '', $text);
        return ['plan' => json_decode((string)$text, true),
            'in' => (int)($data['usageMetadata']['promptTokenCount'] ?? 0), 'out' => (int)($data['usageMetadata']['candidatesTokenCount'] ?? 0) + (int)($data['usageMetadata']['thoughtsTokenCount'] ?? 0),
            'model' => (string)($data['modelVersion'] ?? $model)];
    }
    throw aiHttpError('Gemini', $last[0], $last[1], $last[2]);
}

/** JSON aus einer Modellantwort holen – kleine Modelle umrahmen es gern mit ```json … ``` oder <think> … </think> */
function aiJsonFromText(string $text)
{
    $text = preg_replace('#<think>.*?</think>#s', '', $text);
    $text = trim(preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/', '', (string)$text));
    $data = json_decode($text, true);
    if (!is_array($data) && preg_match('/\{.*\}/s', $text, $m)) {
        $data = json_decode($m[0], true);   // Text vor/nach dem JSON ignorieren
    }
    return $data;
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
function aiCallOllama(string $base, string $key, string $model, string $userText, bool $think = false, ?callable $progress = null, bool $sendThink = true): array
{
    $body = [
        'model' => $model,
        'stream' => true,
        'format' => aiSchema(),
        'options' => ['num_ctx' => AI_LOCAL_CTX, 'num_predict' => $think ? 12000 : 6000, 'temperature' => 0.2],
        'messages' => [
            ['role' => 'system', 'content' => aiSystemPrompt()],
            ['role' => 'user', 'content' => $userText],
        ],
    ];
    if ($sendThink) {
        $body['think'] = $think;
    }
    $content = ''; $thinking = 0; $tokens = 0; $final = null; $buf = ''; $raw = ''; $lastReport = 0.0;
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
        CURLOPT_TIMEOUT => 1200,                 // Obergrenze insgesamt
        CURLOPT_LOW_SPEED_LIMIT => 1,            // abbrechen, wenn 4 Minuten lang gar nichts kommt (z. B. Modell hängt)
        CURLOPT_LOW_SPEED_TIME => 240,
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$content, &$thinking, &$tokens, &$final, &$buf, &$raw, &$lastReport, $progress) {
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
            return aiCallOllama($base, $key, $model, $userText, false, $progress, false);
        }
        if ($status === 404) {
            throw new RuntimeException("Ollama: Modell „{$model}“ nicht gefunden – mit „ollama pull {$model}“ laden oder „Modelle laden“ verwenden.");
        }
        if ($ok === false && $status === 0) {
            throw new RuntimeException('Anbieter nicht erreichbar (Adresse und Port prüfen – muss vom Webserver aus erreichbar sein): ' . $err);
        }
        throw aiHttpError('Ollama', $status, is_array($data) ? $data : null, $raw);
    }
    if ($ok === false) {
        throw new RuntimeException($errno === CURLE_OPERATION_TIMEDOUT
            ? 'Ollama hat zu lange gebraucht. Tipp: kleineres Modell wählen oder „Nachdenken“ ausschalten.'
            : 'Ollama: Verbindung abgebrochen – ' . $err);
    }
    if (($final['done_reason'] ?? '') === 'length') {
        throw new RuntimeException('Die Antwort war zu lang (zu viele Teile). Bitte den Wunsch vereinfachen.');
    }
    return ['plan' => aiJsonFromText($content),
        'in' => (int)($final['prompt_eval_count'] ?? 0), 'out' => (int)($final['eval_count'] ?? $tokens), 'model' => (string)($final['model'] ?? $model)];
}

/**
 * OpenAI-kompatible Schnittstelle (Open WebUI: /api/chat/completions). Ob das feste Antwortformat bis zum
 * Modell durchgereicht wird, hängt von der Einrichtung ab – daher Ausweichstufen: Schema -> „nur JSON“ -> Schema als Text.
 */
function aiCallOpenAICompatible(string $who, string $url, string $key, string $model, string $userText, int $timeout = 300): array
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
    $lastErr = null;
    foreach ($variants as $v) {
        $msgs = $messages;
        if (!empty($v['hint'])) {
            $msgs[1]['content'] .= aiSchemaHint();
        }
        $body = ['model' => $model, 'messages' => $msgs, 'stream' => false, 'max_tokens' => 6000, 'temperature' => 0.2];
        if (isset($v['response_format'])) {
            $body['response_format'] = $v['response_format'];
        }
        [$status, $data, $raw] = aiHttp('POST', $url, $key !== '' ? ['Authorization' => 'Bearer ' . $key] : [], $body, $timeout);
        if (in_array($status, [400, 422], true)) {          // Format nicht unterstützt -> nächste Stufe
            $lastErr = aiHttpError($who, $status, $data, $raw);
            continue;
        }
        if ($status !== 200 || !$data) {
            throw aiHttpError($who, $status, $data, $raw);
        }
        $choice = $data['choices'][0] ?? [];
        if (($choice['finish_reason'] ?? '') === 'length') {
            throw new RuntimeException('Die Antwort war zu lang (zu viele Teile). Bitte den Wunsch vereinfachen.');
        }
        $plan = aiJsonFromText((string)($choice['message']['content'] ?? ''));
        if (!is_array($plan) || !isset($plan['parts'])) {     // kein brauchbares JSON -> nächste Stufe
            $lastErr = new RuntimeException("$who: Antwort war kein gültiger Bauplan.");
            continue;
        }
        return ['plan' => $plan, 'in' => (int)($data['usage']['prompt_tokens'] ?? 0), 'out' => (int)($data['usage']['completion_tokens'] ?? 0),
            'model' => (string)($data['model'] ?? $model)];
    }
    throw $lastErr ?? new RuntimeException("$who: keine Antwort");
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
    aiCountRequest($s, !$local);   // lokale Anbieter kosten nichts -> zählen, aber kein Tageslimit
    $userText = aiUserText($prompt, is_array($req['context'] ?? null) ? $req['context'] : []);
    $run = fn(?callable $progress) => aiRunGeneration($s, $provider, $key, $model, $userText, $progress);

    // Als Hintergrundauftrag: sofort antworten, der Browser fragt den Stand per ai_job ab. So bricht kein
    // vorgeschalteter Reverse-Proxy (oft 60 s Zeitlimit) lange KI-Antworten ab. Nur mit PHP-FPM möglich.
    if (function_exists('fastcgi_finish_request')) {
        $job = bin2hex(random_bytes(8));
        aiJobWrite($job, ['status' => 'running', 'provider' => $provider, 'started' => time(), 'tokens' => 0, 'phase' => 'startet']);
        http_response_code(202);
        echo json_encode(['job' => $job], JSON_UNESCAPED_UNICODE);
        ignore_user_abort(true);
        fastcgi_finish_request();
        @set_time_limit(1500);
        try {
            $result = $run(function (array $p) use ($job, $provider) {
                aiJobWrite($job, ['status' => 'running', 'provider' => $provider] + $p + ['started' => aiJobRead($job)['started'] ?? time()]);
            });
            aiJobWrite($job, ['status' => 'done', 'result' => $result]);
        } catch (\Throwable $e) {
            aiJobWrite($job, ['status' => 'error', 'error' => $e instanceof RuntimeException ? $e->getMessage() : aiShortError($e)]);
        }
        exit;
    }
    @set_time_limit(900);
    try {
        return $run(null);
    } catch (\Throwable $e) {
        respond(502, ['error' => $e instanceof RuntimeException ? $e->getMessage() : aiShortError($e)]);
    }
}

function aiRunGeneration(array $s, string $provider, string $key, string $model, string $userText, ?callable $progress): array
{
    $local = in_array($provider, AI_LOCAL, true);
    $r = match ($provider) {
        'openai' => aiCallOpenAI($key, $model, $userText),
        'gemini' => aiCallGemini($key, $model, $userText),
        'ollama' => aiCallOllama(aiBaseUrl($s, 'ollama'), $key, $model, $userText, !empty($s['providers']['ollama']['think']), $progress),
        'openwebui' => aiCallOpenAICompatible('Open WebUI', aiBaseUrl($s, 'openwebui') . '/api/chat/completions', $key, $model, $userText),
    };
    $prices = $local ? [0.0, 0.0] : aiPrices($s, $provider, $model);
    $cost = $prices ? ($r['in'] * $prices[0] + $r['out'] * $prices[1]) / 1e6 : null;
    aiRecordUsage($provider, $r['in'], $r['out'], $cost);
    $plan = aiCleanPlan($r['plan']);     // wirft RuntimeException mit verständlicher Meldung
    return ['success' => true, 'provider' => $provider, 'model' => $r['model'], 'plan' => $plan,
        'usage' => ['inputTokens' => $r['in'], 'outputTokens' => $r['out'], 'cost' => $cost], 'fx' => aiFx($s)];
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
    } elseif (($d['updated'] ?? 0) < time() - 1500) {
        @unlink(aiJobFile($job));
        respond(200, ['status' => 'error', 'error' => 'Der KI-Auftrag wurde auf dem Server abgebrochen (Zeitlimit).']);
    }
    $d['elapsed'] = time() - (int)($d['started'] ?? time());
    return $d;
}
