<?php

// Event helper functions (no side effects)
require_once __DIR__ . '/registration_delivery_funcs.php';
require_once __DIR__ . '/event_schedule_fee_funcs.php';
require_once __DIR__ . '/event_accompanist_funcs.php';
require_once __DIR__ . '/registration_field_funcs.php';
require_once __DIR__ . '/event_payment_funcs.php';

function ensureEventsTable(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS events (
            event_id INT AUTO_INCREMENT PRIMARY KEY,
            event_title VARCHAR(255) NOT NULL,
            event_code VARCHAR(50) UNIQUE,
            event_tagline VARCHAR(255),
            event_theme VARCHAR(255),
            event_type ENUM('Academic','Cultural','Sports','Seminar','Workshop','Conference','Meeting','Celebration','Competition','Other') DEFAULT 'Other',
            event_status ENUM('Open','Suspended','Delayed','Postponed','Closed') NOT NULL DEFAULT 'Open',
            event_description TEXT,
            start_date DATE NOT NULL,
            end_date DATE,
            start_time TIME,
            end_time TIME,
            venue_name VARCHAR(255),
            venue_address TEXT,
            city VARCHAR(20),
            state VARCHAR(20),
            country VARCHAR(20),
            registration_required TINYINT(1) DEFAULT 0,
            registration_start_date DATE,
            registration_end_date DATE,
            registration_duration_fee_enabled TINYINT(1) NOT NULL DEFAULT 0,
            registration_duration_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            payment_upi_enabled TINYINT(1) NOT NULL DEFAULT 0,
            payment_cash_on_event_day_enabled TINYINT(1) NOT NULL DEFAULT 0,
            payment_upi_id VARCHAR(255) NULL,
            payment_qr_path VARCHAR(500) NULL,
            payment_qr_name VARCHAR(255) NULL,
            accompanists_enabled TINYINT(1) NOT NULL DEFAULT 0,
            accompanists_max_count INT UNSIGNED NOT NULL DEFAULT 0,
            accompanists_fee_enabled TINYINT(1) NOT NULL DEFAULT 0,
            accompanists_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            accompanists_details_enabled TINYINT(1) NOT NULL DEFAULT 0,
            registration_fee DECIMAL(10,2) DEFAULT 0.00,
            registration_link_whatsapp_template VARCHAR(255),
            registration_link_email_template TEXT,
            created_by INT,
            updated_by INT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )
SQL
    );

    ensureEventRegistrationDurationFeeColumns($pdo);
    ensureEventPaymentMethodSettings($pdo);
    ensureEventAccompanistSettings($pdo);
    ensureEventRegistrationFieldSettingsTable($pdo);
    ensureEventRegistrationDeliverySettings($pdo);

    $statusColumn = $pdo->query("SHOW COLUMNS FROM events LIKE 'event_status'");
    if ($statusColumn && $statusColumn->fetch() === false) {
        $pdo->exec(
            "ALTER TABLE events ADD COLUMN event_status ENUM('Open','Suspended','Delayed','Postponed','Closed') NOT NULL DEFAULT 'Open' AFTER event_type"
        );
    }

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS event_schedules (
            schedule_id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            schedule_start_date DATE NOT NULL,
            schedule_end_date DATE,
            schedule_description TEXT,
            registration_fee_enabled TINYINT(1) NOT NULL DEFAULT 0,
            registration_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_event_schedules_event
                FOREIGN KEY (event_id) REFERENCES events(event_id)
                ON DELETE CASCADE
                ON UPDATE CASCADE
        )
SQL
    );
    ensureEventScheduleFeeColumns($pdo);
}

function getAllEvents(PDO $pdo): array
{
    $statement = $pdo->query('SELECT * FROM events ORDER BY start_date DESC, event_title ASC');
    return $statement ? $statement->fetchAll() : [];
}

function getOpenEvents(PDO $pdo): array
{
    $statement = $pdo->prepare(
        "SELECT * FROM events WHERE event_status = :event_status ORDER BY start_date DESC, event_title ASC"
    );
    $statement->execute([':event_status' => 'Open']);
    return $statement->fetchAll() ?: [];
}

function getEventById(PDO $pdo, int $eventId): ?array
{
    $statement = $pdo->prepare('SELECT * FROM events WHERE event_id = :event_id LIMIT 1');
    $statement->execute([':event_id' => $eventId]);
    $event = $statement->fetch();
    return $event ?: null;
}

