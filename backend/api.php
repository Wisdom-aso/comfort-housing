<?php
declare(strict_types=1);

/**
 * Comfort Housing | LAUTECH  —  api.php  (single-file PHP REST backend)
 *
 *  - PHP >= 8.1  (pdo_mysql, curl, json, mbstring, fileinfo)
 *  - Frontend and backend live on DIFFERENT origins: CORS + Bearer-token auth (no cookies).
 *  - Every secret/config value comes from real environment variables or a `.env` file
 *    (real env vars win). See .env.example.
 *  - Creates the MySQL database (when the DB user may), the schema and demo seed data.
 *  - Payments: Interswitch Web Checkout (inline). The browser is NEVER trusted: every payment is
 *    confirmed server-side with Interswitch's gettransaction.json requery (code 00 + exact amount).
 *  - Escrow: paid money is HELD until the 6-digit key-handover code is entered (student or landlord).
 *  - Google Maps Platform (optional): geocoding, walking directions (Routes API), static map proxy.
 *
 *  URL styles (all equivalent):  /api.php/hostels   /api.php?r=/hostels   /api/hostels (.htaccess)
 *  CLI: php api.php migrate | seed | reconcile | health
 */

const APP_NAME        = 'Comfort Housing API';
const APP_VERSION     = '2.0.0';
const SCHEMA_VERSION  = 1;
const RESERVE_MINUTES = 30;   // an unpaid booking reserves a room this long
const CODE_MAX_TRIES  = 5;    // wrong key-handover codes before the escrow locks
const HOSTEL_TYPES    = ['Self-contain', 'Single Room', '2-Bedroom Flat'];

/* ==========================================================================
 * 1. ENV
 * ======================================================================== */

final class Env
{
    private static array $file = [];

    public static function load(): void
    {
        foreach ([__DIR__ . '/.env', dirname(__DIR__) . '/.env'] as $path) {
            if (is_readable($path)) {
                self::parse($path);
                return;
            }
        }
    }

    private static function parse(string $path): void
    {
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = substr($line, 7);
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            $val = trim(substr($line, $eq + 1));
            if ($val !== '' && ($val[0] === '"' || $val[0] === "'")) {
                $q   = $val[0];
                $end = strrpos($val, $q);
                $val = ($end !== false && $end > 0) ? substr($val, 1, $end - 1) : substr($val, 1);
                if ($q === '"') {
                    $val = str_replace(['\\n', '\\"'], ["\n", '"'], $val);
                }
            } else {
                $val = trim((string) preg_replace('/\s+#.*$/', '', $val));
            }
            self::$file[$key] = $val;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $real = getenv($key);
        if ($real !== false && $real !== '') {
            return $real;
        }
        $v = self::$file[$key] ?? null;
        return ($v === null || $v === '') ? $default : $v;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        return $v === null ? $default : in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key);
        return ($v !== null && is_numeric($v)) ? (int) $v : $default;
    }
}

Env::load();
date_default_timezone_set('UTC');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

function is_debug(): bool
{
    return Env::bool('APP_DEBUG', false);
}

function is_prod(): bool
{
    return Env::get('APP_ENV', 'production') === 'production';
}

/* ==========================================================================
 * 2. HTTP LAYER
 * ======================================================================== */

final class ApiError extends RuntimeException
{
    public function __construct(
        public int $status,
        public string $errCode,
        string $message,
        public array $details = [],
        public array $headers = []
    ) {
        parent::__construct($message, $status);
    }
}

function send_json(array $payload, int $status): never
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDOUT, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        exit($status >= 400 ? 1 : 0);
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function respond(mixed $data, int $status = 200, array $meta = []): never
{
    $out = ['ok' => true, 'data' => $data];
    if ($meta) {
        $out['meta'] = $meta;
    }
    send_json($out, $status);
}

function request_id(): string
{
    static $id = null;
    return $id ??= bin2hex(random_bytes(6));
}

set_exception_handler(function (Throwable $e): void {
    if ($e instanceof ApiError) {
        foreach ($e->headers as $h) {
            header($h);
        }
        $err = ['code' => $e->errCode, 'message' => $e->getMessage(), 'request_id' => request_id()];
        if ($e->details) {
            $err['details'] = $e->details;
        }
        send_json(['ok' => false, 'error' => $err], $e->status);
    }
    error_log('[' . request_id() . '] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $err = ['code' => 'server_error', 'message' => 'Something went wrong on our side. Please try again.', 'request_id' => request_id()];
    if (is_debug()) {
        $err['debug'] = $e->getMessage();
    }
    send_json(['ok' => false, 'error' => $err], 500);
});

function raw_body(): string
{
    static $raw = null;
    if ($raw === null) {
        $raw = (string) file_get_contents('php://input');
        if (strlen($raw) > 1_048_576) {
            throw new ApiError(413, 'payload_too_large', 'Request body is too large.');
        }
    }
    return $raw;
}

function json_body(): array
{
    $raw = raw_body();
    if ($raw === '') {
        return $_POST ?: [];
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        throw new ApiError(400, 'invalid_json', 'Request body must be valid JSON.');
    }
    return $d;
}

function qs(string $key, ?string $default = null): ?string
{
    $v = $_GET[$key] ?? null;
    if (!is_string($v)) {
        return $default;
    }
    $v = trim($v);
    return $v === '' ? $default : $v;
}

function clean_str(mixed $v, int $max): string
{
    $s = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', is_scalar($v) ? (string) $v : ''));
    return mb_substr($s, 0, $max);
}

function validation_error(array $fields, string $msg = 'Some fields are invalid.'): never
{
    throw new ApiError(422, 'validation_failed', $msg, $fields);
}

function client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (Env::bool('TRUST_PROXY', false)) {
        $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($xff !== '') {
            $first = trim(explode(',', $xff)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
    }
    return $ip;
}

function origin_allowed(string $origin): bool
{
    $allowed = array_filter(array_map('trim', explode(',', (string) Env::get('CORS_ALLOWED_ORIGINS', ''))));
    return in_array('*', $allowed, true) || in_array(rtrim($origin, '/'), array_map(fn($o) => rtrim($o, '/'), $allowed), true);
}

function send_security_headers(bool $cors): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex');
    header('X-Request-Id: ' . request_id());
    header('Cache-Control: no-store');
    if (is_prod()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    if ($cors) {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && origin_allowed($origin)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
            header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Auth-Token, X-Admin-Key');
            header('Access-Control-Expose-Headers: X-Request-Id, Content-Range, Accept-Ranges');
            header('Access-Control-Max-Age: 86400');
        }
    }
}

function request_path(): string
{
    if (!empty($_GET['r']) && is_string($_GET['r'])) {
        return '/' . trim($_GET['r'], '/');
    }
    if (!empty($_SERVER['PATH_INFO'])) {
        return '/' . trim((string) $_SERVER['PATH_INFO'], '/');
    }
    $uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $script = $_SERVER['SCRIPT_NAME'] ?? '/api.php';
    if (str_starts_with($uri, $script)) {
        $uri = substr($uri, strlen($script));
    }
    $uri = '/' . trim($uri, '/');
    if ($uri === '/api' || str_starts_with($uri, '/api/')) {
        $uri = substr($uri, 4) ?: '/';
    }
    return $uri === '' ? '/' : $uri;
}

function rate_limit(string $bucket, int $max, int $window = 60): void
{
    $db  = db();
    $key = substr($bucket . ':' . client_ip(), 0, 100);
    $win = intdiv(time(), $window) * $window;
    $db->prepare('INSERT INTO rate_limits (k, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1')->execute([$key, $win]);
    $st = $db->prepare('SELECT hits FROM rate_limits WHERE k = ? AND window_start = ?');
    $st->execute([$key, $win]);
    $hits = (int) $st->fetchColumn();
    if (random_int(1, 100) === 1) {
        $db->prepare('DELETE FROM rate_limits WHERE window_start < ?')->execute([time() - 7200]);
    }
    if ($hits > $max) {
        throw new ApiError(429, 'rate_limited', 'Too many requests. Please slow down.', [], ['Retry-After: ' . max(1, $win + $window - time())]);
    }
}

function iso(?string $mysqlUtc): ?string
{
    return $mysqlUtc ? str_replace(' ', 'T', $mysqlUtc) . 'Z' : null;
}

/* ==========================================================================
 * 3. DATABASE (connect, auto-create DB, migrate, seed)
 * ======================================================================== */

function env_first(array $keys, ?string $default = null): ?string
{
    foreach ($keys as $k) {
        $v = Env::get($k);
        if ($v !== null) {
            return $v;
        }
    }
    return $default;
}

function db_connect(): PDO
{
    // DB_* wins; Clever Cloud's MYSQL_ADDON_* variables are the fallback.
    $host = env_first(['DB_HOST', 'MYSQL_ADDON_HOST'], '127.0.0.1');
    $port = (int) env_first(['DB_PORT', 'MYSQL_ADDON_PORT'], '3306');
    $name = env_first(['DB_NAME', 'MYSQL_ADDON_DB'], 'comfort_housing');
    $user = env_first(['DB_USER', 'MYSQL_ADDON_USER'], 'root');
    $pass = env_first(['DB_PASS', 'MYSQL_ADDON_PASSWORD'], '');

    $opts = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 10,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+00:00', sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'",
    ];
    $ca = Env::get('DB_SSL_CA');
    if ($ca) {
        $opts[PDO::MYSQL_ATTR_SSL_CA] = $ca;
    }

    try {
        return new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", (string) $user, (string) $pass, $opts);
    } catch (PDOException $e) {
        $unknownDb = ((int) $e->getCode() === 1049) || stripos($e->getMessage(), 'Unknown database') !== false;
        if (!$unknownDb || !Env::bool('DB_AUTO_CREATE', true)) {
            throw $e;
        }
    }

    // Database does not exist yet -> create it (needs CREATE privilege; hosted DBs normally pre-exist).
    $server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", (string) $user, (string) $pass, $opts);
    $safe   = str_replace('`', '', (string) $name);
    $server->exec("CREATE DATABASE IF NOT EXISTS `{$safe}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    return new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", (string) $user, (string) $pass, $opts);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $conn = db_connect();
    schema_ready($conn);
    return $pdo = $conn;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function schema_ready(PDO $db): void
{
    $ver = 0;
    try {
        $ver = (int) $db->query("SELECT v FROM meta WHERE k = 'schema_version'")->fetchColumn();
    } catch (PDOException $e) {
        $ver = 0;
    }
    if ($ver >= SCHEMA_VERSION) {
        return;
    }
    if (!Env::bool('DB_AUTO_MIGRATE', true)) {
        throw new ApiError(503, 'schema_missing', 'Database schema is not installed. Run: php api.php migrate');
    }
    run_migrations($db);
    if (Env::bool('DB_AUTO_SEED', true)) {
        seed_data($db);
    }
}

function schema_sql(): array
{
    $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    return [
        "CREATE TABLE IF NOT EXISTS meta (
            k VARCHAR(64) NOT NULL PRIMARY KEY,
            v VARCHAR(255) NOT NULL
        ){$t}",

        "CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            role VARCHAR(10) NOT NULL,
            name VARCHAR(120) NOT NULL,
            email VARCHAR(190) NOT NULL,
            phone VARCHAR(32) NULL,
            pass_hash VARCHAR(255) NOT NULL,
            nin_hash CHAR(64) NULL,
            nin_last4 CHAR(4) NULL,
            kyc VARCHAR(12) NOT NULL DEFAULT 'verified',
            is_seed TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_email (email)
        ){$t}",

        "CREATE TABLE IF NOT EXISTS sessions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_token (token_hash),
            KEY idx_user (user_id),
            CONSTRAINT fk_sess_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ){$t}",

        "CREATE TABLE IF NOT EXISTS hostels (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            owner_id INT UNSIGNED NOT NULL,
            name VARCHAR(150) NOT NULL,
            area VARCHAR(80) NOT NULL,
            gate VARCHAR(150) NOT NULL DEFAULT 'Main Gate',
            type VARCHAR(40) NOT NULL,
            price_naira BIGINT UNSIGNED NOT NULL,
            walk SMALLINT UNSIGNED NOT NULL DEFAULT 10,
            rooms SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            vacant SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            phone VARCHAR(32) NOT NULL,
            description TEXT NULL,
            amenities TEXT NULL,
            img VARCHAR(500) NULL,
            photos TEXT NULL,
            video VARCHAR(500) NULL,
            direction_video VARCHAR(500) NULL,
            address VARCHAR(255) NULL,
            lat DECIMAL(10,7) NULL,
            lng DECIMAL(10,7) NULL,
            gate_lat DECIMAL(10,7) NULL,
            gate_lng DECIMAL(10,7) NULL,
            geo_source VARCHAR(12) NOT NULL DEFAULT 'none',
            is_published TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_owner (owner_id),
            KEY idx_area (area),
            CONSTRAINT fk_hostel_owner FOREIGN KEY (owner_id) REFERENCES users(id)
        ){$t}",

        "CREATE TABLE IF NOT EXISTS media (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            uid CHAR(16) NOT NULL,
            owner_id INT UNSIGNED NOT NULL,
            kind VARCHAR(10) NOT NULL,
            name VARCHAR(190) NOT NULL,
            size INT UNSIGNED NOT NULL,
            mime VARCHAR(60) NOT NULL,
            file VARCHAR(40) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_uid (uid),
            KEY idx_owner (owner_id),
            CONSTRAINT fk_media_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
        ){$t}",

        "CREATE TABLE IF NOT EXISTS bookings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            ref VARCHAR(40) NOT NULL,
            hostel_id INT UNSIGNED NOT NULL,
            hostel_name VARCHAR(150) NOT NULL,
            owner_id INT UNSIGNED NOT NULL,
            student_id INT UNSIGNED NOT NULL,
            rent_kobo BIGINT UNSIGNED NOT NULL,
            amount_kobo BIGINT UNSIGNED NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending_payment',
            code CHAR(6) NOT NULL,
            code_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            gateway_ref VARCHAR(80) NULL,
            gateway_code VARCHAR(12) NULL,
            gateway_desc VARCHAR(190) NULL,
            note VARCHAR(255) NULL,
            paid_at DATETIME NULL,
            released_at DATETIME NULL,
            payout_status VARCHAR(12) NOT NULL DEFAULT 'pending',
            payout_reference VARCHAR(80) NULL,
            payout_at DATETIME NULL,
            ip VARCHAR(45) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ref (ref),
            KEY idx_hostel_status (hostel_id, status),
            KEY idx_student (student_id),
            KEY idx_owner (owner_id),
            CONSTRAINT fk_book_hostel FOREIGN KEY (hostel_id) REFERENCES hostels(id),
            CONSTRAINT fk_book_student FOREIGN KEY (student_id) REFERENCES users(id)
        ){$t}",

        "CREATE TABLE IF NOT EXISTS payment_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            source VARCHAR(12) NOT NULL,
            event VARCHAR(60) NOT NULL,
            ref VARCHAR(40) NULL,
            payload TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_ref (ref)
        ){$t}",

        "CREATE TABLE IF NOT EXISTS geo_cache (
            cache_key VARCHAR(100) NOT NULL PRIMARY KEY,
            payload MEDIUMTEXT NOT NULL,
            expires_at DATETIME NOT NULL,
            KEY idx_exp (expires_at)
        ){$t}",

        "CREATE TABLE IF NOT EXISTS rate_limits (
            k VARCHAR(100) NOT NULL,
            window_start INT UNSIGNED NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (k, window_start)
        ){$t}",
    ];
}

