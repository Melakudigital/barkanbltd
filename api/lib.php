<?php
declare(strict_types=1);

/* Shared code for the review form and the review manager. */

/** Quote requests are emailed here. The mailbox must exist on this hosting account. */
const QUOTES_TO = 'admin@barkanbltd.ca';
const QUOTES_KEPT_DAYS = 180;

/** Private folder beside public_html, never inside it. */
function data_dir(): string
{
    $set = getenv('BARKAN_DATA_DIR');
    if ($set) return $set;
    $root = rtrim((string) realpath($_SERVER['DOCUMENT_ROOT']), '/');
    $at = strpos($root . '/', '/public_html/');
    return ($at !== false ? substr($root, 0, $at) : dirname($root)) . '/barkan-data';
}

function db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $dir = data_dir();
    if (!is_dir($dir) || !is_writable($dir)) throw new RuntimeException('The barkan-data folder is missing or not writable.');
    $db = new PDO('sqlite:' . $dir . '/reviews.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    @chmod($dir . '/reviews.sqlite', 0600);
    $db->exec('PRAGMA busy_timeout = 3000');
    $db->exec("CREATE TABLE IF NOT EXISTS reviews (
        id INTEGER PRIMARY KEY, name TEXT NOT NULL, business TEXT NOT NULL DEFAULT '', service TEXT NOT NULL DEFAULT '',
        rating INTEGER NOT NULL, body TEXT NOT NULL, original TEXT NOT NULL, source TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'waiting', created INTEGER NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS quotes (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT NOT NULL, phone TEXT NOT NULL, body TEXT NOT NULL, emailed INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL)");
    $db->exec('CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS attempts (kind TEXT NOT NULL, who TEXT NOT NULL, at INTEGER NOT NULL)');
    return $db;
}

function setting(string $name, ?string $value = null): ?string
{
    if ($value !== null) {
        db()->prepare('INSERT INTO settings VALUES (?, ?) ON CONFLICT(name) DO UPDATE SET value = excluded.value')->execute([$name, $value]);
        return $value;
    }
    $q = db()->prepare('SELECT value FROM settings WHERE name = ?');
    $q->execute([$name]);
    $found = $q->fetchColumn();
    return $found === false ? null : (string) $found;
}

/** The visitor's address is stored only as a keyed hash, and only for a day. */
function visitor(): string
{
    $key = setting('hash_key') ?? setting('hash_key', bin2hex(random_bytes(32)));
    return hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', $key);
}

function attempts(string $kind, int $seconds): int
{
    db()->prepare('DELETE FROM attempts WHERE at < ?')->execute([time() - 86400]);
    $q = db()->prepare('SELECT COUNT(*) FROM attempts WHERE kind = ? AND who = ? AND at > ?');
    $q->execute([$kind, visitor(), time() - $seconds]);
    return (int) $q->fetchColumn();
}

function add_attempt(string $kind): void
{
    db()->prepare('INSERT INTO attempts VALUES (?, ?, ?)')->execute([$kind, visitor(), time()]);
}

function clean(mixed $value, int $max, bool $lines = false): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) return '';
    $value = preg_replace($lines ? '/[^\P{Cc}\n]+/u' : '/\p{Cc}+/u', ' ', str_replace("\r\n", "\n", $value)) ?? '';
    return mb_substr(trim($value), 0, $max);
}

function reply(int $code, array $data): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    exit;
}

/** Reads a form sent by this website. Asking for JSON and the same origin stops other websites from posting here. */
function read_post(): array
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $host = parse_url($origin, PHP_URL_HOST);
    $port = parse_url($origin, PHP_URL_PORT);
    if ($host . ($port ? ":$port" : '') !== ($_SERVER['HTTP_HOST'] ?? '') || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json'))
        reply(403, ['error' => 'Not allowed.']);
    $raw = file_get_contents('php://input', false, null, 0, 10001);
    if (strlen($raw) > 10000) reply(413, ['error' => 'That message is too long.']);
    $in = json_decode($raw, true);
    if (!is_array($in)) reply(400, ['error' => 'The form could not be read.']);
    // People never see the "website" box, so only bots fill it in.
    if (!empty($in['website'])) reply(200, ['ok' => true]);
    return $in;
}

/** Checks one review. Returns [review, problem]. */
function read_review(array $in): array
{
    $r = [
        'name' => clean($in['name'] ?? '', 60),
        'business' => clean($in['business'] ?? '', 80),
        'service' => clean($in['service'] ?? '', 60),
        'rating' => filter_var($in['rating'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]),
        'body' => clean($in['body'] ?? '', 800, true),
    ];
    if ($r['name'] === '') return [$r, 'Enter a name.'];
    if ($r['rating'] === false) return [$r, 'Choose a rating from 1 to 5.'];
    if (mb_strlen($r['body']) < 15) return [$r, 'Write at least a sentence.'];
    return [$r, null];
}