function getEventSchedulesByEventId(PDO $pdo, int $eventId): array
{
    $statement = $pdo->prepare('SELECT * FROM event_schedules WHERE event_id = :event_id ORDER BY schedule_start_date ASC, schedule_end_date ASC, schedule_id ASC');
    $statement->execute([':event_id' => $eventId]);
    return $statement->fetchAll() ?: [];
}

function getEventScheduleById(PDO $pdo, int $scheduleId): ?array
{
    $statement = $pdo->prepare('SELECT * FROM event_schedules WHERE schedule_id = :schedule_id LIMIT 1');
    $statement->execute([':schedule_id' => $scheduleId]);
    $schedule = $statement->fetch();
    return $schedule ?: null;
}

function saveEventSchedule(PDO $pdo, array $data): int
{
    $scheduleId = (int) ($data['schedule_id'] ?? 0);
    $eventId = (int) ($data['event_id'] ?? 0);
    $scheduleStartDate = trim((string) ($data['schedule_start_date'] ?? ''));
    $scheduleEndDate = trim((string) ($data['schedule_end_date'] ?? ''));
    $scheduleDescription = trim((string) ($data['schedule_description'] ?? ''));
    $registrationFeeEnabled = !empty($data['registration_fee_enabled']) ? 1 : 0;
    $registrationFee = normalizeScheduleRegistrationFee(
        $data['registration_fee'] ?? '',
        $registrationFeeEnabled === 1
    );

    if ($eventId <= 0 || $scheduleStartDate === '') {
        throw new InvalidArgumentException('Please select an event and provide a start date for the schedule.');
    }

    $payload = [
        ':event_id' => $eventId,
        ':schedule_start_date' => $scheduleStartDate,
        ':schedule_end_date' => $scheduleEndDate === '' ? null : $scheduleEndDate,
        ':schedule_description' => $scheduleDescription === '' ? null : $scheduleDescription,
        ':registration_fee_enabled' => $registrationFeeEnabled,
        ':registration_fee' => $registrationFee,
    ];

    if ($scheduleId > 0) {
        $payload[':schedule_id'] = $scheduleId;
        $pdo->prepare(
            'UPDATE event_schedules SET event_id = :event_id, schedule_start_date = :schedule_start_date, schedule_end_date = :schedule_end_date, schedule_description = :schedule_description, registration_fee_enabled = :registration_fee_enabled, registration_fee = :registration_fee WHERE schedule_id = :schedule_id'
        )->execute($payload);
        return $scheduleId;
    }

    $statement = $pdo->prepare(
        'INSERT INTO event_schedules (event_id, schedule_start_date, schedule_end_date, schedule_description, registration_fee_enabled, registration_fee) VALUES (:event_id, :schedule_start_date, :schedule_end_date, :schedule_description, :registration_fee_enabled, :registration_fee)'
    );
    $statement->execute($payload);
    return (int) $pdo->lastInsertId();
}

function deleteEventSchedule(PDO $pdo, int $scheduleId): void
{
    $statement = $pdo->prepare('DELETE FROM event_schedules WHERE schedule_id = :schedule_id');
    $statement->execute([':schedule_id' => $scheduleId]);
}

