<?php

require_once __DIR__ . '/../../admin/event_payment_funcs.php';
require_once __DIR__ . '/../../admin/registration_delivery_funcs.php';

function expectEventPaymentException(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException($message);
}

$paymentLink = buildEventUpiPaymentLink('name@bank', 'Annual Meet & Awards', '125.50', 42);
$query = [];
parse_str((string) parse_url($paymentLink, PHP_URL_QUERY), $query);
if (parse_url($paymentLink, PHP_URL_SCHEME) !== 'upi'
    || ($query['pa'] ?? '') !== 'name@bank'
    || ($query['pn'] ?? '') !== 'Annual Meet & Awards'
    || ($query['am'] ?? '') !== '125.50'
    || ($query['cu'] ?? '') !== 'INR'
    || ($query['tn'] ?? '') !== 'EMS registration 42') {
    throw new RuntimeException('The UPI payment link did not preserve the payment details.');
}

expectEventPaymentException(
    static fn() => validateEventPaymentMethodInput(
        ['payment_upi_enabled' => 1, 'payment_upi_id' => 'name@bank'],
        [],
        null
    ),
    'UPI was enabled without a QR image.'
);

$emailBody = buildEventRegistrationPaymentEmailBody(
    [
        'event_title' => 'Annual Meet',
        'registration_link_email_template' => 'Hello {{candidate_name}}, pay for {{event_title}}: {{registration_link}}',
    ],
    ['registration_id' => 42, 'name' => 'A. Participant'],
    $paymentLink
);
if ($emailBody !== "Hello A. Participant, pay for Annual Meet: {$paymentLink}\n\nRegistration ID: 42") {
    throw new RuntimeException('The payment link email template was not populated correctly.');
}

$fallbackBody = buildEventRegistrationPaymentEmailBody(
    ['event_title' => 'Annual Meet', 'registration_link_email_template' => 'Thank you {{candidate_name}}.'],
    ['registration_id' => 42, 'name' => 'A. Participant'],
    $paymentLink
);
if (strpos($fallbackBody, $paymentLink) === false || strpos($fallbackBody, 'Registration ID: 42') === false) {
    throw new RuntimeException('The payment email did not append missing payment details.');
}

echo "Event payment tests passed.\n";