function run_migrations(PDO $db): void
{
    $locked = (int) $db->query("SELECT GET_LOCK('ch_migrate', 20)")->fetchColumn();
    try {
        foreach (schema_sql() as $sql) {
            $db->exec($sql);
        }
        $db->prepare("REPLACE INTO meta (k, v) VALUES ('schema_version', ?)")->execute([(string) SCHEMA_VERSION]);
    } finally {
        if ($locked === 1) {
            $db->query("SELECT RELEASE_LOCK('ch_migrate')");
        }
    }
}

/** Demo listings (same three as the original frontend). Owners are non-loginable seed accounts. */
function seed_data(PDO $db): void
{
    if ((int) $db->query('SELECT COUNT(*) FROM hostels')->fetchColumn() > 0) {
        return;
    }
    $owners = [
        ['Mrs. Adeyemi', 'seed-adeyemi@seed.invalid', '0803 123 4567', 'verified'],
        ['Mr. Oladipo',  'seed-oladipo@seed.invalid', '0810 987 6543', 'pending'],
        ['Mrs. Bello',   'seed-bello@seed.invalid',   '0705 555 1212', 'verified'],
    ];
    $insU = $db->prepare("INSERT INTO users (role, name, email, phone, pass_hash, kyc, is_seed) VALUES ('landlord', ?, ?, ?, ?, ?, 1)");
    $ids  = [];
    foreach ($owners as $o) {
        $insU->execute([$o[0], $o[1], $o[2], password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), $o[3]]);
        $ids[] = (int) $db->lastInsertId();
    }
    $img = fn(string $id) => 'https://images.unsplash.com/' . $id . '?w=900&q=80';
    $hostels = [
        [$ids[0], 'Peace Lodge', 'Under G', 'Main Gate', 'Self-contain', 280000, 8, 6, 3, '0803 123 4567', $img('photo-1555854877-bab0e564b8d5'), 'https://www.w3schools.com/html/mov_bbb.mp4', 'Quiet compound, borehole water, prepaid meter.', ['Water', 'Light', 'Security', 'Kitchen']],
        [$ids[1], 'Grace Court', 'Yoaco', 'Yoaco Gate', 'Single Room', 180000, 12, 10, 0, '0810 987 6543', $img('photo-1522708323590-d24dbb6b0267'), '', 'Close to Yoaco market. Shared kitchen.', ['Water', 'Security', 'Kitchen']],
        [$ids[2], 'Sunrise Hostel', 'Under G', 'Main Gate', '2-Bedroom Flat', 420000, 5, 4, 2, '0705 555 1212', $img('photo-1502672260266-1c1ef2d93688'), 'https://www.w3schools.com/html/mov_bbb.mp4', 'New building, tiled rooms, generator backup.', ['Water', 'Light', 'Security', 'Generator']],
    ];
    $ins = $db->prepare('INSERT INTO hostels (owner_id, name, area, gate, type, price_naira, walk, rooms, vacant, phone, img, photos, video, description, amenities) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($hostels as $h) {
        $ins->execute([$h[0], $h[1], $h[2], $h[3], $h[4], $h[5], $h[6], $h[7], $h[8], $h[9], $h[10], json_encode([$h[10]]), $h[11], $h[12], json_encode($h[13])]);
    }
}

/* ==========================================================================
 * 4. MONEY, SHAPERS, SMALL HELPERS
 * ======================================================================== */

function naira(int $kobo): int|float
{
    return $kobo % 100 === 0 ? intdiv($kobo, 100) : $kobo / 100;
}

function dec_json(?string $s): array
{
    if (!$s) {
        return [];
    }
    $d = json_decode($s, true);
    return is_array($d) ? array_values($d) : [];
}

function reserved_sql(): string
{
    return "(SELECT COUNT(*) FROM bookings b WHERE b.hostel_id = h.id AND (b.status = 'held' OR (b.status = 'pending_payment' AND b.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . RESERVE_MINUTES . " MINUTE))))";
}

function hostel_select(string $where = '', string $tail = ''): string
{
    return 'SELECT h.*, u.name AS owner_name, u.kyc AS owner_kyc, ' . reserved_sql() . " AS reserved
            FROM hostels h JOIN users u ON u.id = h.owner_id {$where} {$tail}";
}

function gmaps_dir_url(array $h): string
{
    $origin = ($h['gate_lat'] !== null && $h['gate_lng'] !== null)
        ? ((float) $h['gate_lat']) . ',' . ((float) $h['gate_lng'])
        : $h['gate'] . ', LAUTECH, Ogbomoso, Nigeria';
    $dest = ($h['lat'] !== null && $h['lng'] !== null)
        ? ((float) $h['lat']) . ',' . ((float) $h['lng'])
        : (($h['address'] ?: $h['name'] . ', ' . $h['area']) . ', Ogbomoso, Nigeria');
    return 'https://www.google.com/maps/dir/?api=1&travelmode=walking&origin=' . rawurlencode($origin) . '&destination=' . rawurlencode($dest);
}

function shape_hostel(array $h, bool $private = false): array
{
    $vacant   = (int) $h['vacant'];
    $reserved = (int) ($h['reserved'] ?? 0);
    $out = [
        'id'             => (int) $h['id'],
        'name'           => $h['name'],
        'area'           => $h['area'],
        'gate'           => $h['gate'],
        'type'           => $h['type'],
        'price'          => (int) $h['price_naira'],
        'walk'           => (int) $h['walk'],
        'rooms'          => (int) $h['rooms'],
        'vacant'         => $vacant,
        'reserved'       => $reserved,
        'available'      => max(0, $vacant - $reserved),
        'owner'          => $h['owner_name'] ?? '',
        'ownerId'        => (int) $h['owner_id'],
        'kyc'            => $h['owner_kyc'] ?? 'missing',
        'img'            => $h['img'] ?? '',
        'photos'         => dec_json($h['photos'] ?? null),
        'video'          => $h['video'] ?? '',
        'directionVideo' => $h['direction_video'] ?? '',
        'desc'           => $h['description'] ?? '',
        'amenities'      => dec_json($h['amenities'] ?? null),
        'address'        => $h['address'] ?? '',
        'location'       => [
            'lat' => $h['lat'] !== null ? (float) $h['lat'] : null,
            'lng' => $h['lng'] !== null ? (float) $h['lng'] : null,
            'gate_lat' => $h['gate_lat'] !== null ? (float) $h['gate_lat'] : null,
            'gate_lng' => $h['gate_lng'] !== null ? (float) $h['gate_lng'] : null,
            'geo_source' => $h['geo_source'],
        ],
        'directions_url' => gmaps_dir_url($h),
        'updated'        => iso($h['updated_at'] ?? null),
    ];
    if ($private) {
        $out['phone'] = $h['phone'];
    }
    return $out;
}

