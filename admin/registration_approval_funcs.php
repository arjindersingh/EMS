<?php

declare(strict_types=1);

require_once __DIR__ . '/event_schedule_fee_funcs.php';

function ensureRegistrationApprovalStorage(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS event_registrations (
            registration_id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            schedule_id INT NULL,
            registration_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            salutation VARCHAR(20) NOT NULL,
            name VARCHAR(255) NOT NULL,
            designation VARCHAR(100),
            teacher_post VARCHAR(100),
            role VARCHAR(100),
            photograph_name VARCHAR(255),
            photograph_path VARCHAR(500),
            institution_name VARCHAR(255),
            affiliation_number VARCHAR(100),
            institution_level VARCHAR(100),
            experience VARCHAR(100),
            mobile VARCHAR(20),
            whatsapp_number VARCHAR(20),
            official_email VARCHAR(255),
            institution_address TEXT,
            city VARCHAR(100),
            district VARCHAR(100),
            state VARCHAR(100),
            declaration_accepted TINYINT(1) DEFAULT 0,
            qr_code_path VARCHAR(500),
            pass_code CHAR(5) NULL,
            approval_status ENUM('pending', 'approved', 'denied') NOT NULL DEFAULT 'pending',
            reviewed_at DATETIME NULL,
            reviewed_by VARCHAR(255) NULL,
            reviewed_by_user_id INT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_event_id (event_id),
            INDEX idx_event_approval (event_id, approval_status)
        )
SQL);
    ensureEventRegistrationScheduleFeeColumns($pdo);

    $columns = [
        'country' => 'ALTER TABLE event_registrations ADD COLUMN country VARCHAR(100) NULL AFTER state',
        'approval_status' => "ALTER TABLE event_registrations ADD COLUMN approval_status ENUM('pending', 'approved', 'denied') NOT NULL DEFAULT 'pending' AFTER qr_code_path",
        'pass_code' => 'ALTER TABLE event_registrations ADD COLUMN pass_code CHAR(5) NULL AFTER qr_code_path',
        'fee_verification_status' => "ALTER TABLE event_registrations ADD COLUMN fee_verification_status ENUM('pending', 'verified') NOT NULL DEFAULT 'pending' AFTER approval_status",
        'fee_verified_at' => 'ALTER TABLE event_registrations ADD COLUMN fee_verified_at DATETIME NULL AFTER fee_verification_status',
        'fee_verified_by' => 'ALTER TABLE event_registrations ADD COLUMN fee_verified_by VARCHAR(255) NULL AFTER fee_verified_at',
        'fee_verified_by_user_id' => 'ALTER TABLE event_registrations ADD COLUMN fee_verified_by_user_id INT NULL AFTER fee_verified_by',
        'reviewed_at' => 'ALTER TABLE event_registrations ADD COLUMN reviewed_at DATETIME NULL AFTER approval_status',
        'reviewed_by' => 'ALTER TABLE event_registrations ADD COLUMN reviewed_by VARCHAR(255) NULL AFTER reviewed_at',
        'reviewed_by_user_id' => 'ALTER TABLE event_registrations ADD COLUMN reviewed_by_user_id INT NULL AFTER reviewed_by',
    ];

    $check = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
    );
    foreach ($columns as $column => $sql) {
        $check->execute([':table_name' => 'event_registrations', ':column_name' => $column]);
        if ((int) $check->fetchColumn() === 0) {
            $pdo->exec($sql);
        }
    }

    $eventColumns = [
        'fee_verification_whatsapp_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'fee_verification_email_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'fee_verification_whatsapp_template' => 'VARCHAR(255) NULL',
        'fee_verification_email_template' => 'TEXT NULL',
    ];
    foreach ($eventColumns as $column => $definition) {
        $check->execute([':table_name' => 'events', ':column_name' => $column]);
        if ((int) $check->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE events ADD COLUMN ' . $column . ' ' . $definition);
        }
    }

    $indexCheck = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND INDEX_NAME = :index_name'
    );
    $indexCheck->execute([':table_name' => 'event_registrations', ':index_name' => 'idx_event_approval']);
    if ((int) $indexCheck->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE event_registrations ADD INDEX idx_event_approval (event_id, approval_status)');
    }

    $indexCheck->execute([':table_name' => 'event_registrations', ':index_name' => 'uq_event_pass_code']);
    if ((int) $indexCheck->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE event_registrations ADD UNIQUE INDEX uq_event_pass_code (event_id, pass_code)');
    }
}

