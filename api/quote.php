<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

/* Saves a quote request, then emails it to the owner. Saving first means no request is lost if the email fails. */

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(405, ['error' => 'Not allowed.']);
    $in = read_post();

    $name = clean($in['name'] ?? '', 80);
    $email = clean($in['email'] ?? '', 120);
    $phone = clean($in['phone'] ?? '', 40);
    if ($name === '') reply(422, ['error' => 'Enter your name.']);
    if ($email === '' && $phone === '') reply(422, ['error' => 'Enter an email or a phone number so we can reply.']);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) reply(422, ['error' => 'Check the email address.']);
    if (attempts('quote', 86400) >= 5) reply(429, ['error' => 'You have sent several requests today. Please call us instead.']);

    $areas = is_array($in['areas'] ?? null) ? implode(', ', array_filter(array_map(fn($a) => clean($a, 60), array_slice($in['areas'], 0, 12)))) : '';
    $lines = ['Service' => clean($in['service'] ?? '', 60), 'Areas' => $areas ?: 'Not chosen yet'];
    foreach (['place' => 'Place', 'size' => 'Size', 'frequency' => 'How often', 'time' => 'Best time', 'quoteBy' => 'Quote by'] as $key => $label) $lines[$label] = clean($in[$key] ?? '', 60);
    $lines += ['Name' => $name, 'Company' => clean($in['company'] ?? '', 80), 'Email' => $email, 'Phone' => $phone];
    $body = '';
    foreach ($lines as $label => $value) if ($value !== '') $body .= "$label: $value\n";
    $notes = clean($in['notes'] ?? '', 1000, true);
    if ($notes !== '') $body .= "\nNotes:\n$notes\n";

    add_attempt('quote');
    db()->prepare('DELETE FROM quotes WHERE created < ?')->execute([time() - QUOTES_KEPT_DAYS * 86400]);
    db()->prepare('INSERT INTO quotes (name, email, phone, body, created) VALUES (?,?,?,?,?)')->execute([$name, $email, $phone, $body, time()]);
    $id = (int) db()->lastInsertId();

    // clean() has already removed line breaks, so nothing typed in the form can add email headers.
    $headers = ['From' => 'BARKAN B website <' . QUOTES_TO . '>', 'Content-Type' => 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding' => '8bit', 'MIME-Version' => '1.0'];
    if ($email !== '') $headers['Reply-To'] = $email;
    $subject = mb_encode_mimeheader('Quote request from ' . $name, 'UTF-8', 'B');
    $sent = @mail(QUOTES_TO, $subject, $body, $headers, '-f' . QUOTES_TO);
    if ($sent) db()->prepare('UPDATE quotes SET emailed = 1 WHERE id = ?')->execute([$id]);
    else error_log("BARKAN quote $id was saved but the email was not sent.");
    reply(201, ['ok' => true]);
} catch (Throwable $e) {
    error_log('BARKAN quote: ' . $e->getMessage());
    reply(500, ['error' => 'The request could not be sent.']);
}
