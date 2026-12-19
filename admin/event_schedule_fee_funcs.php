<?php

function ensureEventScheduleFeeColumns(PDO $pdo): void
{
    $check = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
    );
    $check->execute([':table_name' => 'event_schedules', ':column_name' => 'registration_fee_enabled']);
    $enabledColumnAdded = (int) $check->fetchColumn() === 0;
    if ($enabledColumnAdded) {
        $pdo->exec('ALTER TABLE event_schedules ADD COLUMN registration_fee_enabled TINYINT(1) NOT NULL DEFAULT 0');
    }

    $check->execute([':table_name' => 'event_schedules', ':column_name' => 'registration_fee']);
    if ((int) $check->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE event_schedules ADD COLUMN registration_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00');
    }

    if ($enabledColumnAdded) {
        $pdo->exec(
            'UPDATE event_schedules es
             INNER JOIN events e ON e.event_id = es.event_id
             SET es.registration_fee_enabled = 1, es.registration_fee = e.registration_fee
             WHERE e.registration_fee > 0'
        );
    }
}

function ensureEventRegistrationScheduleFeeColumns(PDO $pdo): void
{
    $columns = [
        'schedule_id' => 'INT NULL AFTER event_id',
        'registration_fee' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER schedule_id',
    ];
    $check = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
    );
    foreach ($columns as $column => $definition) {
        $check->execute([':table_name' => 'event_registrations', ':column_name' => $column]);
        if ((int) $check->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE event_registrations ADD COLUMN ' . $column . ' ' . $definition);
        }
    }
}

function ensureEventRegistrationDurationFeeColumns(PDO $pdo): void
{
    $columns = [
        'registration_duration_fee_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER registration_end_date',
        'registration_duration_fee' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER registration_duration_fee_enabled',
    ];
    $check = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
    );
    foreach ($columns as $column => $definition) {
        $check->execute([':table_name' => 'events', ':column_name' => $column]);
        if ((int) $check->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE events ADD COLUMN ' . $column . ' ' . $definition);
        }
    }
}

function normalizeScheduleRegistrationFee(mixed $value, bool $enabled): string
{
    if (!is_scalar($value)) {
        throw new InvalidArgumentException('Enter a valid registration fee amount.');
    }
    $value = trim((string) $value);
    if ($value === '') {
        if ($enabled) {
            throw new InvalidArgumentException('Enter a fee amount when fees are enabled.');
        }
        return '0.00';
    }

    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $value)) {
        throw new InvalidArgumentException('Registration fees must be a non-negative amount with up to two decimal places.');
    }

    return number_format((float) $value, 2, '.', '');
}

function getApplicableRegistrationFee(array $event, array $schedule, ?string $today = null): string
{
    if (!empty($schedule['registration_fee_enabled'])) {
        return normalizeScheduleRegistrationFee($schedule['registration_fee'] ?? '', true);
    }

    if (empty($event['registration_duration_fee_enabled'])) {
        return '0.00';
    }

    $today = $today !== null && $today !== '' ? $today : date('Y-m-d');
    $startDate = trim((string) ($event['registration_start_date'] ?? ''));
    $endDate = trim((string) ($event['registration_end_date'] ?? ''));
    if (($startDate !== '' && $today < $startDate) || ($endDate !== '' && $today > $endDate)) {
        return '0.00';
    }

    return normalizeScheduleRegistrationFee($event['registration_duration_fee'] ?? '', true);
}

function getEventScheduleFeeUpdates(PDO $pdo, int $eventId, array $scheduleIds, array $enabledFees, array $feeAmounts): array
{
    if ($eventId <= 0) {
        if ($scheduleIds === []) {
            return [];
        }
        throw new InvalidArgumentException('Select a valid event before saving schedule fees.');
    }

    $statement = $pdo->prepare('SELECT schedule_id FROM event_schedules WHERE event_id = :event_id');
    $statement->execute([':event_id' => $eventId]);
    $validScheduleIds = array_fill_keys(array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN) ?: []), true);

    $updates = [];
    foreach ($scheduleIds as $scheduleIdValue) {
        $scheduleId = filter_var($scheduleIdValue, FILTER_VALIDATE_INT);
        if ($scheduleId === false || $scheduleId <= 0 || !isset($validScheduleIds[$scheduleId])) {
            throw new InvalidArgumentException('One of the selected registration schedules is invalid.');
        }
        if (isset($updates[$scheduleId])) {
            throw new InvalidArgumentException('A registration schedule was submitted more than once.');
        }

        $enabledValue = $enabledFees[$scheduleId] ?? null;
        if ($enabledValue !== null && !is_scalar($enabledValue)) {
            throw new InvalidArgumentException('One of the schedule fee settings is invalid.');
        }
        $enabled = !empty($enabledValue) ? 1 : 0;
        $amount = normalizeScheduleRegistrationFee($feeAmounts[$scheduleId] ?? '', $enabled === 1);
        $updates[$scheduleId] = [
            'schedule_id' => $scheduleId,
            'registration_fee_enabled' => $enabled,
            'registration_fee' => $amount,
        ];
    }

    return array_values($updates);
}

function saveEventScheduleFees(PDO $pdo, int $eventId, array $scheduleIds, array $enabledFees, array $feeAmounts): void
{
    $updates = getEventScheduleFeeUpdates($pdo, $eventId, $scheduleIds, $enabledFees, $feeAmounts);
    $statement = $pdo->prepare(
        'UPDATE event_schedules
         SET registration_fee_enabled = :enabled, registration_fee = :fee
         WHERE event_id = :event_id AND schedule_id = :schedule_id'
    );
    foreach ($updates as $update) {
        $statement->execute([
            ':enabled' => $update['registration_fee_enabled'],
            ':fee' => $update['registration_fee'],
            ':event_id' => $eventId,
            ':schedule_id' => $update['schedule_id'],
        ]);
    }
}