function shape_booking(array $b): array
{
    $unlocked = in_array($b['status'], ['held', 'released'], true);
    $out = [
        'id'          => $b['ref'],
        'ref'         => $b['ref'],
        'hostelId'    => (int) $b['hostel_id'],
        'hostel'      => $b['hostel_name'],
        'status'      => $b['status'],
        'amount'      => naira((int) $b['amount_kobo']),
        'amount_kobo' => (int) $b['amount_kobo'],
        'rent'        => naira((int) $b['rent_kobo']),
        'demo_charge' => (int) $b['amount_kobo'] !== (int) $b['rent_kobo'],
        'gateway'     => 'Interswitch',
        'gateway_ref' => $b['gateway_ref'] ?? '',
        'created'     => iso($b['created_at']),
        'paid_at'     => iso($b['paid_at'] ?? null),
        'released_at' => iso($b['released_at'] ?? null),
        'note'        => $b['note'] ?? null,
        'attempts_left' => max(0, CODE_MAX_TRIES - (int) $b['code_attempts']),
        'locked'      => (int) $b['code_attempts'] >= CODE_MAX_TRIES,
    ];
    if ($b['status'] === 'held') {
        $out['code'] = $b['code'];       // only the paying student ever receives this (see h_my_bookings)
    }
    if ($unlocked && isset($b['hostel_phone'])) {
        $out['landlord'] = ['name' => $b['owner_name'] ?? '', 'phone' => $b['hostel_phone']];
    }
    return $out;
}

function app_key(): string
{
    $k = Env::get('APP_KEY');
    if ($k && strlen($k) >= 16) {
        return $k;
    }
    if (is_prod()) {
        throw new ApiError(503, 'server_misconfigured', 'APP_KEY is not set on the server.');
    }
    return 'dev-only-insecure-key-change-me';
}

/* ==========================================================================
 * 5. GENERIC HTTP CLIENT (cURL)
 * ======================================================================== */

function http_request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
{
    $ch       = curl_init($url);
    $respType = '';
    $opts     = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HEADERFUNCTION => function ($c, string $line) use (&$respType): int {
            if (stripos($line, 'content-type:') === 0) {
                $respType = trim(substr($line, 13));
            }
            return strlen($line);
        },
    ];
    $cainfo = Env::get('CURL_CAINFO');   // XAMPP/Windows: point to cacert.pem if you see SSL errors
    if ($cainfo) {
        $opts[CURLOPT_CAINFO] = $cainfo;
    }
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $opts);
    $res    = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err    = curl_error($ch);
    curl_close($ch);
    return ['status' => $status, 'body' => $res === false ? '' : (string) $res, 'content_type' => $respType, 'error' => $err];
}

function log_event(string $source, string $event, ?string $ref, array $payload = []): void
{
    try {
        q('INSERT INTO payment_events (source, event, ref, payload) VALUES (?,?,?,?)',
            [$source, mb_substr($event, 0, 60), $ref, json_encode($payload, JSON_UNESCAPED_SLASHES)]);
    } catch (Throwable $e) {
        error_log('log_event failed: ' . $e->getMessage());
    }
}

/* ==========================================================================
 * 6. AUTH (users, sessions, KYC)
 * ======================================================================== */

function user_shape(array $u): array
{
    return [
        'id'    => (int) $u['id'],
        'name'  => $u['name'],
        'email' => $u['email'],
        'phone' => $u['phone'] ?? '',
        'role'  => $u['role'],
        'kyc'   => $u['kyc'],
        'nin_last4' => $u['nin_last4'] ?? null,
    ];
}

function bearer_token(): ?string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp((string) $k, 'Authorization') === 0) {
                $h = (string) $v;
            }
        }
    }
    if (preg_match('/^Bearer\s+([A-Za-z0-9]{40,100})$/', trim($h), $m)) {
        return $m[1];
    }
    $alt = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
    return preg_match('/^[A-Za-z0-9]{40,100}$/', $alt) ? $alt : null;
}

function auth_user(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $tok = bearer_token();
    if (!$tok) {
        return $cache = null;
    }
    $st = q('SELECT u.* FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP()', [hash('sha256', $tok)]);
    return $cache = ($st->fetch() ?: null);
}

function require_user(?string $role = null): array
{
    $u = auth_user();
    if (!$u) {
        throw new ApiError(401, 'unauthorized', 'Please log in to continue.');
    }
    if ($role !== null && $u['role'] !== $role) {
        throw new ApiError(403, 'forbidden', $role === 'student' ? 'Log in with a student account to do this.' : 'Log in with a landlord account to do this.');
    }
    return $u;
}

function start_session(int $userId): array
{
    $tok = bin2hex(random_bytes(32));
    $ttl = max(1, Env::int('SESSION_DAYS', 30));
    q('INSERT INTO sessions (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY))', [$userId, hash('sha256', $tok), $ttl]);
    if (random_int(1, 50) === 1) {
        q('DELETE FROM sessions WHERE expires_at < UTC_TIMESTAMP()');
    }
    return ['token' => $tok, 'expires_in_days' => $ttl];
}

function h_signup(): never
{
    rate_limit('auth', 10);
    $b     = json_body();
    $name  = clean_str($b['name'] ?? '', 120);
    $email = strtolower(trim((string) ($b['email'] ?? '')));
    $pass  = (string) ($b['password'] ?? $b['pass'] ?? '');
    $role  = (string) ($b['role'] ?? 'student');
    $phone = clean_str($b['phone'] ?? '', 32);
    $nin   = preg_replace('/\s+/', '', (string) ($b['nin'] ?? '')) ?? '';

    $err = [];
    if (mb_strlen($name) < 2) {
        $err['name'] = 'Enter your full name.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        $err['email'] = 'Enter a valid email address.';
    }
    if (strlen($pass) < 8 || strlen($pass) > 200) {
        $err['password'] = 'Password must be at least 8 characters.';
    }
    if (!in_array($role, ['student', 'landlord'], true)) {
        $err['role'] = 'Role must be student or landlord.';
    }
    if ($phone !== '' && !preg_match('/^[0-9+()\-\s]{7,32}$/', $phone)) {
        $err['phone'] = 'Enter a valid phone number.';
    }
    if ($nin !== '' && !preg_match('/^\d{11}$/', $nin)) {
        $err['nin'] = 'NIN must be exactly 11 digits.';
    }
    if ($err) {
        validation_error($err);
    }

    $isLandlord = $role === 'landlord';
    $kyc        = $isLandlord ? ($nin !== '' ? 'pending' : 'missing') : 'verified';
    try {
        q('INSERT INTO users (role, name, email, phone, pass_hash, nin_hash, nin_last4, kyc) VALUES (?,?,?,?,?,?,?,?)', [
            $role, $name, $email, $phone ?: null, password_hash($pass, PASSWORD_DEFAULT),
            ($isLandlord && $nin !== '') ? hash_hmac('sha256', $nin, app_key()) : null,
            ($isLandlord && $nin !== '') ? substr($nin, -4) : null,
            $kyc,
        ]);
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
            throw new ApiError(409, 'email_taken', 'That email already has an account. Log in instead.');
        }
        throw $e;
    }
    $id = (int) db()->lastInsertId();
    $u  = q('SELECT * FROM users WHERE id = ?', [$id])->fetch();
    respond(['user' => user_shape($u)] + start_session($id), 201);
}

function h_login(): never
{
    rate_limit('auth', 10);
    $b     = json_body();
    $email = strtolower(trim((string) ($b['email'] ?? '')));
    $pass  = (string) ($b['password'] ?? $b['pass'] ?? '');
    $u     = q('SELECT * FROM users WHERE email = ? AND is_seed = 0', [$email])->fetch();
    // run a hash check even for unknown emails so timing does not reveal which emails exist
    $ok = password_verify($pass, $u['pass_hash'] ?? '$2y$10$abcdefghijklmnopqrstuuK7cYx0r5QbJd1b3b0e4v4Z0Y8kQ0k9e');
    if (!$u || !$ok) {
        throw new ApiError(401, 'bad_credentials', 'Wrong email or password.');
    }
    if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
    }
    respond(['user' => user_shape($u)] + start_session((int) $u['id']));
}

