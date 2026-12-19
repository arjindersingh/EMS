<?php

require_once __DIR__ . '/feedback_funcs.php';

function ensureEventRegistrationDeliverySettings(PDO $pdo): void
{
    $columns = [
        'registration_whatsapp_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'registration_whatsapp_template' => 'TEXT NULL',
        'registration_link_whatsapp_template' => 'VARCHAR(255) NULL',
        'registration_link_email_template' => 'TEXT NULL',
        'registration_file_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'registration_file_path' => 'VARCHAR(500) NULL',
        'registration_file_name' => 'VARCHAR(255) NULL',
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

function getEventRegistrationDeliverySettings(PDO $pdo, int $eventId): ?array
{
    $statement = $pdo->prepare(
        'SELECT registration_whatsapp_enabled, registration_whatsapp_template, registration_link_whatsapp_template, registration_link_email_template, registration_file_enabled, registration_file_path, registration_file_name FROM events WHERE event_id = :event_id LIMIT 1'
    );
    $statement->execute([':event_id' => $eventId]);
    $settings = $statement->fetch();
    return $settings ?: null;
}

function validateEventRegistrationDeliveryInput(array $data, array $file, ?array $currentSettings): void
{
    $whatsappEnabled = !empty($data['registration_whatsapp_enabled']);
    $whatsappTemplateName = trim((string) ($data['registration_whatsapp_template'] ?? ''));
    if ($whatsappEnabled && $whatsappTemplateName === '') {
        throw new InvalidArgumentException('Enter the approved WhatsApp registration template name or turn it off.');
    }
    if (strlen($whatsappTemplateName) > 255) {
        throw new InvalidArgumentException('The WhatsApp registration template name must be 255 characters or fewer.');
    }
    $linkWhatsappTemplateValue = $data['registration_link_whatsapp_template'] ?? '';
    if (!is_scalar($linkWhatsappTemplateValue)) {
        throw new InvalidArgumentException('Enter a valid registration-link WhatsApp template name.');
    }
    $linkWhatsappTemplate = trim((string) $linkWhatsappTemplateValue);
    if (strlen($linkWhatsappTemplate) > 255) {
        throw new InvalidArgumentException('The registration-link WhatsApp template name must be 255 characters or fewer.');
    }
    $linkEmailTemplateValue = $data['registration_link_email_template'] ?? '';
    if (!is_scalar($linkEmailTemplateValue)) {
        throw new InvalidArgumentException('Enter a valid registration-link email template.');
    }
    $linkEmailTemplate = (string) $linkEmailTemplateValue;
    if (strlen($linkEmailTemplate) > 20000) {
        throw new InvalidArgumentException('The registration-link email template must be 20,000 characters or fewer.');
    }

    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    $hasNewFile = $uploadError !== UPLOAD_ERR_NO_FILE;
    if ($hasNewFile) {
        if ($uploadError !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('The PDF upload failed. Please try again.');
        }

        $temporaryPath = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            throw new InvalidArgumentException('The PDF upload is invalid. Please select the file again.');
        }
        if ($size <= 0 || $size > 10 * 1024 * 1024) {
            throw new InvalidArgumentException('The event information PDF must be smaller than 10 MB.');
        }

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
        $signature = file_get_contents($temporaryPath, false, null, 0, 5);
        if ($mimeType !== 'application/pdf' || $signature !== '%PDF-') {
            throw new InvalidArgumentException('Upload a valid PDF file.');
        }
    }

    $existingFilePath = trim((string) ($currentSettings['registration_file_path'] ?? ''));
    $hasExistingFile = $existingFilePath !== '' && is_file(__DIR__ . '/../' . $existingFilePath);
    if (!empty($data['registration_file_enabled']) && !$hasNewFile && !$hasExistingFile) {
        throw new InvalidArgumentException('Upload an event information PDF or turn off file delivery.');
    }
}

function saveEventRegistrationDeliverySettings(PDO $pdo, int $eventId, array $data, array $file = []): void
{
    if ($eventId <= 0) {
        throw new InvalidArgumentException('Select a valid event.');
    }

    $settings = getEventRegistrationDeliverySettings($pdo, $eventId);
    if ($settings === null) {
        throw new InvalidArgumentException('The selected event could not be found.');
    }

    validateEventRegistrationDeliveryInput($data, $file, $settings);
    $whatsappEnabled = !empty($data['registration_whatsapp_enabled']) ? 1 : 0;
    $whatsappTemplateName = trim((string) ($data['registration_whatsapp_template'] ?? ''));
    $linkWhatsappTemplate = array_key_exists('registration_link_whatsapp_template', $data)
        ? trim((string) $data['registration_link_whatsapp_template'])
        : trim((string) ($settings['registration_link_whatsapp_template'] ?? ''));
    $linkEmailTemplate = array_key_exists('registration_link_email_template', $data)
        ? (string) $data['registration_link_email_template']
        : (string) ($settings['registration_link_email_template'] ?? '');
    $fileEnabled = !empty($data['registration_file_enabled']) ? 1 : 0;
    $filePath = (string) ($settings['registration_file_path'] ?? '');
    $fileName = (string) ($settings['registration_file_name'] ?? '');

    $storedFilePath = '';
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError !== UPLOAD_ERR_NO_FILE) {
        $temporaryPath = (string) ($file['tmp_name'] ?? '');

        $directory = __DIR__ . '/../assets/uploads/registration-info';
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('The event information upload directory could not be created.');
        }

        $storedName = $eventId . '-' . bin2hex(random_bytes(12)) . '.pdf';
        $fileName = trim((string) preg_replace('/[^A-Za-z0-9._ -]/', '', basename((string) ($file['name'] ?? ''))));
        $fileName = substr($fileName !== '' ? $fileName : 'event-info.pdf', 0, 255);
        if (!move_uploaded_file($temporaryPath, $directory . '/' . $storedName)) {
            throw new RuntimeException('The event information PDF could not be saved.');
        }
        $filePath = 'assets/uploads/registration-info/' . $storedName;
        $storedFilePath = $directory . '/' . $storedName;
    }

    try {
        $statement = $pdo->prepare(
            'UPDATE events SET registration_whatsapp_enabled = :whatsapp_enabled, registration_whatsapp_template = :whatsapp_template, registration_link_whatsapp_template = :link_whatsapp_template, registration_link_email_template = :link_email_template, registration_file_enabled = :file_enabled, registration_file_path = :file_path, registration_file_name = :file_name WHERE event_id = :event_id'
        );
        $statement->execute([
            ':whatsapp_enabled' => $whatsappEnabled,
            ':whatsapp_template' => $whatsappTemplateName,
            ':link_whatsapp_template' => $linkWhatsappTemplate !== '' ? $linkWhatsappTemplate : null,
            ':link_email_template' => trim($linkEmailTemplate) !== '' ? $linkEmailTemplate : null,
            ':file_enabled' => $fileEnabled,
            ':file_path' => $filePath !== '' ? $filePath : null,
            ':file_name' => $fileName !== '' ? $fileName : null,
            ':event_id' => $eventId,
        ]);
    } catch (Throwable $exception) {
        if ($storedFilePath !== '' && is_file($storedFilePath)) {
            unlink($storedFilePath);
        }
        throw $exception;
    }
}

