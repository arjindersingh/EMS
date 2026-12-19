<?php

require_once __DIR__ . '/../../admin/event_accompanist_funcs.php';

function expectEventAccompanistException(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException($message);
}

$event = [
    'accompanists_enabled' => 1,
    'accompanists_max_count' => 2,
    'accompanists_fee_enabled' => 1,
    'accompanists_fee' => '15.00',
    'accompanists_details_enabled' => 1,
];
$submission = validateEventAccompanists($event, [
    'accompanist_count' => '1',
    'accompanists' => [
        ['salutation' => 'Dr.', 'name' => ' Guest One ', 'mobile' => '+12345678901', 'whatsapp_number' => '', 'email' => 'guest@example.com'],
    ],
]);
if ($submission['count'] !== 1 || $submission['rows'][0]['name'] !== 'Guest One') {
    throw new RuntimeException('Accompanist details were not normalized.');
}
if (calculateRegistrationFeeWithAccompanists('100.00', $event, $submission['count']) !== '115.00') {
    throw new RuntimeException('The accompanist fee was not added to the main registration fee.');
}

expectEventAccompanistException(
    static fn() => validateEventAccompanists($event, ['accompanist_count' => '3']),
    'A count above the event limit was accepted.'
);
expectEventAccompanistException(
    static fn() => validateEventAccompanists($event, ['accompanist_count' => '1', 'accompanists' => [['name' => '']]]),
    'An accompanist without a name was accepted.'
);
expectEventAccompanistException(
    static fn() => validateEventAccompanists($event, ['accompanist_count' => '1', 'accompanists' => [['name' => 'Guest', 'email' => 'invalid']]]),
    'An invalid accompanist email was accepted.'
);

$event['accompanists_fee_enabled'] = 0;
$event['accompanists_details_enabled'] = 0;
$countOnlySubmission = validateEventAccompanists($event, ['accompanist_count' => '2']);
if (calculateRegistrationFeeWithAccompanists('100.00', $event, $countOnlySubmission['count']) !== '100.00') {
    throw new RuntimeException('A disabled accompanist fee changed the registration total.');
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('CREATE TABLE event_registrations (registration_id INTEGER PRIMARY KEY)');
$pdo->exec('INSERT INTO event_registrations (registration_id) VALUES (10), (11)');
$pdo->exec('CREATE TABLE event_registration_accompanists (
    accompanist_id INTEGER PRIMARY KEY AUTOINCREMENT, registration_id INTEGER NOT NULL,
    salutation TEXT, name TEXT, mobile TEXT, whatsapp_number TEXT, email TEXT, fee_amount TEXT
)');
saveEventRegistrationAccompanists($pdo, 10, $submission, $event);
saveEventRegistrationAccompanists($pdo, 11, $countOnlySubmission, $event);
$savedRows = $pdo->query('SELECT * FROM event_registration_accompanists ORDER BY accompanist_id')->fetchAll();
if (count($savedRows) !== 3 || $savedRows[0]['name'] !== 'Guest One'
    || $savedRows[0]['fee_amount'] !== '0.00' || $savedRows[1]['name'] !== null
    || $savedRows[2]['name'] !== null) {
    throw new RuntimeException('Accompanist information was not saved with its registration.');
}

echo "Event accompanist registration tests passed.\n";
