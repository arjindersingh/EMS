<?php

require_once __DIR__ . '/../../admin/registration_approval_funcs.php';

$message = buildFeeVerificationEmailBody(
    [
        'event_title' => 'Annual Meet',
        'fee_verification_email_template' => 'Dear {{candidate_name}}, fee {{fee_amount}} for {{event_title}} is verified. Ref {{registration_id}}.',
    ],
    [
        'name' => 'A. Participant',
        'registration_id' => 42,
        'registration_fee' => '125.50',
    ]
);
if ($message !== 'Dear A. Participant, fee 125.50 for Annual Meet is verified. Ref 42.') {
    throw new RuntimeException('Fee verification email placeholders were not populated correctly.');
}

$blankMessage = buildFeeVerificationEmailBody(
    ['fee_verification_email_template' => ''],
    ['name' => 'Participant', 'registration_id' => 1, 'registration_fee' => 0]
);
if ($blankMessage !== '') {
    throw new RuntimeException('An empty fee verification email template should produce an empty message.');
}

echo "Registration fee verification tests passed.\n";