function getOpenEventsForApproval(PDO $pdo, bool $includeEventsWithoutRegistration = false): array
{
    $registrationFilter = $includeEventsWithoutRegistration ? '' : ' AND registration_required = 1';
    $statement = $pdo->query(<<<SQL
        SELECT event_id, event_title, event_code, start_date
        FROM events
        WHERE event_status = 'Open'
          {$registrationFilter}
          AND (end_date IS NULL OR end_date >= CURDATE())
        ORDER BY start_date ASC, event_title ASC
SQL);
    return $statement->fetchAll();
}

function getEventRegistrationsForApproval(PDO $pdo, int $eventId): array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT registration_id, name, designation, institution_name, registration_fee,
               fee_verification_status, approval_status, reviewed_at, reviewed_by, reviewed_by_user_id
        FROM event_registrations
        WHERE event_id = :event_id
        ORDER BY created_at ASC, registration_id ASC
SQL);
    $statement->execute([':event_id' => $eventId]);
    return $statement->fetchAll();
}

function getEventRegistrationsForFeeVerification(PDO $pdo, int $eventId): array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT registration_id, name, designation, institution_name, registration_fee,
               whatsapp_number, official_email, fee_verification_status, fee_verified_at,
               fee_verified_by, approval_status
        FROM event_registrations
        WHERE event_id = :event_id
        ORDER BY created_at ASC, registration_id ASC
SQL);
    $statement->execute([':event_id' => $eventId]);
    return $statement->fetchAll();
}

function getEventFeeVerificationSettings(PDO $pdo, int $eventId): ?array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT fee_verification_whatsapp_enabled, fee_verification_email_enabled,
               fee_verification_whatsapp_template, fee_verification_email_template
        FROM events WHERE event_id = :event_id LIMIT 1
SQL);
    $statement->execute([':event_id' => $eventId]);
    $settings = $statement->fetch();
    return $settings ?: null;
}

function saveEventFeeVerificationSettings(PDO $pdo, int $eventId, array $data): void
{
    $settings = getEventFeeVerificationSettings($pdo, $eventId);
    if ($eventId <= 0 || $settings === null) {
        throw new InvalidArgumentException('Select a valid event.');
    }

    foreach (['fee_verification_whatsapp_template', 'fee_verification_email_template'] as $field) {
        if (!is_scalar($data[$field] ?? '')) {
            throw new InvalidArgumentException('Enter valid fee verification message templates.');
        }
    }
    $whatsappTemplate = trim((string) ($data['fee_verification_whatsapp_template'] ?? ''));
    $emailTemplate = (string) ($data['fee_verification_email_template'] ?? '');
    $whatsappEnabled = !empty($data['fee_verification_whatsapp_enabled']) ? 1 : 0;
    $emailEnabled = !empty($data['fee_verification_email_enabled']) ? 1 : 0;
    if ($whatsappEnabled && $whatsappTemplate === '') {
        throw new InvalidArgumentException('Enter the approved WhatsApp fee verification template name or turn WhatsApp off.');
    }
    if (strlen($whatsappTemplate) > 255) {
        throw new InvalidArgumentException('The WhatsApp template name must be 255 characters or fewer.');
    }
    if ($emailEnabled && trim($emailTemplate) === '') {
        throw new InvalidArgumentException('Enter an email fee verification message or turn email off.');
    }
    if (strlen($emailTemplate) > 20000) {
        throw new InvalidArgumentException('The email message must be 20,000 characters or fewer.');
    }

    $statement = $pdo->prepare(<<<'SQL'
        UPDATE events
        SET fee_verification_whatsapp_enabled = :whatsapp_enabled,
            fee_verification_email_enabled = :email_enabled,
            fee_verification_whatsapp_template = :whatsapp_template,
            fee_verification_email_template = :email_template
        WHERE event_id = :event_id
SQL);
    $statement->execute([
        ':whatsapp_enabled' => $whatsappEnabled,
        ':email_enabled' => $emailEnabled,
        ':whatsapp_template' => $whatsappTemplate !== '' ? $whatsappTemplate : null,
        ':email_template' => trim($emailTemplate) !== '' ? $emailTemplate : null,
        ':event_id' => $eventId,
    ]);
}

