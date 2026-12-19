<?php

function ensureEventPaymentMethodSettings(PDO $pdo): void
{
    $columns = [
        'payment_upi_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'payment_cash_on_event_day_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'payment_upi_id' => 'VARCHAR(255) NULL',
        'payment_qr_path' => 'VARCHAR(500) NULL',
        'payment_qr_name' => 'VARCHAR(255) NULL',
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

function getEventPaymentMethodSettings(PDO $pdo, int $eventId): ?array
{
    $statement = $pdo->prepare(
        'SELECT payment_upi_enabled, payment_cash_on_event_day_enabled, payment_upi_id, payment_qr_path, payment_qr_name
         FROM events WHERE event_id = :event_id LIMIT 1'
    );
    $statement->execute([':event_id' => $eventId]);
    $settings = $statement->fetch();
    return $settings ?: null;
}

function getEventPaymentQrUploadExtension(array $file): ?string
{
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($uploadError !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('The UPI QR upload failed. Please try again.');
    }

    $temporaryPath = (string) ($file['tmp_name'] ?? '');
    $fileSize = (int) ($file['size'] ?? 0);
    if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
        throw new InvalidArgumentException('The UPI QR upload is invalid. Select the image again.');
    }
    if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('The UPI QR image must be smaller than 5 MB.');
    }

    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extensions[$mimeType]) || getimagesize($temporaryPath) === false) {
        throw new InvalidArgumentException('Upload a valid JPG, PNG, or WebP UPI QR image.');
    }

    return $extensions[$mimeType];
}

function validateEventPaymentMethodInput(array $data, array $file, ?array $currentSettings): void
{
    $upiEnabled = !empty($data['payment_upi_enabled']);
    $upiIdValue = $data['payment_upi_id'] ?? '';
    if (!is_scalar($upiIdValue)) {
        throw new InvalidArgumentException('Enter a valid UPI ID.');
    }
    $upiId = trim((string) $upiIdValue);
    if ($upiEnabled && !preg_match('/^[A-Za-z0-9._-]{1,256}@[A-Za-z0-9.-]{2,64}$/', $upiId)) {
        throw new InvalidArgumentException('Enter a valid UPI ID, for example name@bank.');
    }

    $newUploadExtension = getEventPaymentQrUploadExtension($file);
    $storedQrPath = trim((string) ($currentSettings['payment_qr_path'] ?? ''));
    $qrDirectoryPrefix = 'assets/uploads/event-payment-qr/';
    $hasExistingQr = str_starts_with($storedQrPath, $qrDirectoryPrefix)
        && is_file(dirname(__DIR__) . '/' . $storedQrPath);
    if ($upiEnabled && $newUploadExtension === null && !$hasExistingQr) {
        throw new InvalidArgumentException('Upload a UPI QR image when UPI payment is enabled.');
    }
}

function saveEventPaymentMethodSettings(PDO $pdo, int $eventId, array $data, array $file): void
{
    if ($eventId <= 0) {
        throw new InvalidArgumentException('Save the event before configuring payment methods.');
    }
    $currentSettings = getEventPaymentMethodSettings($pdo, $eventId);
    if ($currentSettings === null) {
        throw new InvalidArgumentException('The selected event could not be found.');
    }
    validateEventPaymentMethodInput($data, $file, $currentSettings);

    $qrPath = (string) ($currentSettings['payment_qr_path'] ?? '');
    $qrName = (string) ($currentSettings['payment_qr_name'] ?? '');
    $newFilePath = '';
    $uploadExtension = getEventPaymentQrUploadExtension($file);
    if ($uploadExtension !== null) {
        $directory = dirname(__DIR__) . '/assets/uploads/event-payment-qr';
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('The UPI QR storage directory could not be created.');
        }
        $storedName = $eventId . '-' . bin2hex(random_bytes(12)) . '.' . $uploadExtension;
        $newFilePath = $directory . '/' . $storedName;
        if (!move_uploaded_file((string) $file['tmp_name'], $newFilePath)) {
            throw new RuntimeException('The UPI QR image could not be saved.');
        }
        $qrPath = 'assets/uploads/event-payment-qr/' . $storedName;
        $qrName = substr(
            trim((string) preg_replace('/[^A-Za-z0-9._ -]/', '', basename((string) ($file['name'] ?? '')))) ?: 'upi-qr.' . $uploadExtension,
            0,
            255
        );
    }

    try {
        $statement = $pdo->prepare(
            'UPDATE events SET payment_upi_id = :upi_id, payment_qr_path = :qr_path, payment_qr_name = :qr_name
             WHERE event_id = :event_id'
        );
        $statement->execute([
            ':upi_id' => trim((string) ($data['payment_upi_id'] ?? '')) ?: null,
            ':qr_path' => $qrPath !== '' ? $qrPath : null,
            ':qr_name' => $qrName !== '' ? $qrName : null,
            ':event_id' => $eventId,
        ]);
    } catch (Throwable $exception) {
        if ($newFilePath !== '' && is_file($newFilePath)) {
            unlink($newFilePath);
        }
        throw $exception;
    }

    $oldQrPath = trim((string) ($currentSettings['payment_qr_path'] ?? ''));
    if ($newFilePath !== '' && str_starts_with($oldQrPath, 'assets/uploads/event-payment-qr/')) {
        $oldFilePath = dirname(__DIR__) . '/' . $oldQrPath;
        if (is_file($oldFilePath)) {
            unlink($oldFilePath);
        }
    }
}

function buildEventUpiPaymentLink(string $upiId, string $eventTitle, string $amount, int $registrationId): string
{
    $fee = (float) $amount;
    if ($registrationId <= 0 || $fee <= 0 || $upiId === '') {
        throw new InvalidArgumentException('A valid UPI ID, fee amount, and registration are required.');
    }

    $query = http_build_query([
        'pa' => $upiId,
        'pn' => $eventTitle,
        'am' => number_format($fee, 2, '.', ''),
        'cu' => 'INR',
        'tn' => 'EMS registration ' . $registrationId,
    ], '', '&', PHP_QUERY_RFC3986);

    return 'upi://pay?' . $query;
}
