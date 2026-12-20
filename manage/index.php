<?php
declare(strict_types=1);
require __DIR__ . '/../api/lib.php';

/* Review manager for the owner: approve, edit, hide, add and delete reviews. */

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_set_cookie_params(['lifetime' => 0, 'path' => '/manage/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_name('barkan_manage');
ini_set('session.use_strict_mode', '1');
session_start();

function h(mixed $s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function token(): string { return $_SESSION['token'] ??= bin2hex(random_bytes(32)); }
function hidden(string $do, int $id = 0): string
{
    return '<input type="hidden" name="token" value="' . h(token()) . '"><input type="hidden" name="do" value="' . h($do) . '">' . ($id ? '<input type="hidden" name="id" value="' . $id . '">' : '');
}
function back(string $note): never { $_SESSION['note'] = $note; header('Location: ./', true, 303); exit; }
function page(string $body): never
{
    $note = $_SESSION['note'] ?? '';
    unset($_SESSION['note']);
    echo '<!doctype html><html lang="en-CA"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Reviews | BARKAN B LTD</title><link rel="stylesheet" href="manage.css"></head><body><main>'
        . ($note ? '<p class="note" role="status">' . h($note) . '</p>' : '') . $body . '</main></body></html>';
    exit;
}
function rating_options(int $now): string
{
    $out = '';
    for ($i = 5; $i >= 1; $i--) $out .= "<option value=\"$i\"" . ($i === $now ? ' selected' : '') . ">$i out of 5</option>";
    return $out;
}
function fields(array $r, string $p): string
{
    return '<div class="pair"><label>Name<input name="name" maxlength="60" required value="' . h($r['name']) . '"></label>'
        . '<label>Business<input name="business" maxlength="80" value="' . h($r['business']) . '"></label></div>'
        . '<div class="pair"><label>Service<input name="service" maxlength="60" value="' . h($r['service']) . '"></label>'
        . '<label>Rating<select name="rating">' . rating_options((int) $r['rating']) . '</select></label></div>'
        . '<label>' . $p . '<textarea name="body" rows="5" maxlength="800" required>' . h($r['body']) . '</textarea></label>';
}

try {
    $hash = setting('password');
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $do = $post ? (string) ($_POST['do'] ?? '') : '';
    if ($post && !hash_equals(token(), (string) ($_POST['token'] ?? ''))) back('This page was open too long. Try again.');

    // First visit: the code comes from a file that only someone with hosting access can create.
    $codeFile = data_dir() . '/setup-code.txt';
    if (!$hash) {
        $code = is_file($codeFile) ? trim((string) file_get_contents($codeFile)) : '';
        if (strlen($code) < 12) page('<h1>Set up reviews</h1><p>In the hosting file manager, open the <b>barkan-data</b> folder and create a file named <b>setup-code.txt</b>. Type a code of at least 12 characters in it, then reload this page.</p>');
        if ($do === 'setup') {
            if (attempts('login', 900) >= 5) back('Too many tries. Wait 15 minutes.');
            $new = (string) ($_POST['password'] ?? '');
            if (!hash_equals($code, trim((string) ($_POST['code'] ?? '')))) { add_attempt('login'); back('That setup code is not right.'); }
            if (mb_strlen($new) < 12) back('Use at least 12 characters for the password.');
            if ($new !== ($_POST['again'] ?? '')) back('The two passwords do not match.');
            setting('password', password_hash($new, PASSWORD_DEFAULT));
            @unlink($codeFile);
            back('Password saved. Sign in to continue.');
        }
        page('<h1>Set up reviews</h1><form method="post" class="card">' . hidden('setup')
            . '<label>Setup code<input name="code" type="password" autocomplete="off" required></label>'
            . '<label>New password, at least 12 characters<input name="password" type="password" autocomplete="new-password" minlength="12" required></label>'
            . '<label>New password again<input name="again" type="password" autocomplete="new-password" minlength="12" required></label><button>Save password</button></form>');
    }

    // The password hash is part of the session, so changing the password signs everyone out.
    $signedIn = hash_equals(hash('sha256', $hash), (string) ($_SESSION['user'] ?? '')) && time() - ($_SESSION['seen'] ?? 0) < 7200;
    if (!$signedIn) {
        if ($do === 'login') {
            if (attempts('login', 900) >= 5) back('Too many tries. Wait 15 minutes.');
            if (!password_verify((string) ($_POST['password'] ?? ''), $hash)) { add_attempt('login'); back('That password is not right.'); }
            session_regenerate_id(true);
            $_SESSION = ['user' => hash('sha256', $hash), 'seen' => time()];
            header('Location: ./', true, 303);
            exit;
        }
        page('<h1>BARKAN B reviews</h1><form method="post" class="card">' . hidden('login') . '<label>Password<input name="password" type="password" autocomplete="current-password" required autofocus></label><button>Sign in</button></form>');
    }
    $_SESSION['seen'] = time();

    if ($post) {
        $id = (int) ($_POST['id'] ?? 0);
        switch ($do) {
            case 'logout':
                $_SESSION = [];
                session_destroy();
                header('Location: ./', true, 303);
                exit;
            case 'show':
            case 'hide':
                db()->prepare('UPDATE reviews SET status = ? WHERE id = ?')->execute([$do === 'show' ? 'shown' : 'hidden', $id]);
                back($do === 'show' ? 'The review is on the website.' : 'The review is hidden from the website.');
            case 'delete':
                db()->prepare('DELETE FROM reviews WHERE id = ?')->execute([$id]);
                back('Review deleted.');
            case 'delete-quote':
                db()->prepare('DELETE FROM quotes WHERE id = ?')->execute([$id]);
                back('Request deleted.');
            case 'edit':
            case 'add':
                [$r, $problem] = read_review($_POST);
                if ($problem) back("Not saved. $problem");
                if ($do === 'edit') {
                    db()->prepare('UPDATE reviews SET name=?, business=?, service=?, rating=?, body=? WHERE id=?')->execute([...array_values($r), $id]);
                    back('Changes saved.');
                }
                $source = clean($_POST['source'] ?? '', 60);
                if ($source === '' || empty($_POST['permission'])) back('Not saved. Say how you received the review, and confirm the customer agreed.');
                db()->prepare("INSERT INTO reviews (name, business, service, rating, body, original, source, status, created) VALUES (?,?,?,?,?,?,?,'shown',?)")
                    ->execute([...array_values($r), $r['body'], $source, time()]);
                back('Review added to the website.');
        }
        back('Nothing was changed.');
    }

    $all = db()->query('SELECT * FROM reviews ORDER BY created DESC, id DESC')->fetchAll();
    // The quote form was removed. Requests it saved earlier stay listed until deleted, or for 180 days.
    $quotes = [];
    if (db()->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'quotes'")->fetchColumn()) {
        db()->prepare('DELETE FROM quotes WHERE created < ?')->execute([time() - 180 * 86400]);
        $quotes = db()->query('SELECT * FROM quotes ORDER BY created DESC, id DESC')->fetchAll();
    }
    $requests = '<section><h2>Earlier quote requests (' . count($quotes) . ')</h2><p>The website no longer takes quote requests. These came in before.</p>';
    foreach ($quotes as $q) {
        $requests .= '<article class="card"><p class="who"><b>' . h($q['name']) . '</b>, ' . date('M j, Y, g:i a', (int) $q['created']) . ($q['emailed'] ? '' : '. <b>Not emailed. Answer it from here.</b>') . '</p><p class="words">' . nl2br(h($q['body'])) . '</p>'
            . '<details><summary>Delete</summary><form method="post"><p>This cannot be undone.</p>' . hidden('delete-quote', (int) $q['id']) . '<button class="danger">Delete this request</button></form></details></article>';
    }
    $requests .= '</section>';
    $body = '<header><h1>BARKAN B website</h1><form method="post">' . hidden('logout') . '<button class="quiet">Sign out</button></form></header>'
        . ($quotes ? $requests : '')
        . '<h2>Reviews</h2><p>Publish honest reviews from real customers only. Fix spelling if you need to, but keep the meaning. The customer’s original words are always kept.</p>';
    foreach (['waiting' => ['Waiting for you', 'No new reviews.'], 'shown' => ['On the website', 'No reviews on the website yet.'], 'hidden' => ['Hidden', '']] as $status => [$title, $empty]) {
        $group = array_filter($all, fn($r) => $r['status'] === $status);
        if (!$group && !$empty) continue;
        $body .= '<section><h2>' . $title . ' (' . count($group) . ')</h2>' . ($group ? '' : "<p>$empty</p>");
        foreach ($group as $r) {
            $id = (int) $r['id'];
            $body .= '<article class="card"><p class="who"><b>' . h($r['name']) . '</b>' . ($r['business'] ? ', ' . h($r['business']) : '') . '<br>' . (int) $r['rating'] . ' out of 5' . ($r['service'] ? ', ' . h($r['service']) : '') . ', ' . date('M j, Y', (int) $r['created']) . '. ' . h($r['source']) . '</p>'
                . '<p class="words">' . nl2br(h($r['body'])) . '</p>'
                . ($r['body'] !== $r['original'] ? '<details><summary>Edited. See the original</summary><p class="words">' . nl2br(h($r['original'])) . '</p></details>' : '')
                . '<div class="row"><form method="post">' . ($status === 'shown' ? hidden('hide', $id) . '<button class="quiet">Hide</button>' : hidden('show', $id) . '<button>Put on website</button>') . '</form></div>'
                . '<details><summary>Edit</summary><form method="post">' . hidden('edit', $id) . fields($r, 'Review') . '<button>Save changes</button></form></details>'
                . '<details><summary>Delete</summary><form method="post"><p>This cannot be undone.</p>' . hidden('delete', $id) . '<button class="danger">Delete this review</button></form></details></article>';
        }
        $body .= '</section>';
    }
    $body .= '<section><h2>Add a review you received</h2><form method="post" class="card">' . hidden('add')
        . fields(['name' => '', 'business' => '', 'service' => '', 'rating' => 5, 'body' => ''], 'Review, in the customer’s words')
        . '<label>How you received it<input name="source" maxlength="60" required placeholder="Email, text message, Google"></label>'
        . '<label class="tick"><input type="checkbox" name="permission" value="1" required> The customer wrote this and agreed to have it on the website</label><button>Add to website</button></form></section>';
    page($body);
} catch (Throwable $e) {
    error_log('BARKAN manage: ' . $e->getMessage());
    http_response_code(500);
    page('<h1>Reviews are not ready</h1><p>Check that the <b>barkan-data</b> folder exists beside public_html and that the server can write to it. The hosting error log has the details.</p>');
}