function buildFeeVerificationEmailBody(array $event, array $registration): string
{
    $template = (string) ($event['fee_verification_email_template'] ?? '');
    $values = [
        '{{candidate_name}}' => trim((string) ($registration['name'] ?? 'Participant')) ?: 'Participant',
        '{{event_title}}' => trim((string) ($event['event_title'] ?? 'the event')),
        '{{registration_id}}' => (string) (int) ($registration['registration_id'] ?? 0),
        '{{fee_amount}}' => number_format((float) ($registration['registration_fee'] ?? 0), 2),
    ];
    return strtr($template, $values);
}

function sendFeeVerificationNotifications(PDO $pdo, array $event, array $registration): array
{
    require_once __DIR__ . '/feedback_funcs.php';

    $errors = [];
    if (!empty($event['fee_verification_email_enabled'])) {
        $email = trim((string) ($registration['official_email'] ?? ''));
        $emailError = '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email was not sent: no valid email address is recorded.';
        } elseif (!sendFeedbackEmail(
            $pdo,
            $email,
            'Fee payment verified for ' . trim((string) ($event['event_title'] ?? 'your event')),
            buildFeeVerificationEmailBody($event, $registration),
            $emailError
        )) {
            $errors[] = 'Email was not sent' . ($emailError !== '' ? ': ' . $emailError : '.');
        }
    }

    if (!empty($event['fee_verification_whatsapp_enabled'])) {
        $whatsappNumber = trim((string) ($registration['whatsapp_number'] ?? ''));
        $template = trim((string) ($event['fee_verification_whatsapp_template'] ?? ''));
        if ($whatsappNumber === '') {
            $errors[] = 'WhatsApp was not sent: no WhatsApp number is recorded.';
        } elseif (!sendFeedbackWhatsapp($pdo, $whatsappNumber, $template, [
            'text' => $template,
            'params' => implode(',', [
                trim((string) ($registration['name'] ?? 'Participant')),
                trim((string) ($event['event_title'] ?? '')),
                (string) (int) ($registration['registration_id'] ?? 0),
                number_format((float) ($registration['registration_fee'] ?? 0), 2),
            ]),
            'htype' => '',
            'url' => '',
        ])) {
            $errors[] = 'WhatsApp message was not sent.';
        }
    }
    return $errors;
}

function verifyRegistrationFee(
    PDO $pdo,
    int $eventId,
    int $registrationId,
    ?int $verifiedByUserId,
    string $verifiedBy
): array {
    $statement = $pdo->prepare(<<<'SQL'
        SELECT r.registration_id, r.name, r.registration_fee, r.whatsapp_number, r.official_email,
               r.fee_verification_status, e.event_title, e.fee_verification_whatsapp_enabled,
               e.fee_verification_email_enabled, e.fee_verification_whatsapp_template,
               e.fee_verification_email_template
        FROM event_registrations r
        INNER JOIN events e ON e.event_id = r.event_id
        WHERE r.registration_id = :registration_id AND r.event_id = :event_id
        LIMIT 1
SQL);
    $statement->execute([':registration_id' => $registrationId, ':event_id' => $eventId]);
    $registration = $statement->fetch();
    if (!$registration) {
        throw new InvalidArgumentException('The selected registration could not be found.');
    }
    if ((float) $registration['registration_fee'] <= 0) {
        throw new InvalidArgumentException('This registration has no fee to verify.');
    }
    if ($registration['fee_verification_status'] === 'verified') {
        throw new InvalidArgumentException('The fee for this registration has already been verified.');
    }

    $update = $pdo->prepare(<<<'SQL'
        UPDATE event_registrations
        SET fee_verification_status = 'verified', fee_verified_at = NOW(),
            fee_verified_by = :verified_by, fee_verified_by_user_id = :verified_by_user_id
        WHERE registration_id = :registration_id AND event_id = :event_id
          AND fee_verification_status = 'pending'
SQL);
    $update->execute([
        ':verified_by' => $verifiedBy,
        ':verified_by_user_id' => $verifiedByUserId,
        ':registration_id' => $registrationId,
        ':event_id' => $eventId,
    ]);
    if ($update->rowCount() === 0) {
        throw new InvalidArgumentException('The fee status changed. Refresh the page and try again.');
    }

    return sendFeeVerificationNotifications($pdo, $registration, $registration);
}

