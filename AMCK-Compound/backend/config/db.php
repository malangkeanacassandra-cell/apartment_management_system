<?php
declare(strict_types=1);

// All dates use the Philippine timezone by default (Render servers run on UTC).
date_default_timezone_set(getenv('AMCK_TIMEZONE') ?: 'Asia/Manila');

/**
 * Read a setting. Order: environment variable, then config/local.php (optional,
 * used on XAMPP where environment variables are awkward), then the default.
 */
function cfg(string $key, string $default = ''): string
{
    static $local = null;
    if ($local === null) {
        $local = [];
        $file = __DIR__ . '/local.php';
        if (is_file($file)) {
            $data = require $file;
            if (is_array($data)) {
                $local = $data;
            }
        }
    }
    $env = getenv($key);
    if ($env !== false && $env !== '') {
        return (string)$env;
    }
    if (isset($local[$key]) && $local[$key] !== '') {
        return (string)$local[$key];
    }
    return $default;
}

if (PHP_SAPI !== 'cli') {
    // Authentication uses a bearer token (Authorization header), not cookies,
    // so any origin may call the API. Cross-site cookies are not involved.
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Max-Age: 600');
    header('Content-Type: application/json; charset=utf-8');

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

$dbHost = cfg('AMCK_DB_HOST', '127.0.0.1');
$dbPort = cfg('AMCK_DB_PORT', '3306');
$dbName = cfg('AMCK_DB_NAME', 'amck_compound');
$dbUser = cfg('AMCK_DB_USER', 'root');
$dbPass = cfg('AMCK_DB_PASS', '');
$dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";

$pdoOptions = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_TIMEOUT => 10,
];

// Hosted MySQL services (Aiven, TiDB Cloud, PlanetScale...) usually require TLS.
$useSsl = strtolower(cfg('AMCK_DB_SSL', '0'));
if ($useSsl === '1' || $useSsl === 'true' || $useSsl === 'yes') {
    $pdoOptions[PDO::MYSQL_ATTR_SSL_CA] = cfg('AMCK_DB_SSL_CA', '/etc/ssl/certs/ca-certificates.crt');
    $pdoOptions[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = (cfg('AMCK_DB_SSL_VERIFY', '1') !== '0');
}

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, $pdoOptions);
} catch (PDOException $e) {
    error_log('AMCK database connection failed: ' . $e->getMessage());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Database connection failed: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed. Check the AMCK_DB_* settings and the server logs.']);
    exit;
}

require_once __DIR__ . '/../lib/helpers.php';

/**
 * Upgrades an older database in place (adds the sink / laundry / deposit columns and the 'deposit'
 * payment type). It does nothing when the database is already up to date, and it never removes data.
 * If it is not allowed to ALTER tables it logs the problem: then run config/migrate-to-v3.sql by hand.
 */
function ensureSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $have = [];
        foreach ($pdo->query('SHOW COLUMNS FROM units')->fetchAll() as $col) {
            $have[(string)$col['Field']] = true;
        }
        $add = [];
        if (!isset($have['has_sink'])) {
            $add[] = 'ADD COLUMN has_sink TINYINT(1) NOT NULL DEFAULT 0';
        }
        if (!isset($have['has_laundry'])) {
            $add[] = 'ADD COLUMN has_laundry TINYINT(1) NOT NULL DEFAULT 0';
        }
        if (!isset($have['requires_deposit'])) {
            $add[] = 'ADD COLUMN requires_deposit TINYINT(1) NOT NULL DEFAULT 0';
        }
        if (!isset($have['deposit_amount'])) {
            $add[] = 'ADD COLUMN deposit_amount DECIMAL(10,2) NULL';
        }
        if (!isset($have['deposit_paid_on'])) {
            $add[] = 'ADD COLUMN deposit_paid_on DATE NULL';
        }
        if ($add) {
            $pdo->exec('ALTER TABLE units ' . implode(', ', $add));
        }

        $type = $pdo->query("SHOW COLUMNS FROM payments LIKE 'payment_type'")->fetch();
        if ($type && stripos((string)$type['Type'], "'deposit'") === false) {
            $pdo->exec("ALTER TABLE payments MODIFY COLUMN payment_type ENUM('advance','monthly','deposit') NOT NULL DEFAULT 'monthly'");
        }
    } catch (Throwable $e) {
        error_log('AMCK automatic database upgrade failed (run config/migrate-to-v3.sql): ' . $e->getMessage());
    }
}

ensureSchema($pdo);