<?php
/**
 * StackCAD – KI-Objekte per Text-Prompt (Claude, ChatGPT, Gemini).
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
const AI_ECB_URL       = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';
const AI_PROVIDERS     = ['claude', 'openai', 'gemini'];
const AI_MAX_PARTS     = 200;

// Bekannte Claude-Preise in US-Dollar je 1 Mio. Tokens (Eingabe, Ausgabe). Für ChatGPT/Gemini
// trägt der Nutzer die Preise selbst ein (sie ändern sich häufig).
const AI_CLAUDE_PRICES = [
    'claude-opus-5-5'   => [4.0, 20.0],
    'claude-sonnet-5-5' => [2.0, 10.0],
    'claude-haiku-5-5'  => [0.10, 0.50],
    'claude-fable-5-2'  => [8.0, 40.0],
    'claude-opus-5'     => [5.0, 25.0],
    'claude-opus-4-8'   => [5.0, 25.0],
    'claude-sonnet-5'   => [2.0, 10.0],
];
const AI_DEFAULT_MODELS = ['claude' => 'claude-opus-5-5', 'openai' => '', 'gemini' => ''];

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
    $default = ['dailyLimit' => 50, 'active' => 'claude', 'usdEur' => null, 'providers' => []];
    foreach (AI_PROVIDERS as $p) {
        $default['providers'][$p] = ['key' => '', 'model' => AI_DEFAULT_MODELS[$p], 'priceIn' => null, 'priceOut' => null];
    }
    return aiReadJson(AI_SETTINGS_FILE, $default);
}

/** Schlüssel: gespeicherter Wert, sonst Umgebungsvariable des Containers */
function aiKey(array $settings, string $provider): string
{
    $key = (string)($settings['providers'][$provider]['key'] ?? '');
    if ($key !== '') {
        return $key;
    }
    $env = ['claude' => 'ANTHROPIC_API_KEY', 'openai' => 'OPENAI_API_KEY', 'gemini' => 'GEMINI_API_KEY'][$provider];
    return (string)(getenv($env) ?: '');
}

function aiPrices(array $settings, string $provider, string $model): ?array
{
    $p = $settings['providers'][$provider] ?? [];
    if (is_numeric($p['priceIn'] ?? null) && is_numeric($p['priceOut'] ?? null)) {
        return [(float)$p['priceIn'], (float)$p['priceOut']];
    }
    if ($provider === 'claude') {
        return AI_CLAUDE_PRICES[$model] ?? null;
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
            'hasKey'   => $key !== '',
            'keyHint'  => $key !== '' ? '…' . substr($key, -4) : '',
            'fromEnv'  => $key !== '' && (string)$ps['key'] === '',
            'model'    => (string)$ps['model'],
            'priceIn'  => $ps['priceIn'],
            'priceOut' => $ps['priceOut'],
            'knownPrice' => $p === 'claude' ? AI_CLAUDE_PRICES : null,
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
function aiCountRequest(array $settings): void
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
    if ($limit > 0 && $used >= $limit) {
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
        throw new RuntimeException('Anbieter nicht erreichbar: ' . $err);
    }
    $data = json_decode((string)$raw, true);
    return [$status, is_array($data) ? $data : null, (string)$raw];
}

function aiHttpError(string $who, int $status, ?array $data, string $raw): RuntimeException
{
    $msg = $data['error']['message'] ?? (is_string($data['error'] ?? null) ? $data['error'] : null) ?? substr(strip_tags($raw), 0, 200);
    $hint = $status === 401 || $status === 403 ? ' – API-Schlüssel prüfen' : ($status === 429 ? ' – Anbieter-Limit oder Guthaben erschöpft' : '');
    return new RuntimeException("$who: HTTP $status – $msg$hint");
}

function aiAnthropicClient(string $key): \Anthropic\Client
{
    $autoload = __DIR__ . '/php/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Anthropic-SDK fehlt (Ordner lib/php). Bitte mit hochladen oder „composer install“ ausführen.');
    }
    require_once $autoload;
    return new \Anthropic\Client(apiKey: $key);
}