function buildEventRegistrationLinkEmailBody(array $event, array $invitation, string $link): string
{
    $registrationId = (string) (int) ($invitation['invitation_id'] ?? 0);
    $eventTitle = trim((string) ($event['event_title'] ?? 'the event'));
    $candidateName = trim((string) ($invitation['candidate_name'] ?? 'Participant')) ?: 'Participant';
    $template = trim((string) ($event['registration_link_email_template'] ?? ''));
    if ($template === '') {
        return "Dear {$candidateName},\n\nComplete your registration for {$eventTitle} using the link below.\nRegistration ID: {$registrationId}\nComplete registration: {$link}";
    }

    $body = strtr($template, [
        '{{candidate_name}}' => $candidateName,
        '{{event_title}}' => $eventTitle,
        '{{registration_id}}' => $registrationId,
        '{{registration_link}}' => $link,
    ]);
    $missingValues = [];
    if (strpos($template, '{{registration_id}}') === false) {
        $missingValues[] = 'Registration ID: ' . $registrationId;
    }
    if (strpos($template, '{{registration_link}}') === false) {
        $missingValues[] = 'Complete registration: ' . $link;
    }

    return trim($body . ($missingValues ? "\n\n" . implode("\n", $missingValues) : ''));
}

function sendEventRegistrationLinkWhatsapp(PDO $pdo, string $recipient, array $event, array $invitation, string $link): bool
{
    $registrationId = (string) (int) ($invitation['invitation_id'] ?? 0);
    $candidateName = trim((string) ($invitation['candidate_name'] ?? 'Participant')) ?: 'Participant';
    $eventTitle = trim((string) ($event['event_title'] ?? 'the event'));
    $message = "Dear {$candidateName}, complete your registration for {$eventTitle}.\nRegistration ID: {$registrationId}\nComplete registration: {$link}";
    $templateName = trim((string) ($event['registration_link_whatsapp_template'] ?? ''));
    if ($templateName === '') {
        return sendFeedbackWhatsapp($pdo, $recipient, $message);
    }

    return sendFeedbackWhatsapp($pdo, $recipient, $message, [
        'text' => $templateName,
        'params' => $registrationId . ',' . $link,
    ]);
}