function h_logout(): never
{
    if ($tok = bearer_token()) {
        q('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $tok)]);
    }
    respond(['logged_out' => true]);
}

function h_me(): never
{
    respond(user_shape(require_user()));
}

/**
 * NIN check hook. KYC_MODE=demo  -> any 11-digit NIN is accepted (clearly simulated, for hackathon demos).
 *                KYC_MODE=manual -> stays "pending" until an admin approves via POST /admin/users/{id}/kyc.
 * To go to production call NIMC / Dojah / Prembly here and return 'verified' or 'rejected'.
 */
function kyc_check_nin(string $nin): string
{
    return Env::get('KYC_MODE', 'demo') === 'demo' ? 'verified' : 'pending';
}

function h_kyc(): never
{
    rate_limit('kyc', 10);
    $u   = require_user('landlord');
    $b   = json_body();
    $nin = preg_replace('/\s+/', '', (string) ($b['nin'] ?? '')) ?? '';
    if (!preg_match('/^\d{11}$/', $nin)) {
        validation_error(['nin' => 'NIN must be exactly 11 digits.']);
    }
    $status = kyc_check_nin($nin);
    q('UPDATE users SET kyc = ?, nin_hash = ?, nin_last4 = ? WHERE id = ?', [$status, hash_hmac('sha256', $nin, app_key()), substr($nin, -4), $u['id']]);
    $fresh = q('SELECT * FROM users WHERE id = ?', [$u['id']])->fetch();
    respond(['user' => user_shape($fresh), 'simulated' => Env::get('KYC_MODE', 'demo') === 'demo']);
}

/* ==========================================================================
 * 7. HOSTELS
 * ======================================================================== */

function like(string $s): string
{
    return '%' . addcslashes($s, '%_\\') . '%';
}

function h_hostels(): never
{
    $where = ['h.is_published = 1'];
    $p     = [];
    if (($s = qs('q')) !== null) {
        $where[] = '(h.name LIKE ? OR h.area LIKE ?)';
        array_push($p, like($s), like($s));
    }
    if (($a = qs('area')) !== null && $a !== 'All') {
        $where[] = 'h.area = ?';
        $p[]     = $a;
    }
    if (($t = qs('type')) !== null) {
        $where[] = 'h.type = ?';
        $p[]     = $t;
    }
    $rows = q(hostel_select('WHERE ' . implode(' AND ', $where), 'ORDER BY h.created_at DESC, h.id DESC LIMIT 200'), $p)->fetchAll();
    respond(array_map(fn($r) => shape_hostel($r), $rows), 200, ['total' => count($rows)]);
}

function h_hostel(array $r): never
{
    $h = q(hostel_select('WHERE h.id = ? AND h.is_published = 1'), [(int) $r['id']])->fetch();
    if (!$h) {
        throw new ApiError(404, 'hostel_not_found', 'That hostel is no longer listed.');
    }
    respond(shape_hostel($h));
}

function h_my_hostels(): never
{
    $u    = require_user('landlord');
    $rows = q(hostel_select('WHERE h.owner_id = ?', 'ORDER BY h.id DESC'), [$u['id']])->fetchAll();
    respond(array_map(fn($r) => shape_hostel($r, true), $rows));
}

function valid_ref(string $ref, int $ownerId): bool
{
    if ($ref === '') {
        return true;
    }
    if (str_starts_with($ref, 'media:')) {
        $uid = substr($ref, 6);
        return (bool) preg_match('/^[a-f0-9]{16}$/', $uid)
            && (bool) q('SELECT 1 FROM media WHERE uid = ? AND owner_id = ?', [$uid, $ownerId])->fetchColumn();
    }
    return (bool) preg_match('#^https?://[^\s<>"\']{4,480}$#i', $ref);
}

function hostel_input(array $b, bool $create, int $ownerId): array
{
    $cols = [];
    $err  = [];
    $has  = fn(string $k) => array_key_exists($k, $b);

    $str = function (string $key, string $col, int $max, bool $required) use (&$cols, &$err, $b, $has, $create) {
        if (!$has($key)) {
            if ($create && $required) {
                $err[$key] = 'Required.';
            }
            return;
        }
        $v = clean_str($b[$key], $max);
        if ($required && $v === '') {
            $err[$key] = 'Required.';
            return;
        }
        $cols[$col] = $v;
    };
    $int = function (string $key, string $col, int $min, int $max, bool $required) use (&$cols, &$err, $b, $has, $create) {
        if (!$has($key)) {
            if ($create && $required) {
                $err[$key] = 'Required.';
            }
            return;
        }
        if (!is_numeric($b[$key]) || (int) $b[$key] < $min || (int) $b[$key] > $max) {
            $err[$key] = "Must be a number between {$min} and {$max}.";
            return;
        }
        $cols[$col] = (int) $b[$key];
    };

    $str('name', 'name', 150, true);
    $str('area', 'area', 80, true);
    $str('gate', 'gate', 150, false);
    $str('phone', 'phone', 32, true);
    $str('desc', 'description', 2000, false);
    $str('address', 'address', 255, false);
    $int('price', 'price_naira', 1000, 100_000_000, true);
    $int('walk', 'walk', 0, 600, false);
    $int('rooms', 'rooms', 1, 5000, true);
    $int('vacant', 'vacant', 0, 5000, true);

    if ($has('type')) {
        if (!in_array($b['type'], HOSTEL_TYPES, true)) {
            $err['type'] = 'Type must be one of: ' . implode(', ', HOSTEL_TYPES);
        } else {
            $cols['type'] = $b['type'];
        }
    } elseif ($create) {
        $err['type'] = 'Required.';
    }
    if ($has('amenities')) {
        $am = is_array($b['amenities']) ? $b['amenities'] : [];
        $am = array_slice(array_values(array_filter(array_map(fn($a) => clean_str($a, 40), $am))), 0, 16);
        $cols['amenities'] = json_encode($am);
    }
    foreach (['img' => 'img', 'video' => 'video', 'directionVideo' => 'direction_video'] as $key => $col) {
        if ($has($key)) {
            $ref = clean_str($b[$key], 500);
            if (!valid_ref($ref, $ownerId)) {
                $err[$key] = 'Unknown or unreachable media reference.';
            }
            $cols[$col] = $ref;
        }
    }
    if ($has('photos')) {
        $ph = is_array($b['photos']) ? array_slice(array_values($b['photos']), 0, 12) : [];
        $out = [];
        foreach ($ph as $p) {
            $ref = clean_str($p, 500);
            if ($ref === '') {
                continue;
            }
            if (!valid_ref($ref, $ownerId)) {
                $err['photos'] = 'Unknown or unreachable media reference.';
            }
            $out[] = $ref;
        }
        $cols['photos'] = json_encode($out);
    }
    if ($err) {
        validation_error($err);
    }
    if ($create) {
        $cols += ['gate' => 'Main Gate', 'walk' => 10];
        if (empty($cols['gate'])) {
            $cols['gate'] = 'Main Gate';
        }
    }
    return $cols;
}

function h_hostel_save(array $r = []): never
{
    $u      = require_user('landlord');
    $b      = json_body();
    $create = !isset($r['id']);
    $id     = $create ? 0 : (int) $r['id'];
    $cols   = hostel_input($b, $create, (int) $u['id']);

    $db = db();
    if ($create) {
        $cols['owner_id'] = (int) $u['id'];
        if ((int) $cols['vacant'] > (int) $cols['rooms']) {
            validation_error(['vacant' => 'Vacant rooms cannot exceed total rooms.']);
        }
        $names = implode(',', array_keys($cols));
        $db->prepare("INSERT INTO hostels ($names) VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
        $id = (int) $db->lastInsertId();
    } else {
        $db->beginTransaction();
        try {
            $cur = $db->prepare('SELECT * FROM hostels WHERE id = ? AND owner_id = ? FOR UPDATE');
            $cur->execute([$id, $u['id']]);
            $h = $cur->fetch();
            if (!$h) {
                $db->rollBack();
                throw new ApiError(404, 'hostel_not_found', 'Hostel not found.');
            }
            $rooms  = (int) ($cols['rooms'] ?? $h['rooms']);
            $vacant = (int) ($cols['vacant'] ?? $h['vacant']);
            if ($vacant > $rooms) {
                $db->rollBack();
                validation_error(['vacant' => 'Vacant rooms cannot exceed total rooms.']);
            }
            if (array_intersect_key($cols, array_flip(['name', 'area', 'gate', 'address'])) && $h['geo_source'] !== 'manual') {
                $cols += ['lat' => null, 'lng' => null, 'gate_lat' => null, 'gate_lng' => null, 'geo_source' => 'none'];
            }
            if ($cols) {
                $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($cols)));
                $db->prepare("UPDATE hostels SET $set WHERE id = ?")->execute([...array_values($cols), $id]);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
    $row = q(hostel_select('WHERE h.id = ?'), [$id])->fetch();
    respond(shape_hostel($row, true), $create ? 201 : 200);
}

function h_hostel_delete(array $r): never
{
    $u = require_user('landlord');
    $h = q(hostel_select('WHERE h.id = ? AND h.owner_id = ?'), [(int) $r['id'], $u['id']])->fetch();
    if (!$h) {
        throw new ApiError(404, 'hostel_not_found', 'Hostel not found.');
    }
    if ((int) $h['reserved'] > 0) {
        throw new ApiError(409, 'has_active_bookings', 'Students have money in escrow for this hostel. Release or resolve those bookings first.');
    }
    try {
        q('DELETE FROM hostels WHERE id = ?', [$h['id']]);
    } catch (PDOException $e) {
        // bookings history references the hostel: unpublish instead of deleting
        q('UPDATE hostels SET is_published = 0, vacant = 0 WHERE id = ?', [$h['id']]);
        respond(['deleted' => false, 'unpublished' => true]);
    }
    respond(['deleted' => true]);
}

/* ==========================================================================
 * 8. MEDIA (photos / videos stored on disk; served with Range support)
 * ======================================================================== */

function upload_dir(): string
{
    $dir = rtrim((string) Env::get('UPLOAD_DIR', __DIR__ . '/storage/uploads'), '/\\');
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new ApiError(500, 'storage_unavailable', 'Upload storage is not writable.');
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    return $dir;
}

function media_shape(array $m): array
{
    return [
        'id'      => $m['uid'],
        'ref'     => 'media:' . $m['uid'],
        'kind'    => $m['kind'],
        'name'    => $m['name'],
        'size'    => (int) $m['size'],
        'type'    => $m['mime'],
        'created' => iso($m['created_at']),
    ];
}

function h_media_upload(): never
{
    rate_limit('upload', 40);
    $u = require_user('landlord');
    $f = $_FILES['file'] ?? null;
    if (!$f || !is_array($f) || is_array($f['error'] ?? null)) {
        throw new ApiError(400, 'no_file', 'Send one file in the multipart field "file".');
    }
    if ($f['error'] !== UPLOAD_ERR_OK) {
        $msg = in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'File is larger than the server allows (' . ini_get('upload_max_filesize') . ').' : 'Upload failed (code ' . (int) $f['error'] . ').';
        throw new ApiError(413, 'upload_failed', $msg);
    }
    if (!is_uploaded_file($f['tmp_name'])) {
        throw new ApiError(400, 'bad_upload', 'Invalid upload.');
    }
    $fi   = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $fi->file($f['tmp_name']);
    $map  = [
        'image/jpeg' => ['photo', 'jpg'], 'image/png' => ['photo', 'png'], 'image/webp' => ['photo', 'webp'], 'image/gif' => ['photo', 'gif'],
        'video/mp4' => ['video', 'mp4'], 'video/webm' => ['video', 'webm'], 'video/quicktime' => ['video', 'mov'],
    ];
    if (!isset($map[$mime])) {
        throw new ApiError(415, 'unsupported_type', 'Only JPG, PNG, WEBP, GIF photos and MP4, WEBM, MOV videos are allowed.');
    }
    [$kind, $ext] = $map[$mime];
    $size  = (int) $f['size'];
    $limit = ($kind === 'photo' ? Env::int('MEDIA_MAX_PHOTO_MB', 10) : Env::int('MEDIA_MAX_VIDEO_MB', 60)) * 1_048_576;
    if ($size <= 0 || $size > $limit) {
        throw new ApiError(413, 'file_too_large', 'That ' . $kind . ' is larger than ' . intdiv($limit, 1_048_576) . ' MB.');
    }
    $used = (int) q('SELECT COALESCE(SUM(size),0) FROM media WHERE owner_id = ?', [$u['id']])->fetchColumn();
    if ($used + $size > Env::int('MEDIA_QUOTA_MB', 500) * 1_048_576) {
        throw new ApiError(413, 'quota_exceeded', 'Storage quota reached. Delete old uploads in My Uploads.');
    }
    $uid  = bin2hex(random_bytes(8));
    $file = $uid . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], upload_dir() . '/' . $file)) {
        throw new ApiError(500, 'storage_unavailable', 'Could not save the file.');
    }
    $name = clean_str(pathinfo((string) $f['name'], PATHINFO_FILENAME), 150) ?: 'upload';
    q('INSERT INTO media (uid, owner_id, kind, name, size, mime, file) VALUES (?,?,?,?,?,?,?)', [$uid, $u['id'], $kind, $name . '.' . $ext, $size, $mime, $file]);
    $m = q('SELECT * FROM media WHERE uid = ?', [$uid])->fetch();
    respond(media_shape($m), 201);
}

