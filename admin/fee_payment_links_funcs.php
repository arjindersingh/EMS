<?php

declare(strict_types=1);

function getPendingFeePaymentRegistrations(PDO $pdo, int $eventId): array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT registration_id, name, designation, institution_name, mobile, whatsapp_number,
               official_email, registration_fee, fee_verification_status, approval_status
        FROM event_registrations
        WHERE event_id = :event_id
          AND registration_fee > 0
          AND COALESCE(fee_verification_status, 'pending') <> 'verified'
          AND COALESCE(approval_status, 'pending') <> 'denied'
        ORDER BY name ASC, registration_id ASC
SQL);
    $statement->execute([':event_id' => $eventId]);
    return $statement->fetchAll() ?: [];
}

function isEventPaymentLinkConfigured(array $event): bool
{
    return !empty($event['payment_upi_enabled'])
        && preg_match('/^[A-Za-z0-9._-]{1,256}@[A-Za-z0-9.-]{2,64}$/', trim((string) ($event['payment_upi_id'] ?? ''))) === 1;
}