function buildRegistrationInfoFileUrl(PDO $pdo, string $filePath): string
{
    $resourcePath = buildUrl($filePath);
    $baseUrl = trim((string) getSettingValue($pdo, 'portal_base_url', getenv('APP_BASE_URL') ?: ''));

    if ($baseUrl === '') {
        $forwardedProto = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]);
        $scheme = $forwardedProto !== '' ? $forwardedProto : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http');
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
        $baseUrl = $host !== '' ? $scheme . '://' . $host : '';
    }

    if ($baseUrl === '') {
        return $resourcePath;
    }

    $parts = parse_url($baseUrl);
    if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $configuredPath = rtrim((string) ($parts['path'] ?? ''), '/');
        if ($configuredPath !== '' && str_starts_with($resourcePath . '/', $configuredPath . '/')) {
            return $origin . $resourcePath;
        }
    }

    return rtrim($baseUrl, '/') . '/' . ltrim($resourcePath, '/');
}

function sendEventRegistrationNotifications(PDO $pdo, array $event, array $registration): bool
{
    $sendWhatsapp = !empty($event['registration_whatsapp_enabled']);
    $sendFile = !empty($event['registration_file_enabled']);
    if (!$sendWhatsapp && !$sendFile) {
        return true;
    }

    $recipient = trim((string) ($registration['whatsapp_number'] ?? ''));
    if ($recipient === '') {
        return false;
    }

    $whatsappText = $sendWhatsapp
        ? trim((string) ($event['registration_whatsapp_template'] ?? ''))
        : 'Event information for ' . trim((string) ($event['event_title'] ?? 'your event')) . '.';
    $options = ['text' => $whatsappText, 'htype' => '', 'url' => ''];
    if (!$sendWhatsapp) {
        $options['params'] = '';
    }

    if ($sendFile) {
        $filePath = trim((string) ($event['registration_file_path'] ?? ''));
        if ($filePath === '' || !is_file(__DIR__ . '/../' . $filePath)) {
            return false;
        }
        $options['htype'] = 'document';
        $options['url'] = buildRegistrationInfoFileUrl($pdo, $filePath);
    }

    return sendFeedbackWhatsapp($pdo, $recipient, $whatsappText, $options);
}