function h_my_media(): never
{
    $u    = require_user('landlord');
    $rows = q('SELECT * FROM media WHERE owner_id = ? ORDER BY id DESC', [$u['id']])->fetchAll();
    $used = (int) q('SELECT COALESCE(SUM(size),0) FROM media WHERE owner_id = ?', [$u['id']])->fetchColumn();
    respond(array_map('media_shape', $rows), 200, ['used_bytes' => $used, 'quota_bytes' => Env::int('MEDIA_QUOTA_MB', 500) * 1_048_576]);
}

function h_media_rename(array $r): never
{
    $u    = require_user('landlord');
    $name = clean_str(json_body()['name'] ?? '', 190);
    if ($name === '') {
        validation_error(['name' => 'Enter a file name.']);
    }
    $st = q('UPDATE media SET name = ? WHERE uid = ? AND owner_id = ?', [$name, $r['uid'], $u['id']]);
    if ($st->rowCount() === 0 && !q('SELECT 1 FROM media WHERE uid = ? AND owner_id = ?', [$r['uid'], $u['id']])->fetchColumn()) {
        throw new ApiError(404, 'media_not_found', 'File not found.');
    }
    respond(media_shape(q('SELECT * FROM media WHERE uid = ?', [$r['uid']])->fetch()));
}

function h_media_delete(array $r): never
{
    $u = require_user('landlord');
    $m = q('SELECT * FROM media WHERE uid = ? AND owner_id = ?', [$r['uid'], $u['id']])->fetch();
    if (!$m) {
        throw new ApiError(404, 'media_not_found', 'File not found.');
    }
    $ref = 'media:' . $m['uid'];
    foreach (q('SELECT * FROM hostels WHERE owner_id = ?', [$u['id']])->fetchAll() as $h) {
        $photos = array_values(array_filter(dec_json($h['photos']), fn($p) => $p !== $ref));
        q('UPDATE hostels SET photos = ?, img = ?, video = ?, direction_video = ? WHERE id = ?', [
            json_encode($photos),
            $h['img'] === $ref ? ($photos[0] ?? '') : $h['img'],
            $h['video'] === $ref ? '' : $h['video'],
            $h['direction_video'] === $ref ? '' : $h['direction_video'],
            $h['id'],
        ]);
    }
    q('DELETE FROM media WHERE id = ?', [$m['id']]);
    @unlink(upload_dir() . '/' . $m['file']);
    respond(['deleted' => true]);
}

/** Public: <img>/<video> tags point here. Supports HTTP Range so videos can seek. */
function h_media_file(array $r): never
{
    $m = q('SELECT * FROM media WHERE uid = ?', [$r['uid']])->fetch();
    $path = $m ? upload_dir() . '/' . $m['file'] : '';
    if (!$m || !is_file($path)) {
        throw new ApiError(404, 'media_not_found', 'File not found.');
    }
    $size  = (int) filesize($path);
    $start = 0;
    $end   = $size - 1;
    $code  = 200;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $mm) && ($mm[1] !== '' || $mm[2] !== '')) {
        if ($mm[1] === '') {
            $start = max(0, $size - (int) $mm[2]);
        } else {
            $start = (int) $mm[1];
            $end   = $mm[2] !== '' ? min((int) $mm[2], $size - 1) : $end;
        }
        if ($start > $end || $start >= $size) {
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        $code = 206;
    }
    http_response_code($code);
    header('Content-Type: ' . $m['mime']);
    header('Accept-Ranges: bytes');
    header('Cache-Control: public, max-age=31536000, immutable');
    header('Cross-Origin-Resource-Policy: cross-origin');
    header('Content-Length: ' . ($end - $start + 1));
    if ($code === 206) {
        header("Content-Range: bytes {$start}-{$end}/{$size}");
    }
    if (qs('dl') === '1') {
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $m['name']) . '"');
    }
    @set_time_limit(0);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $fh = fopen($path, 'rb');
    fseek($fh, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fh)) {
        $chunk = fread($fh, min(8192, $left));
        if ($chunk === false) {
            break;
        }
        echo $chunk;
        $left -= strlen($chunk);
        flush();
    }
    fclose($fh);
    exit;
}

/* ==========================================================================
 * 9. INTERSWITCH (Web Checkout) + ESCROW
 * ======================================================================== */

function isw_mode(): string
{
    return strtoupper((string) Env::get('ISW_MODE', 'LIVE')) === 'TEST' ? 'TEST' : 'LIVE';
}

function isw_script_url(): string
{
    return Env::get('ISW_SCRIPT_URL')
        ?: (isw_mode() === 'TEST' ? 'https://newwebpay-sandbox.interswitchng.com/inline-checkout.js' : 'https://newwebpay.interswitchng.com/inline-checkout.js');
}

function isw_verify_base(): string
{
    return rtrim((string) (Env::get('ISW_VERIFY_BASE_URL') ?: (isw_mode() === 'TEST' ? 'https://sandbox.interswitchng.com' : 'https://webpay.interswitchng.com')), '/');
}

function isw_ready(): void
{
    if (!Env::get('ISW_MERCHANT_CODE') || !Env::get('ISW_PAY_ITEM_ID')) {
        throw new ApiError(503, 'interswitch_not_configured', 'Payments are not configured on the server (ISW_MERCHANT_CODE / ISW_PAY_ITEM_ID).');
    }
}

/** What gets charged. ISW_AMOUNT_OVERRIDE_NGN lets a hackathon team test LIVE with e.g. NGN 10 instead of the full rent. */
function charge_kobo(int $rentKobo): int
{
    $o = (int) Env::int('ISW_AMOUNT_OVERRIDE_NGN', 0);
    return $o > 0 ? $o * 100 : $rentKobo;
}

function payment_request(array $b, array $u): array
{
    return [
        'merchant_code' => Env::get('ISW_MERCHANT_CODE'),
        'pay_item_id'   => Env::get('ISW_PAY_ITEM_ID'),
        'txn_ref'       => $b['ref'],
        'amount'        => (int) $b['amount_kobo'],       // KOBO
        'currency'      => 566,                            // NGN
        'mode'          => isw_mode(),
        'script_url'    => isw_script_url(),
        'cust_id'       => $u['email'],
        'cust_email'    => $u['email'],
        'cust_name'     => $u['name'],
        'pay_item_name' => 'Comfort Housing: ' . $b['hostel_name'],
    ];
}

/** Server-side requery (the only source of truth for whether money moved). */
function isw_requery(string $ref, int $amountKobo): array
{
    $url = isw_verify_base() . '/collections/api/v1/gettransaction.json?' . http_build_query([
        'merchantcode' => Env::get('ISW_MERCHANT_CODE'), 'transactionreference' => $ref, 'amount' => $amountKobo,
    ]);
    $headers = ['Accept: application/json'];
    if ($extra = Env::get('ISW_VERIFY_EXTRA_HEADERS')) {      // optional JSON {"Header":"value"} if your account needs a Hash/auth header
        foreach ((array) json_decode($extra, true) as $k => $v) {
            $headers[] = $k . ': ' . $v;
        }
    }
    $res = http_request('GET', $url, $headers, null, 20);
    if ($res['status'] === 0) {
        error_log('Interswitch requery unreachable: ' . $res['error']);
        return ['reachable' => false, 'code' => '', 'desc' => 'Could not reach Interswitch. Try again in a moment.', 'amount' => null, 'ref' => null, 'raw' => null];
    }
    $d = json_decode($res['body'], true);
    if (!is_array($d)) {
        return ['reachable' => true, 'code' => '', 'desc' => 'Interswitch has no record of this transaction yet.', 'amount' => null, 'ref' => null, 'raw' => null];
    }
    return [
        'reachable' => true,
        'code'      => (string) ($d['ResponseCode'] ?? $d['resp'] ?? $d['responseCode'] ?? ''),
        'desc'      => (string) ($d['ResponseDescription'] ?? $d['desc'] ?? ''),
        'amount'    => isset($d['Amount']) && is_numeric($d['Amount']) ? (int) round((float) $d['Amount']) : null,
        'ref'       => (string) ($d['PaymentReference'] ?? $d['RetrievalReferenceNumber'] ?? ''),
        'raw'       => ['code' => $d['ResponseCode'] ?? null, 'desc' => $d['ResponseDescription'] ?? null, 'amount' => $d['Amount'] ?? null, 'date' => $d['TransactionDate'] ?? null],
    ];
}

/**
 * Asks Interswitch whether this booking was paid and updates it. Idempotent.
 * Returns ['booking' => row, 'ok' => bool, 'reason' => ?string].
 */
function refresh_booking(string $ref, string $source = 'verify'): array
{
    $b = q('SELECT * FROM bookings WHERE ref = ?', [$ref])->fetch();
    if (!$b) {
        throw new ApiError(404, 'booking_not_found', 'Booking not found.');
    }
    if (in_array($b['status'], ['held', 'released'], true)) {
        return ['booking' => $b, 'ok' => true, 'reason' => null];
    }
    if ($b['status'] !== 'pending_payment') {
        return ['booking' => $b, 'ok' => false, 'reason' => 'This booking is ' . $b['status'] . '.'];
    }

    $r = isw_requery($ref, (int) $b['amount_kobo']);
    log_event($source, 'requery', $ref, ['code' => $r['code'], 'amount' => $r['amount'], 'reachable' => $r['reachable']]);
    q('UPDATE bookings SET gateway_code = ?, gateway_desc = ? WHERE id = ?', [mb_substr($r['code'], 0, 12) ?: null, mb_substr($r['desc'], 0, 190) ?: null, $b['id']]);

    if ($r['code'] !== '00') {
        $reason = $r['desc'] !== '' ? $r['desc'] : ($r['code'] !== '' ? 'Interswitch response code ' . $r['code'] : 'Payment not confirmed yet.');
        return ['booking' => q('SELECT * FROM bookings WHERE id = ?', [$b['id']])->fetch(), 'ok' => false, 'reason' => $reason];
    }
    if ($r['amount'] !== null && $r['amount'] !== (int) $b['amount_kobo']) {
        q("UPDATE bookings SET status = 'flagged', note = ? WHERE id = ? AND status = 'pending_payment'",
            ['Amount mismatch: expected ' . $b['amount_kobo'] . ' kobo, Interswitch reports ' . $r['amount'], $b['id']]);
        log_event($source, 'amount_mismatch', $ref, ['expected' => (int) $b['amount_kobo'], 'got' => $r['amount']]);
        return ['booking' => q('SELECT * FROM bookings WHERE id = ?', [$b['id']])->fetch(), 'ok' => false, 'reason' => 'Amount mismatch. Support has been flagged.'];
    }
    q("UPDATE bookings SET status = 'held', gateway_ref = ?, paid_at = UTC_TIMESTAMP(), note = NULL WHERE id = ? AND status = 'pending_payment'", [mb_substr($r['ref'] ?? '', 0, 80) ?: null, $b['id']]);
    log_event($source, 'held', $ref, ['gateway_ref' => $r['ref']]);
    return ['booking' => q('SELECT * FROM bookings WHERE id = ?', [$b['id']])->fetch(), 'ok' => true, 'reason' => null];
}