function aiCallClaude(string $key, string $model, string $userText): array
{
    $client = aiAnthropicClient($key);
    try {
        // Server-seitiger Ausweich-Versuch auf ein anderes Modell, falls die Anfrage abgelehnt wird
        $msg = $client->beta->messages->create(
            model: $model,
            maxTokens: 16000,
            system: aiSystemPrompt(),
            messages: [['role' => 'user', 'content' => $userText]],
            outputConfig: ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => aiSchema()]],
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );
    } catch (\Anthropic\Core\Exceptions\AuthenticationException $e) {
        throw new RuntimeException('Claude: API-Schlüssel ungültig');
    } catch (\Anthropic\Core\Exceptions\RateLimitException $e) {
        throw new RuntimeException('Claude: Anbieter-Limit erreicht, bitte kurz warten');
    } catch (\Throwable $e) {
        throw new RuntimeException('Claude: ' . aiShortError($e));
    }
    if ($msg->stopReason === 'refusal') {
        throw new RuntimeException('Claude hat die Anfrage abgelehnt' . ($msg->stopDetails?->explanation ? ': ' . $msg->stopDetails->explanation : '.'));
    }
    if ($msg->stopReason === 'max_tokens') {
        throw new RuntimeException('Die Antwort war zu lang (zu viele Teile). Bitte den Wunsch vereinfachen.');
    }
    $text = '';
    foreach ($msg->content as $block) {
        if ($block->type === 'text') {
            $text .= $block->text;
        }
    }
    return ['plan' => json_decode($text, true), 'in' => $msg->usage->inputTokens, 'out' => $msg->usage->outputTokens, 'model' => $msg->model];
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

function aiListModels(string $provider): array
{
    $s = aiSettings();
    $key = aiKey($s, $provider);
    if ($key === '') {
        respond(400, ['error' => 'Zuerst einen API-Schlüssel hinterlegen']);
    }
    try {
        if ($provider === 'claude') {
            $client = aiAnthropicClient($key);
            $ids = [];
            foreach ($client->models->list()->pagingEachItem() as $m) {
                $ids[] = $m->id;
            }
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
    } catch (\Anthropic\Core\Exceptions\AuthenticationException $e) {
        respond(502, ['error' => 'Claude: API-Schlüssel ungültig']);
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
    if ($key === '') {
        respond(400, ['error' => 'Für diesen Anbieter ist kein API-Schlüssel hinterlegt.']);
    }
    $model = (string)($s['providers'][$provider]['model'] ?? '');
    if ($model === '') {
        respond(400, ['error' => 'Bitte im KI-Einstellungsdialog ein Modell wählen („Modelle laden“).']);
    }
    aiCountRequest($s);
    @set_time_limit(300);
    $userText = aiUserText($prompt, is_array($req['context'] ?? null) ? $req['context'] : []);
    try {
        $r = match ($provider) {
            'claude' => aiCallClaude($key, $model, $userText),
            'openai' => aiCallOpenAI($key, $model, $userText),
            'gemini' => aiCallGemini($key, $model, $userText),
        };
    } catch (\Throwable $e) {
        respond(502, ['error' => $e instanceof RuntimeException ? $e->getMessage() : aiShortError($e)]);
    }
    $prices = aiPrices($s, $provider, $provider === 'claude' && isset(AI_CLAUDE_PRICES[$r['model']]) ? $r['model'] : $model);
    $cost = $prices ? ($r['in'] * $prices[0] + $r['out'] * $prices[1]) / 1e6 : null;
    aiRecordUsage($provider, $r['in'], $r['out'], $cost);
    try {
        $plan = aiCleanPlan($r['plan']);
    } catch (RuntimeException $e) {
        respond(502, ['error' => $e->getMessage()]);
    }
    return ['success' => true, 'provider' => $provider, 'model' => $r['model'], 'plan' => $plan,
        'usage' => ['inputTokens' => $r['in'], 'outputTokens' => $r['out'], 'cost' => $cost], 'fx' => aiFx($s)];
}