function buildEventRegistrationPaymentEmailBody(array $event, array $registration, string $paymentLink): string
{
    $registrationId = (string) (int) ($registration['registration_id'] ?? 0);
    $eventTitle = trim((string) ($event['event_title'] ?? 'the event'));
    $candidateName = trim((string) ($registration['name'] ?? 'Participant')) ?: 'Participant';
    $template = trim((string) ($event['registration_link_email_template'] ?? ''));
    if ($template === '') {
        return "Dear {$candidateName},\n\nYour registration for {$eventTitle} is complete. Pay the registration fee using this UPI link:\n{$paymentLink}\n\nRegistration ID: {$registrationId}";
    }

    $body = strtr($template, [
        '{{candidate_name}}' => $candidateName,
        '{{event_title}}' => $eventTitle,
        '{{registration_id}}' => $registrationId,
        '{{registration_link}}' => $paymentLink,
    ]);
    $missingValues = [];
    if (strpos($template, '{{registration_id}}') === false) {
        $missingValues[] = 'Registration ID: ' . $registrationId;
    }
    if (strpos($template, '{{registration_link}}') === false) {
        $missingValues[] = 'UPI payment link: ' . $paymentLink;
    }

    return trim($body . ($missingValues ? "\n\n" . implode("\n", $missingValues) : ''));
}

function sendEventRegistrationPaymentLinks(PDO $pdo, array $event, array $registration): array
{
    $email = trim((string) ($registration['official_email'] ?? ''));
    $emailAvailable = filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    $emailSent = !empty($registration['payment_email_sent']) || !$emailAvailable;
    $whatsappEnabled = !empty($event['registration_whatsapp_enabled']);
    $whatsappRecipient = trim((string) ($registration['whatsapp_number'] ?? ''));
    $whatsappTemplate = trim((string) ($event['registration_whatsapp_template'] ?? ''));
    $whatsappAvailable = $whatsappEnabled && $whatsappRecipient !== '' && $whatsappTemplate !== '';
    $whatsappSent = !empty($registration['payment_whatsapp_sent']);
    $errors = [];
    $paymentLink = (string) ($registration['payment_link'] ?? '');
    $registrationId = (int) ($registration['registration_id'] ?? 0);

    if (!$emailSent) {
        $emailError = '';
        $emailSent = sendFeedbackEmail(
            $pdo,
            $email,
            'UPI payment link for ' . trim((string) ($event['event_title'] ?? 'your event')),
            buildEventRegistrationPaymentEmailBody($event, $registration, $paymentLink),
            $emailError
        );
        if (!$emailSent) {
            $errors[] = $emailError !== '' ? $emailError : 'The payment email could not be sent.';
        }
    }

    if ($whatsappEnabled && !$whatsappAvailable) {
        if ($whatsappRecipient === '') {
            $errors[] = 'A WhatsApp number is not available for this registration.';
        } else {
            $errors[] = 'The event WhatsApp confirmation template is not configured.';
        }
    } elseif ($whatsappAvailable && !$whatsappSent) {
        $whatsappSent = sendFeedbackWhatsapp($pdo, $whatsappRecipient, $paymentLink, [
            'text' => $whatsappTemplate,
            'params' => $paymentLink,
            'htype' => '',
            'url' => '',
        ]);
        if (!$whatsappSent) {
            $errors[] = 'The payment link could not be sent by WhatsApp.';
        }
    }

    $whatsappSatisfied = !$whatsappEnabled || !$whatsappAvailable || $whatsappSent;
    $hasDeliveryChannel = $emailAvailable || $whatsappAvailable;
    if (!$hasDeliveryChannel) {
        $errors[] = 'No email address or enabled WhatsApp recipient is available for this payment link.';
    }
    return [
        'email_sent' => $emailSent,
        'whatsapp_sent' => $whatsappSent,
        'errors' => $errors,
        'complete' => $hasDeliveryChannel && $emailSent && $whatsappSatisfied,
        'whatsapp_available' => $whatsappAvailable,
        'registration_id' => $registrationId,
    ];
}