function booking_for_student(string $ref, int $studentId): array
{
    $b = q('SELECT * FROM bookings WHERE ref = ? AND student_id = ?', [$ref, $studentId])->fetch();
    if (!$b) {
        throw new ApiError(404, 'booking_not_found', 'Booking not found.');
    }
    return $b;
}

function booking_with_contact(string $ref): array
{
    return q('SELECT b.*, h.phone AS hostel_phone, u.name AS owner_name FROM bookings b
              JOIN hostels h ON h.id = b.hostel_id JOIN users u ON u.id = b.owner_id WHERE b.ref = ?', [$ref])->fetch();
}

function h_config(): never
{
    respond([
        'app'      => 'Comfort Housing',
        'currency' => 'NGN',
        'interswitch' => [
            'enabled'       => (bool) (Env::get('ISW_MERCHANT_CODE') && Env::get('ISW_PAY_ITEM_ID')),
            'mode'          => isw_mode(),
            'merchant_code' => Env::get('ISW_MERCHANT_CODE'),
            'script_url'    => isw_script_url(),
            'amount_override_ngn' => Env::int('ISW_AMOUNT_OVERRIDE_NGN', 0) ?: null,
        ],
        'escrow'   => ['code_length' => 6, 'max_tries' => CODE_MAX_TRIES, 'reserve_minutes' => RESERVE_MINUTES],
        'hostel_types' => HOSTEL_TYPES,
        'maps'     => ['enabled' => (bool) Env::get('GOOGLE_MAPS_SERVER_KEY')],
        'media'    => ['max_photo_mb' => Env::int('MEDIA_MAX_PHOTO_MB', 10), 'max_video_mb' => Env::int('MEDIA_MAX_VIDEO_MB', 60), 'server_upload_limit' => ini_get('upload_max_filesize')],
        'kyc_mode' => Env::get('KYC_MODE', 'demo'),
    ]);
}

/** Student: start (or restart) a payment for a hostel. Amount is decided here, never by the browser. */
function h_booking_create(): never
{
    rate_limit('book', 12);
    isw_ready();
    $u = require_user('student');
    $b = json_body();
    $hostelId = (int) ($b['hostel_id'] ?? 0);
    if ($hostelId < 1) {
        validation_error(['hostel_id' => 'hostel_id is required.']);
    }

    // settle this student's earlier unpaid attempts for the same hostel first (they may have paid then closed the tab)
    $old = q("SELECT ref FROM bookings WHERE student_id = ? AND hostel_id = ? AND status = 'pending_payment'", [$u['id'], $hostelId])->fetchAll();
    foreach ($old as $o) {
        $res = refresh_booking($o['ref'], 'create');
        if ($res['ok']) {
            respond(['already_paid' => true, 'booking' => shape_booking(booking_with_contact($o['ref'])), 'payment' => null]);
        }
        q("UPDATE bookings SET status = 'cancelled', note = 'Replaced by a new attempt' WHERE ref = ? AND status = 'pending_payment'", [$o['ref']]);
    }

    $db = db();
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT * FROM hostels WHERE id = ? AND is_published = 1 FOR UPDATE');
        $st->execute([$hostelId]);
        $h = $st->fetch();
        if (!$h) {
            $db->rollBack();
            throw new ApiError(404, 'hostel_not_found', 'That hostel is no longer listed.');
        }
        $owner = $db->prepare('SELECT kyc FROM users WHERE id = ?');
        $owner->execute([$h['owner_id']]);
        if ($owner->fetchColumn() !== 'verified') {
            $db->rollBack();
            throw new ApiError(409, 'landlord_unverified', 'This landlord has not completed NIN verification yet, so escrow booking is disabled.');
        }
        $cnt = $db->prepare("SELECT COUNT(*) FROM bookings WHERE hostel_id = ? AND (status = 'held' OR (status = 'pending_payment' AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . RESERVE_MINUTES . ' MINUTE)))');
        $cnt->execute([$hostelId]);
        if ((int) $h['vacant'] - (int) $cnt->fetchColumn() <= 0) {
            $db->rollBack();
            throw new ApiError(409, 'fully_occupied', 'Sorry, this hostel is fully occupied right now.');
        }
        $rent = (int) $h['price_naira'] * 100;
        $ref  = 'CH-' . gmdate('ymd') . '-' . strtoupper(bin2hex(random_bytes(5)));
        $db->prepare('INSERT INTO bookings (ref, hostel_id, hostel_name, owner_id, student_id, rent_kobo, amount_kobo, status, code, ip) VALUES (?,?,?,?,?,?,?,?,?,?)')
           ->execute([$ref, $h['id'], $h['name'], $h['owner_id'], $u['id'], $rent, charge_kobo($rent), 'pending_payment', (string) random_int(100000, 999999), client_ip()]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    log_event('create', 'booking_created', $ref, ['hostel_id' => $hostelId, 'amount_kobo' => charge_kobo($rent)]);
    $row = booking_with_contact($ref);
    respond(['already_paid' => false, 'booking' => shape_booking($row), 'payment' => payment_request($row, $u)], 201);
}

function h_booking_verify(array $r): never
{
    rate_limit('verify', 30);
    isw_ready();
    $u   = require_user('student');
    booking_for_student($r['ref'], (int) $u['id']);
    $res = refresh_booking($r['ref']);
    respond(['ok' => $res['ok'], 'reason' => $res['reason'], 'booking' => shape_booking(booking_with_contact($r['ref']))]);
}

function h_booking_cancel(array $r): never
{
    rate_limit('verify', 30);
    isw_ready();
    $u = require_user('student');
    $b = booking_for_student($r['ref'], (int) $u['id']);
    if ($b['status'] === 'pending_payment') {
        $res = refresh_booking($r['ref'], 'cancel');           // never cancel something that was actually paid
        if ($res['ok']) {
            throw new ApiError(409, 'already_paid', 'This payment actually went through, so it cannot be cancelled. It is now held in escrow.');
        }
        q("UPDATE bookings SET status = 'cancelled' WHERE ref = ? AND status = 'pending_payment'", [$r['ref']]);
    } elseif ($b['status'] !== 'cancelled') {
        throw new ApiError(409, 'cannot_cancel', 'Only unpaid bookings can be cancelled.');
    }
    respond(['cancelled' => true]);
}

/** Student OR the hostel's landlord enters the 6-digit key-handover code. Wrong codes are counted and lock the escrow. */
function h_booking_release(array $r): never
{
    rate_limit('release', 20);
    $u    = require_user();
    $code = preg_replace('/\D/', '', (string) (json_body()['code'] ?? '')) ?? '';
    if (strlen($code) !== 6) {
        validation_error(['code' => 'Enter the 6-digit code.']);
    }
    $db = db();
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT * FROM bookings WHERE ref = ? FOR UPDATE');
        $st->execute([$r['ref']]);
        $b = $st->fetch();
        $mine = $b && (($u['role'] === 'student' && (int) $b['student_id'] === (int) $u['id']) || ($u['role'] === 'landlord' && (int) $b['owner_id'] === (int) $u['id']));
        if (!$mine) {
            $db->rollBack();
            throw new ApiError(404, 'booking_not_found', 'Booking not found.');
        }
        if ($b['status'] === 'released') {
            $db->commit();
            respond(['already' => true, 'booking' => shape_booking(booking_with_contact($r['ref']))]);
        }
        if ($b['status'] !== 'held') {
            $db->rollBack();
            throw new ApiError(409, 'not_held', 'Money is not held in escrow for this booking (status: ' . $b['status'] . ').');
        }
        if ((int) $b['code_attempts'] >= CODE_MAX_TRIES) {
            $db->rollBack();
            throw new ApiError(423, 'locked', 'Too many wrong codes. Contact support to unlock this escrow.');
        }
        if (!hash_equals((string) $b['code'], $code)) {
            $db->prepare('UPDATE bookings SET code_attempts = code_attempts + 1 WHERE id = ?')->execute([$b['id']]);
            $db->commit();
            $left = max(0, CODE_MAX_TRIES - (int) $b['code_attempts'] - 1);
            throw new ApiError(400, 'wrong_code', 'Wrong 6-digit key-handover code. ' . ($left > 0 ? $left . ' tries left.' : 'The escrow is now locked.'), ['attempts_left' => $left]);
        }
        $db->prepare("UPDATE bookings SET status = 'released', released_at = UTC_TIMESTAMP() WHERE id = ?")->execute([$b['id']]);
        $db->prepare('UPDATE hostels SET vacant = GREATEST(vacant - 1, 0) WHERE id = ?')->execute([$b['hostel_id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    log_event('release', 'released', $r['ref'], ['by' => $u['role']]);
    respond(['released' => true, 'booking' => shape_booking(booking_with_contact($r['ref']))]);
}

function h_my_bookings(): never
{
    $u    = require_user('student');
    $rows = q('SELECT b.*, h.phone AS hostel_phone, o.name AS owner_name FROM bookings b
               JOIN hostels h ON h.id = b.hostel_id JOIN users o ON o.id = b.owner_id
               WHERE b.student_id = ? ORDER BY b.id DESC LIMIT 100', [$u['id']])->fetchAll();
    respond(array_map('shape_booking', $rows));
}

/** Landlord: escrow ledger for own hostels. The key-handover code is never included. */
function h_my_payouts(): never
{
    $u    = require_user('landlord');
    $rows = q("SELECT b.*, s.name AS student_name FROM bookings b JOIN users s ON s.id = b.student_id
               WHERE b.owner_id = ? AND b.status IN ('held','released') ORDER BY b.id DESC LIMIT 200", [$u['id']])->fetchAll();
    respond(array_map(fn($b) => [
        'ref' => $b['ref'], 'hostelId' => (int) $b['hostel_id'], 'hostel' => $b['hostel_name'], 'status' => $b['status'],
        'amount' => naira((int) $b['amount_kobo']), 'student' => $b['student_name'], 'payout_status' => $b['payout_status'],
        'paid_at' => iso($b['paid_at']), 'released_at' => iso($b['released_at']),
        'locked' => (int) $b['code_attempts'] >= CODE_MAX_TRIES,
    ], $rows));
}

/** Interswitch notification. The payload is never trusted: we only use it to know WHICH ref to re-query. */
function h_isw_webhook(): never
{
    rate_limit('isw-hook', 120);
    $raw    = raw_body();
    $secret = Env::get('ISW_WEBHOOK_SECRET');
    if ($secret) {
        $sig = (string) ($_SERVER['HTTP_X_INTERSWITCH_SIGNATURE'] ?? '');
        if ($sig === '' || !hash_equals(hash_hmac('sha512', $raw, $secret), strtolower($sig))) {
            throw new ApiError(401, 'bad_signature', 'Invalid signature.');
        }
    }
    $p   = json_decode($raw, true);
    $p   = is_array($p) ? $p : [];
    $d   = is_array($p['data'] ?? null) ? $p['data'] : $p;
    $ref = '';
    foreach (['transactionReference', 'txn_ref', 'txnref', 'merchantReference', 'paymentReference'] as $k) {
        if (!empty($d[$k]) && is_string($d[$k])) {
            $ref = $d[$k];
            break;
        }
    }
    log_event('webhook', (string) ($p['event'] ?? 'notification'), $ref ?: null, ['has_ref' => $ref !== '']);
    if ($ref !== '' && preg_match('/^[A-Za-z0-9._=-]{6,40}$/', $ref) && q('SELECT 1 FROM bookings WHERE ref = ?', [$ref])->fetchColumn()) {
        try {
            refresh_booking($ref, 'webhook');
        } catch (Throwable $e) {
            error_log('webhook refresh failed: ' . $e->getMessage());
        }
    }
    respond(['received' => true]);
}

/** Re-checks unpaid bookings with Interswitch and expires stale ones. Run as a cron / via POST /admin/reconcile. */
function reconcile(int $limit = 50): array
{
    $rows = q("SELECT ref, TIMESTAMPDIFF(MINUTE, created_at, UTC_TIMESTAMP()) AS age FROM bookings
               WHERE status = 'pending_payment' AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 MINUTE)
               AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) ORDER BY id LIMIT " . (int) $limit)->fetchAll();
    $out  = ['checked' => 0, 'held' => 0, 'expired' => 0, 'still_pending' => 0, 'errors' => 0];
    foreach ($rows as $row) {
        $out['checked']++;
        try {
            $res = refresh_booking($row['ref'], 'reconcile');
            if ($res['ok']) {
                $out['held']++;
            } elseif ($res['booking']['status'] === 'pending_payment' && (int) $row['age'] >= 60) {
                q("UPDATE bookings SET status = 'cancelled', note = 'Expired: no payment within 1 hour' WHERE ref = ? AND status = 'pending_payment'", [$row['ref']]);
                $out['expired']++;
            } else {
                $out['still_pending']++;
            }
        } catch (Throwable $e) {
            $out['errors']++;
            error_log('reconcile ' . $row['ref'] . ': ' . $e->getMessage());
        }
    }
    return $out;
}

/* ==========================================================================
 * 10. GOOGLE MAPS PLATFORM (optional)
 * ======================================================================== */

function gkey(): string
{
    $k = Env::get('GOOGLE_MAPS_SERVER_KEY');
    if (!$k) {
        throw new ApiError(503, 'maps_not_configured', 'Google Maps is not configured on the server.');
    }
    return $k;
}

function cache_get(string $key): ?array
{
    $r = q('SELECT payload FROM geo_cache WHERE cache_key = ? AND expires_at > UTC_TIMESTAMP()', [$key])->fetchColumn();
    $d = $r === false ? null : json_decode((string) $r, true);
    return is_array($d) ? $d : null;
}

function cache_put(string $key, array $data, int $ttl): void
{
    q('REPLACE INTO geo_cache (cache_key, payload, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))', [$key, json_encode($data, JSON_UNESCAPED_SLASHES), $ttl]);
    if (random_int(1, 50) === 1) {
        q('DELETE FROM geo_cache WHERE expires_at < UTC_TIMESTAMP()');
    }
}

function geocode(string $address): ?array
{
    $ck = 'geo:' . hash('sha256', mb_strtolower($address));
    if (($c = cache_get($ck)) !== null) {
        return !empty($c['found']) ? $c : null;
    }
    $r = http_request('GET', 'https://maps.googleapis.com/maps/api/geocode/json?' . http_build_query([
        'address' => $address, 'region' => 'ng', 'components' => 'country:NG', 'key' => gkey(),
    ]));
    $j = json_decode($r['body'], true);
    if (!is_array($j)) {
        throw new ApiError(502, 'maps_unreachable', 'Could not reach Google Maps.');
    }
    $status = (string) ($j['status'] ?? '');
    if ($status === 'ZERO_RESULTS') {
        cache_put($ck, ['found' => false], 7 * 86400);
        return null;
    }
    if ($status !== 'OK') {
        error_log('Geocode error: ' . $status . ' ' . ($j['error_message'] ?? ''));
        throw new ApiError(502, 'maps_error', 'Google Maps error: ' . $status);
    }
    $res = $j['results'][0];
    $out = ['found' => true, 'lat' => (float) $res['geometry']['location']['lat'], 'lng' => (float) $res['geometry']['location']['lng'], 'formatted_address' => $res['formatted_address'] ?? null];
    cache_put($ck, $out, 90 * 86400);
    return $out;
}

function ensure_coords(array $h): array
{
    $changed = false;
    if ($h['lat'] === null || $h['lng'] === null) {
        $g = geocode(($h['address'] ?: $h['name'] . ', ' . $h['area']) . ', Ogbomoso, Nigeria') ?? geocode($h['area'] . ', Ogbomoso, Nigeria');
        if ($g) {
            $h['lat'] = $g['lat'];
            $h['lng'] = $g['lng'];
            $changed  = true;
        }
    }
    if ($h['gate_lat'] === null || $h['gate_lng'] === null) {
        $g = geocode($h['gate'] . ', LAUTECH, Ogbomoso, Nigeria') ?? geocode('LAUTECH, Ogbomoso, Nigeria');
        if ($g) {
            $h['gate_lat'] = $g['lat'];
            $h['gate_lng'] = $g['lng'];
            $changed       = true;
        }
    }
    if ($changed) {
        q("UPDATE hostels SET lat=?, lng=?, gate_lat=?, gate_lng=?, geo_source=IF(geo_source='manual','manual','geocoded') WHERE id=?",
            [$h['lat'], $h['lng'], $h['gate_lat'], $h['gate_lng'], $h['id']]);
    }
    if ($h['lat'] === null || $h['gate_lat'] === null) {
        throw new ApiError(422, 'geocode_failed', 'Could not locate this hostel on the map yet.');
    }
    return $h;
}

function ll(float $lat, float $lng): array
{
    return ['location' => ['latLng' => ['latitude' => $lat, 'longitude' => $lng]]];
}

function compute_route(array $from, array $to, string $mode): array
{
    $ck = 'route:' . md5(implode('|', [round($from[0], 5), round($from[1], 5), round($to[0], 5), round($to[1], 5), $mode]));
    if (($c = cache_get($ck)) !== null) {
        return $c;
    }
    $r = http_request('POST', 'https://routes.googleapis.com/directions/v2:computeRoutes', [
        'Content-Type: application/json', 'X-Goog-Api-Key: ' . gkey(),
        'X-Goog-FieldMask: routes.duration,routes.distanceMeters,routes.polyline.encodedPolyline,routes.legs.steps.navigationInstruction,routes.legs.steps.distanceMeters',
    ], json_encode(['origin' => ll($from[0], $from[1]), 'destination' => ll($to[0], $to[1]), 'travelMode' => $mode, 'languageCode' => 'en-GB', 'units' => 'METRIC']), 20);
    $j = json_decode($r['body'], true);
    if ($r['status'] !== 200 || !is_array($j)) {
        error_log('Routes API ' . $r['status'] . ': ' . mb_substr($r['body'], 0, 300));
        throw new ApiError(502, 'maps_error', 'Google Maps could not build that route.');
    }
    if (empty($j['routes'][0])) {
        throw new ApiError(404, 'no_route', 'No route found.');
    }
    $route = $j['routes'][0];
    $steps = [];
    foreach (($route['legs'][0]['steps'] ?? []) as $s) {
        $steps[] = ['instruction' => $s['navigationInstruction']['instructions'] ?? null, 'distance_m' => (int) ($s['distanceMeters'] ?? 0)];
    }
    $secs = (int) rtrim((string) ($route['duration'] ?? '0s'), 's');
    $m    = (int) max(1, round($secs / 60));
    $out  = ['distance_m' => (int) ($route['distanceMeters'] ?? 0), 'duration_s' => $secs, 'duration_text' => $m . ' min', 'polyline' => $route['polyline']['encodedPolyline'] ?? null, 'steps' => $steps];
    cache_put($ck, $out, 7 * 86400);
    return $out;
}

function maps_hostel(): array
{
    $h = q('SELECT * FROM hostels WHERE id = ? AND is_published = 1', [(int) qs('hostel_id', '0')])->fetch();
    if (!$h) {
        throw new ApiError(404, 'hostel_not_found', 'Hostel not found.');
    }
    return ensure_coords($h);
}

function h_maps_directions(): never
{
    rate_limit('maps', 60);
    $h    = maps_hostel();
    $mode = match (strtolower((string) qs('mode', 'walking'))) {
        'walking' => 'WALK', 'driving' => 'DRIVE', 'bicycling' => 'BICYCLE',
        default => throw new ApiError(422, 'validation_failed', 'mode must be walking, driving or bicycling.'),
    };
    $route = compute_route([(float) $h['gate_lat'], (float) $h['gate_lng']], [(float) $h['lat'], (float) $h['lng']], $mode);
    respond($route + [
        'origin' => ['name' => $h['gate'], 'lat' => (float) $h['gate_lat'], 'lng' => (float) $h['gate_lng']],
        'destination' => ['name' => $h['name'], 'lat' => (float) $h['lat'], 'lng' => (float) $h['lng']],
        'google_maps_url' => gmaps_dir_url($h),
    ]);
}

/** Streams a Static Map image so the Google key never reaches the browser: <img src=".../maps/static?hostel_id=1">. */
function h_maps_static(): never
{
    rate_limit('static', 60);
    $h  = maps_hostel();
    $w  = max(100, min(640, (int) qs('w', '640')));
    $hh = max(100, min(640, (int) qs('h', '360')));
    $parts = [
        'size=' . $w . 'x' . $hh, 'scale=2', 'maptype=roadmap', 'format=png',
        'markers=' . rawurlencode('color:black|label:G|' . (float) $h['gate_lat'] . ',' . (float) $h['gate_lng']),
        'markers=' . rawurlencode('color:red|label:H|' . (float) $h['lat'] . ',' . (float) $h['lng']),
    ];
    if (qs('route') === '1') {
        $rt = compute_route([(float) $h['gate_lat'], (float) $h['gate_lng']], [(float) $h['lat'], (float) $h['lng']], 'WALK');
        if (!empty($rt['polyline'])) {
            $parts[] = 'path=' . rawurlencode('weight:4|color:0x1d4ed8|enc:' . $rt['polyline']);
        }
    }
    $parts[] = 'key=' . rawurlencode(gkey());
    $res = http_request('GET', 'https://maps.googleapis.com/maps/api/staticmap?' . implode('&', $parts), [], null, 15);
    if ($res['status'] !== 200 || stripos($res['content_type'], 'image/') !== 0) {
        error_log('Static map failed: HTTP ' . $res['status']);
        throw new ApiError(502, 'maps_error', 'Could not load the map image.');
    }
    header('Content-Type: ' . $res['content_type']);
    header('Cache-Control: public, max-age=86400');
    header('Cross-Origin-Resource-Policy: cross-origin');
    echo $res['body'];
    exit;
}

/* ==========================================================================
 * 11. HEALTH + ADMIN (header: X-Admin-Key)
 * ======================================================================== */

function h_root(): never
{
    respond(['name' => APP_NAME, 'version' => APP_VERSION, 'health' => '/health', 'config' => '/config']);
}

function h_health(): never
{
    $dbOk  = false;
    $dbErr = null;
    try {
        $dbOk = (int) db()->query('SELECT 1')->fetchColumn() === 1;
    } catch (Throwable $e) {
        $dbErr = is_debug() ? $e->getMessage() : 'unavailable';
    }
    $dir = rtrim((string) Env::get('UPLOAD_DIR', __DIR__ . '/storage/uploads'), '/\\');
    $data = [
        'status'  => $dbOk ? 'ok' : 'degraded',
        'version' => APP_VERSION,
        'php'     => PHP_VERSION,
        'env'     => Env::get('APP_ENV', 'production'),
        'time'    => gmdate('c'),
        'database' => $dbOk ? 'up' : 'down',
        'interswitch' => ['configured' => (bool) (Env::get('ISW_MERCHANT_CODE') && Env::get('ISW_PAY_ITEM_ID')), 'mode' => isw_mode(), 'amount_override_ngn' => Env::int('ISW_AMOUNT_OVERRIDE_NGN', 0) ?: null],
        'maps'    => ['configured' => (bool) Env::get('GOOGLE_MAPS_SERVER_KEY')],
        'storage' => ['dir_writable' => is_dir($dir) ? is_writable($dir) : is_writable(dirname($dir))],
        'cors_origins_set' => (bool) Env::get('CORS_ALLOWED_ORIGINS'),
        'app_key_set' => strlen((string) Env::get('APP_KEY', '')) >= 16,
    ];
    if ($dbErr) {
        $data['database_error'] = $dbErr;
    }
    respond($data, $dbOk ? 200 : 503);
}

function require_admin(): void
{
    $key = (string) Env::get('ADMIN_API_KEY', '');
    if (strlen($key) < 24) {
        throw new ApiError(503, 'admin_disabled', 'Admin API is disabled. Set ADMIN_API_KEY (24+ characters).');
    }
    if (!hash_equals($key, (string) ($_SERVER['HTTP_X_ADMIN_KEY'] ?? ''))) {
        usleep(300_000);
        throw new ApiError(401, 'unauthorized', 'Missing or invalid admin key.');
    }
}

function h_admin_bookings(): never
{
    require_admin();
    $where = ['1=1'];
    $p     = [];
    foreach (['status' => 'b.status', 'payout_status' => 'b.payout_status'] as $k => $col) {
        if (($v = qs($k)) !== null) {
            $where[] = "$col = ?";
            $p[]     = $v;
        }
    }
    $rows = q('SELECT b.*, s.email AS student_email, o.name AS owner_name FROM bookings b JOIN users s ON s.id = b.student_id JOIN users o ON o.id = b.owner_id
               WHERE ' . implode(' AND ', $where) . ' ORDER BY b.id DESC LIMIT 200', $p)->fetchAll();
    respond(array_map(function ($b) {
        unset($b['code']);
        return $b;
    }, $rows));
}

function h_admin_payout(array $r): never
{
    require_admin();
    $b = q('SELECT * FROM bookings WHERE ref = ?', [$r['ref']])->fetch();
    if (!$b) {
        throw new ApiError(404, 'booking_not_found', 'Booking not found.');
    }
    if ($b['status'] !== 'released') {
        throw new ApiError(409, 'not_released', 'Only released escrow can be paid out.');
    }
    q("UPDATE bookings SET payout_status = 'paid', payout_reference = ?, payout_at = UTC_TIMESTAMP() WHERE id = ?", [clean_str(json_body()['payout_reference'] ?? '', 80) ?: null, $b['id']]);
    respond(['ref' => $b['ref'], 'payout_status' => 'paid', 'amount' => naira((int) $b['amount_kobo'])]);
}

function h_admin_unlock(array $r): never
{
    require_admin();
    q('UPDATE bookings SET code_attempts = 0 WHERE ref = ?', [$r['ref']]);
    respond(['unlocked' => true]);
}

function h_admin_reconcile(): never
{
    require_admin();
    respond(reconcile());
}

function h_admin_kyc(array $r): never
{
    require_admin();
    $s = (string) (json_body()['status'] ?? '');
    if (!in_array($s, ['verified', 'rejected', 'pending'], true)) {
        validation_error(['status' => 'status must be verified, rejected or pending.']);
    }
    q("UPDATE users SET kyc = ? WHERE id = ? AND role = 'landlord'", [$s, (int) $r['id']]);
    respond(['id' => (int) $r['id'], 'kyc' => $s]);
}

/* ==========================================================================
 * 12. ROUTER + ENTRYPOINT
 * ======================================================================== */

function routes(): array
{
    $ref = '[A-Za-z0-9._=-]{6,40}';
    return [
        ['GET',    '#^/$#',                                 'h_root'],
        ['GET',    '#^/health$#',                           'h_health'],
        ['GET',    '#^/config$#',                           'h_config'],
        ['POST',   '#^/auth/signup$#',                      'h_signup'],
        ['POST',   '#^/auth/login$#',                       'h_login'],
        ['POST',   '#^/auth/logout$#',                      'h_logout'],
        ['GET',    '#^/me$#',                               'h_me'],
        ['POST',   '#^/me/kyc$#',                           'h_kyc'],
        ['GET',    '#^/hostels$#',                          'h_hostels'],
        ['POST',   '#^/hostels$#',                          'h_hostel_save'],
        ['GET',    '#^/hostels/(?<id>\d+)$#',               'h_hostel'],
        ['PUT',    '#^/hostels/(?<id>\d+)$#',               'h_hostel_save'],
        ['PATCH',  '#^/hostels/(?<id>\d+)$#',               'h_hostel_save'],
        ['DELETE', '#^/hostels/(?<id>\d+)$#',               'h_hostel_delete'],
        ['GET',    '#^/my/hostels$#',                       'h_my_hostels'],
        ['GET',    '#^/my/media$#',                         'h_my_media'],
        ['GET',    '#^/my/bookings$#',                      'h_my_bookings'],
        ['GET',    '#^/my/payouts$#',                       'h_my_payouts'],
        ['POST',   '#^/media$#',                            'h_media_upload'],
        ['PATCH',  '#^/media/(?<uid>[a-f0-9]{16})$#',       'h_media_rename'],
        ['DELETE', '#^/media/(?<uid>[a-f0-9]{16})$#',       'h_media_delete'],
        ['GET',    '#^/media/(?<uid>[a-f0-9]{16})/file$#',  'h_media_file'],
        ['POST',   '#^/bookings$#',                         'h_booking_create'],
        ['POST',   "#^/bookings/(?<ref>{$ref})/verify$#",   'h_booking_verify'],
        ['POST',   "#^/bookings/(?<ref>{$ref})/release$#",  'h_booking_release'],
        ['POST',   "#^/bookings/(?<ref>{$ref})/cancel$#",   'h_booking_cancel'],
        ['POST',   '#^/interswitch/webhook$#',              'h_isw_webhook'],
        ['GET',    '#^/maps/directions$#',                  'h_maps_directions'],
        ['GET',    '#^/maps/static$#',                      'h_maps_static'],
        ['GET',    '#^/admin/bookings$#',                   'h_admin_bookings'],
        ['POST',   "#^/admin/bookings/(?<ref>{$ref})/payout$#", 'h_admin_payout'],
        ['POST',   "#^/admin/bookings/(?<ref>{$ref})/unlock$#", 'h_admin_unlock'],
        ['POST',   '#^/admin/reconcile$#',                  'h_admin_reconcile'],
        ['POST',   '#^/admin/users/(?<id>\d+)/kyc$#',       'h_admin_kyc'],
    ];
}

function dispatch(): never
{
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $path   = request_path();
    send_security_headers($path !== '/interswitch/webhook');

    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    if ($method === 'HEAD') {
        $method = 'GET';
    }
    $pathMatched = false;
    foreach (routes() as [$m, $re, $fn]) {
        if (preg_match($re, $path, $mm)) {
            $pathMatched = true;
            if ($m === $method) {
                $fn(array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY));
            }
        }
    }
    if ($pathMatched) {
        throw new ApiError(405, 'method_not_allowed', 'Method not allowed.');
    }
    throw new ApiError(404, 'route_not_found', 'No such endpoint: ' . $method . ' ' . clean_str($path, 120));
}

function cli_main(array $argv): never
{
    switch ($argv[1] ?? 'help') {
        case 'migrate':
            run_migrations(db_connect());
            fwrite(STDOUT, 'Schema v' . SCHEMA_VERSION . " ready.\n");
            exit(0);
        case 'seed':
            $db = db_connect();
            run_migrations($db);
            seed_data($db);
            fwrite(STDOUT, "Seed complete (only fills an empty hostels table).\n");
            exit(0);
        case 'reconcile':
            send_json(['ok' => true, 'data' => reconcile()], 200);
        case 'health':
            h_health();
        default:
            fwrite(STDOUT, "Usage: php api.php [migrate|seed|reconcile|health]\n");
            exit(0);
    }
}

if (PHP_SAPI === 'cli') {
    if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
        cli_main($argv);
    }
    return;
}

dispatch();