function saveEvent(PDO $pdo, array $data): int
{
    $eventId = (int) ($data['event_id'] ?? 0);
    $eventTitle = trim((string) ($data['event_title'] ?? ''));
    $eventCode = trim((string) ($data['event_code'] ?? ''));
    $eventTagline = trim((string) ($data['event_tagline'] ?? ''));
    $eventTheme = trim((string) ($data['event_theme'] ?? ''));
    $eventType = trim((string) ($data['event_type'] ?? 'Other'));
    $eventStatus = trim((string) ($data['event_status'] ?? 'Open'));
    $eventDescription = trim((string) ($data['event_description'] ?? ''));
    $startDate = trim((string) ($data['start_date'] ?? ''));
    $endDate = trim((string) ($data['end_date'] ?? ''));
    $startTime = trim((string) ($data['start_time'] ?? ''));
    $endTime = trim((string) ($data['end_time'] ?? ''));
    $venueName = trim((string) ($data['venue_name'] ?? ''));
    $venueAddress = trim((string) ($data['venue_address'] ?? ''));
    $city = trim((string) ($data['city'] ?? ''));
    $state = trim((string) ($data['state'] ?? ''));
    $country = trim((string) ($data['country'] ?? ''));
    $registrationRequired = !empty($data['registration_required']) ? 1 : 0;
    $paymentUpiEnabled = !empty($data['payment_upi_enabled']) ? 1 : 0;
    $paymentCashOnEventDayEnabled = !empty($data['payment_cash_on_event_day_enabled']) ? 1 : 0;
    $registrationStartDate = trim((string) ($data['registration_start_date'] ?? ''));
    $registrationEndDate = trim((string) ($data['registration_end_date'] ?? ''));
    $registrationFee = trim((string) ($data['registration_fee'] ?? '0.00'));
    $currentEvent = $eventId > 0 ? getEventById($pdo, $eventId) : null;
    $registrationDurationFeeEnabled = array_key_exists('registration_duration_fee_enabled', $data)
        ? (!empty($data['registration_duration_fee_enabled']) ? 1 : 0)
        : (int) ($currentEvent['registration_duration_fee_enabled'] ?? 0);
    $registrationDurationFee = normalizeScheduleRegistrationFee(
        $data['registration_duration_fee'] ?? ($currentEvent['registration_duration_fee'] ?? '0.00'),
        $registrationDurationFeeEnabled === 1
    );
    $accompanistsEnabled = !empty($data['accompanists_enabled']) ? 1 : 0;
    $accompanistsMaxCount = filter_var(
        $data['accompanists_max_count'] ?? ($currentEvent['accompanists_max_count'] ?? 0),
        FILTER_VALIDATE_INT
    );
    $accompanistsFeeEnabled = !empty($data['accompanists_fee_enabled']) ? 1 : 0;
    $accompanistsDetailsEnabled = !empty($data['accompanists_details_enabled']) ? 1 : 0;
    $accompanistsFee = normalizeScheduleRegistrationFee(
        $data['accompanists_fee'] ?? ($currentEvent['accompanists_fee'] ?? '0.00'),
        $accompanistsEnabled === 1 && $accompanistsFeeEnabled === 1
    );

    if ($accompanistsMaxCount === false || $accompanistsMaxCount < 0 || $accompanistsMaxCount > 50) {
        throw new InvalidArgumentException('The maximum number of accompanists must be between 0 and 50.');
    }
    if ($accompanistsEnabled === 1 && $accompanistsMaxCount < 1) {
        throw new InvalidArgumentException('Set the maximum number of accompanists to at least 1, or disable accompanists.');
    }
    if ($accompanistsEnabled !== 1) {
        $accompanistsMaxCount = 0;
        $accompanistsFeeEnabled = 0;
        $accompanistsDetailsEnabled = 0;
        $accompanistsFee = '0.00';
    } elseif ($accompanistsFeeEnabled !== 1) {
        $accompanistsFee = '0.00';
    }

    if ($eventTitle === '' || $startDate === '') {
        throw new InvalidArgumentException('Event title and start date are required.');
    }

    $allowedStatuses = ['Open', 'Suspended', 'Delayed', 'Postponed', 'Closed'];
    if (!in_array($eventStatus, $allowedStatuses, true)) {
        throw new InvalidArgumentException('Please select a valid event status.');
    }

    $payload = [
        ':event_title' => $eventTitle,
        ':event_code' => $eventCode === '' ? null : $eventCode,
        ':event_tagline' => $eventTagline === '' ? null : $eventTagline,
        ':event_theme' => $eventTheme === '' ? null : $eventTheme,
        ':event_type' => $eventType,
        ':event_status' => $eventStatus,
        ':event_description' => $eventDescription === '' ? null : $eventDescription,
        ':start_date' => $startDate,
        ':end_date' => $endDate === '' ? null : $endDate,
        ':start_time' => $startTime === '' ? null : $startTime,
        ':end_time' => $endTime === '' ? null : $endTime,
        ':venue_name' => $venueName === '' ? null : $venueName,
        ':venue_address' => $venueAddress === '' ? null : $venueAddress,
        ':city' => $city === '' ? null : $city,
        ':state' => $state === '' ? null : $state,
        ':country' => $country === '' ? null : $country,
        ':registration_required' => $registrationRequired,
        ':payment_upi_enabled' => $paymentUpiEnabled,
        ':payment_cash_on_event_day_enabled' => $paymentCashOnEventDayEnabled,
        ':registration_start_date' => $registrationStartDate === '' ? null : $registrationStartDate,
        ':registration_end_date' => $registrationEndDate === '' ? null : $registrationEndDate,
        ':registration_duration_fee_enabled' => $registrationDurationFeeEnabled,
        ':registration_duration_fee' => $registrationDurationFee,
        ':accompanists_enabled' => $accompanistsEnabled,
        ':accompanists_max_count' => $accompanistsMaxCount,
        ':accompanists_fee_enabled' => $accompanistsFeeEnabled,
        ':accompanists_fee' => $accompanistsFee,
        ':accompanists_details_enabled' => $accompanistsDetailsEnabled,
        ':registration_fee' => $registrationFee === '' ? '0.00' : $registrationFee,
    ];

    if ($eventId > 0) {
        $payload[':event_id'] = $eventId;
        $pdo->prepare(
            'UPDATE events SET event_title = :event_title, event_code = :event_code, event_tagline = :event_tagline, event_theme = :event_theme, event_type = :event_type, event_status = :event_status, event_description = :event_description, start_date = :start_date, end_date = :end_date, start_time = :start_time, end_time = :end_time, venue_name = :venue_name, venue_address = :venue_address, city = :city, state = :state, country = :country, registration_required = :registration_required, payment_upi_enabled = :payment_upi_enabled, payment_cash_on_event_day_enabled = :payment_cash_on_event_day_enabled, registration_start_date = :registration_start_date, registration_end_date = :registration_end_date, registration_duration_fee_enabled = :registration_duration_fee_enabled, registration_duration_fee = :registration_duration_fee, accompanists_enabled = :accompanists_enabled, accompanists_max_count = :accompanists_max_count, accompanists_fee_enabled = :accompanists_fee_enabled, accompanists_fee = :accompanists_fee, accompanists_details_enabled = :accompanists_details_enabled, registration_fee = :registration_fee WHERE event_id = :event_id'
        )->execute($payload);
        return $eventId;
    }

    $statement = $pdo->prepare(
        'INSERT INTO events (event_title, event_code, event_tagline, event_theme, event_type, event_status, event_description, start_date, end_date, start_time, end_time, venue_name, venue_address, city, state, country, registration_required, payment_upi_enabled, payment_cash_on_event_day_enabled, registration_start_date, registration_end_date, registration_duration_fee_enabled, registration_duration_fee, accompanists_enabled, accompanists_max_count, accompanists_fee_enabled, accompanists_fee, accompanists_details_enabled, registration_fee) VALUES (:event_title, :event_code, :event_tagline, :event_theme, :event_type, :event_status, :event_description, :start_date, :end_date, :start_time, :end_time, :venue_name, :venue_address, :city, :state, :country, :registration_required, :payment_upi_enabled, :payment_cash_on_event_day_enabled, :registration_start_date, :registration_end_date, :registration_duration_fee_enabled, :registration_duration_fee, :accompanists_enabled, :accompanists_max_count, :accompanists_fee_enabled, :accompanists_fee, :accompanists_details_enabled, :registration_fee)'
    );
    $statement->execute($payload);
    return (int) $pdo->lastInsertId();
}

function deleteEvent(PDO $pdo, int $eventId): void
{
    $statement = $pdo->prepare('DELETE FROM events WHERE event_id = :event_id');
    $statement->execute([':event_id' => $eventId]);
}

function toggleEventOpenClosed(PDO $pdo, int $eventId): string
{
    if ($eventId <= 0) {
        throw new InvalidArgumentException('Select a valid event.');
    }

    $statement = $pdo->prepare(
        "UPDATE events SET event_status = CASE WHEN event_status = 'Open' THEN 'Closed' ELSE 'Open' END WHERE event_id = :event_id"
    );
    $statement->execute([':event_id' => $eventId]);
    if ($statement->rowCount() !== 1) {
        throw new InvalidArgumentException('Event not found.');
    }

    $statement = $pdo->prepare('SELECT event_status FROM events WHERE event_id = :event_id LIMIT 1');
    $statement->execute([':event_id' => $eventId]);
    $status = $statement->fetchColumn();
    if (!is_string($status)) {
        throw new RuntimeException('Unable to read the updated event status.');
    }

    return $status;
}
