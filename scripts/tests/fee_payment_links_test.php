<?php

require_once __DIR__ . '/../../admin/fee_payment_links_funcs.php';

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('CREATE TABLE event_registrations (
    registration_id INTEGER PRIMARY KEY,
    event_id INTEGER NOT NULL,
    name TEXT,
    designation TEXT,
    institution_name TEXT,
    mobile TEXT,
    whatsapp_number TEXT,
    official_email TEXT,
    registration_fee REAL,
    fee_verification_status TEXT,
    approval_status TEXT
)');
$pdo->exec("INSERT INTO event_registrations VALUES
    (1, 10, 'Unpaid One', '', '', '', '', 'one@example.com', 100, 'pending', 'pending'),
    (2, 10, 'Paid', '', '', '', '', 'paid@example.com', 100, 'verified', 'approved'),
    (3, 10, 'Free', '', '', '', '', 'free@example.com', 0, 'pending', 'pending'),
    (4, 10, 'Denied', '', '', '', '', 'denied@example.com', 100, 'pending', 'denied'),
    (5, 11, 'Other Event', '', '', '', '', 'other@example.com', 100, 'pending', 'pending'),
    (6, 10, 'Unpaid Two', '', '', '', '', 'two@example.com', 150, NULL, NULL)");

$registrations = getPendingFeePaymentRegistrations($pdo, 10);
$registrationIds = array_map(static fn (array $registration): int => (int) $registration['registration_id'], $registrations);
if ($registrationIds !== [1, 6]) {
    throw new RuntimeException('Pending payment recipients did not exclude paid, free, denied, or other-event registrations.');
}

if (!isEventPaymentLinkConfigured(['payment_upi_enabled' => 1, 'payment_upi_id' => 'name@bank'])
    || isEventPaymentLinkConfigured(['payment_upi_enabled' => 0, 'payment_upi_id' => 'name@bank'])
    || isEventPaymentLinkConfigured(['payment_upi_enabled' => 1, 'payment_upi_id' => 'invalid-upi'])) {
    throw new RuntimeException('Event payment-link readiness did not validate UPI configuration.');
}

echo "Fee payment link tests passed.\n";