function openEventExists(PDO $pdo, int $eventId, bool $includeEventsWithoutRegistration = false): bool
{
    $registrationFilter = $includeEventsWithoutRegistration ? '' : ' AND registration_required = 1';
    $statement = $pdo->prepare(<<<SQL
        SELECT COUNT(*)
        FROM events
        WHERE event_id = :event_id
          AND event_status = 'Open'
          {$registrationFilter}
          AND (end_date IS NULL OR end_date >= CURDATE())
SQL);
    $statement->execute([':event_id' => $eventId]);
    return (int) $statement->fetchColumn() > 0;
}

function setRegistrationApproval(PDO $pdo, int $eventId, int $registrationId, string $status, ?int $reviewedByUserId, string $reviewedBy): bool
{
    if (!in_array($status, ['approved', 'denied'], true)) {
        throw new InvalidArgumentException('Invalid approval status.');
    }
    if ($status === 'approved') {
        $feeCheck = $pdo->prepare(
            "SELECT registration_fee, fee_verification_status FROM event_registrations WHERE registration_id = :registration_id AND event_id = :event_id"
        );
        $feeCheck->execute([':registration_id' => $registrationId, ':event_id' => $eventId]);
        $registration = $feeCheck->fetch();
        if (!$registration) {
            return false;
        }
        if ((float) $registration['registration_fee'] > 0 && $registration['fee_verification_status'] !== 'verified') {
            throw new InvalidArgumentException('Verify the registration fee before approving this registration.');
        }
    }

    $statement = $pdo->prepare(<<<'SQL'
        UPDATE event_registrations
        SET approval_status = :status, reviewed_at = NOW(), reviewed_by = :reviewed_by, reviewed_by_user_id = :reviewed_by_user_id
        WHERE registration_id = :registration_id AND event_id = :event_id
SQL);
    $statement->execute([
        ':status' => $status,
        ':reviewed_by' => $reviewedBy,
        ':reviewed_by_user_id' => $reviewedByUserId,
        ':registration_id' => $registrationId,
        ':event_id' => $eventId,
    ]);
    return $statement->rowCount() > 0;
}

function setAllRegistrationApprovals(PDO $pdo, int $eventId, string $status, ?int $reviewedByUserId, string $reviewedBy): int
{
    if (!in_array($status, ['approved', 'denied'], true)) {
        throw new InvalidArgumentException('Invalid approval status.');
    }

    $statement = $pdo->prepare(<<<'SQL'
        UPDATE event_registrations
        SET approval_status = :status, reviewed_at = NOW(), reviewed_by = :reviewed_by, reviewed_by_user_id = :reviewed_by_user_id
        WHERE event_id = :event_id
          AND (:status_filter != 'approved' OR registration_fee <= 0 OR fee_verification_status = 'verified')
SQL);
    $statement->execute([
        ':status' => $status,
        ':status_filter' => $status,
        ':reviewed_by' => $reviewedBy,
        ':reviewed_by_user_id' => $reviewedByUserId,
        ':event_id' => $eventId,
    ]);
    return $statement->rowCount();
}

function countUnverifiedPaidRegistrations(PDO $pdo, int $eventId): int
{
    $statement = $pdo->prepare(
        "SELECT COUNT(*) FROM event_registrations WHERE event_id = :event_id AND registration_fee > 0 AND fee_verification_status <> 'verified'"
    );
    $statement->execute([':event_id' => $eventId]);
    return (int) $statement->fetchColumn();
}
