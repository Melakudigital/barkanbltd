<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

/* GET returns approved reviews. POST saves a new one, which stays hidden until the owner approves it. */

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $rows = db()->query("SELECT id, name, business, service, rating, body, created FROM reviews WHERE status = 'shown' ORDER BY created DESC, id DESC LIMIT 30")->fetchAll();
        reply(200, ['reviews' => $rows]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(405, ['error' => 'Not allowed.']);

    $in = read_post();
    [$review, $problem] = read_review($in);
    if ($problem) reply(422, ['error' => $problem]);
    if (($in['agree'] ?? false) !== true) reply(422, ['error' => 'Tick the box to agree before you send.']);
    if (attempts('review', 86400) >= 3) reply(429, ['error' => 'You have sent several reviews today. Try again tomorrow.']);
    if ((int) db()->query("SELECT COUNT(*) FROM reviews WHERE status = 'waiting'")->fetchColumn() >= 200)
        reply(503, ['error' => 'Reviews are closed for now. Try again later.']);

    add_attempt('review');
    db()->prepare("INSERT INTO reviews (name, business, service, rating, body, original, source, created) VALUES (?,?,?,?,?,?,'Website form',?)")
        ->execute([$review['name'], $review['business'], $review['service'], $review['rating'], $review['body'], $review['body'], time()]);
    reply(201, ['ok' => true]);
} catch (Throwable $e) {
    error_log('BARKAN reviews: ' . $e->getMessage());
    reply(500, ['error' => 'The review could not be saved. Try again later.']);
}
