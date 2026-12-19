<?php

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/public_layout.php';
require_once __DIR__ . '/admin/registration_admin_funcs.php';
require_once __DIR__ . '/admin/registration_delivery_funcs.php';
require_once __DIR__ . '/admin/event_schedule_fee_funcs.php';
require_once __DIR__ . '/admin/event_accompanist_funcs.php';
require_once __DIR__ . '/admin/registration_field_funcs.php';
require_once __DIR__ . '/admin/event_payment_funcs.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function ensureEventRegistrationsTable(PDO $pdo): void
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
            country VARCHAR(100),
            declaration_accepted TINYINT(1) DEFAULT 0,
            qr_code_path VARCHAR(500),
            pass_code CHAR(5) NULL,
            approval_status ENUM('pending', 'approved', 'denied') NOT NULL DEFAULT 'pending',
            reviewed_at DATETIME NULL,
            reviewed_by VARCHAR(255) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_event_id (event_id)
        )
SQL);
    ensureEventRegistrationScheduleFeeColumns($pdo);

    try {
        $pdo->exec("ALTER TABLE event_registrations ADD COLUMN qr_code_path VARCHAR(500)");
    } catch (PDOException $exception) {
        if (strpos($exception->getMessage(), 'Duplicate column name') === false && strpos($exception->getMessage(), 'already exists') === false) {
            throw $exception;
        }
    }

    try {
        $pdo->exec("ALTER TABLE event_registrations ADD COLUMN country VARCHAR(100) AFTER state");
    } catch (PDOException $exception) {
        if (strpos($exception->getMessage(), 'Duplicate column name') === false && strpos($exception->getMessage(), 'already exists') === false) {
            throw $exception;
        }
    }

    try {
        $pdo->exec("ALTER TABLE event_registrations ADD COLUMN pass_code CHAR(5) NULL AFTER qr_code_path");
    } catch (PDOException $exception) {
        if (strpos($exception->getMessage(), 'Duplicate column name') === false && strpos($exception->getMessage(), 'already exists') === false) {
            throw $exception;
        }
    }

    try {
        $pdo->exec("ALTER TABLE event_registrations ADD UNIQUE INDEX uq_event_pass_code (event_id, pass_code)");
    } catch (PDOException $exception) {
        if (strpos($exception->getMessage(), 'Duplicate key name') === false && strpos($exception->getMessage(), 'already exists') === false) {
            throw $exception;
        }
    }
}

function getActiveEvent(PDO $pdo): ?array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT e.*
        FROM events e
        WHERE e.registration_required = 1
          AND e.event_status = 'Open'
          AND (e.end_date IS NULL OR e.end_date >= CURDATE())
        ORDER BY e.start_date ASC, e.event_id ASC
        LIMIT 1
SQL);
    $statement->execute();
    $event = $statement->fetch();
    return $event ?: null;
}

function getEventScheduleForToday(PDO $pdo, int $eventId): ?array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT *, CURDATE() AS registration_fee_today
        FROM event_schedules
        WHERE event_id = :event_id
          AND schedule_start_date <= CURDATE()
          AND (schedule_end_date IS NULL OR schedule_end_date >= CURDATE())
        ORDER BY schedule_start_date ASC, schedule_id ASC
        LIMIT 1
SQL);
    $statement->execute([':event_id' => $eventId]);
    $schedule = $statement->fetch();
    return $schedule ?: null;
}

function getEventById(PDO $pdo, int $eventId): ?array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT *
        FROM events
        WHERE event_id = :event_id
          AND registration_required = 1
          AND event_status = 'Open'
          AND (end_date IS NULL OR end_date >= CURDATE())
        LIMIT 1
SQL);
    $statement->execute([':event_id' => $eventId]);
    $event = $statement->fetch();
    return $event ?: null;
}

function getRegisterableEvents(PDO $pdo): array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT *
        FROM events
        WHERE registration_required = 1
          AND event_status = 'Open'
          AND (end_date IS NULL OR end_date >= CURDATE())
        ORDER BY start_date ASC, event_title ASC
SQL);
    $statement->execute();
    return $statement->fetchAll();
}

function getOpenEventSchedules(PDO $pdo): array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT es.*, e.event_title, e.event_code, e.event_status
        FROM event_schedules es
        JOIN events e ON e.event_id = es.event_id
        WHERE e.event_status = 'Open'
          AND (es.schedule_end_date IS NULL OR es.schedule_end_date >= CURDATE())
        ORDER BY es.schedule_start_date ASC, es.schedule_end_date ASC, es.schedule_id ASC
SQL);
    $statement->execute();
    return $statement->fetchAll();
}

function saveRegistrationPhotograph(array $file, int $eventId, int $registrationId, string $registrantName): array
{
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError === UPLOAD_ERR_NO_FILE) {
        return ['name' => '', 'path' => '', 'absolute_path' => ''];
    }

    if ($uploadError !== UPLOAD_ERR_OK) {
        $uploadMessages = [
            UPLOAD_ERR_INI_SIZE => 'The photograph exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE => 'The photograph is too large.',
            UPLOAD_ERR_PARTIAL => 'The photograph was only partially uploaded. Please try again.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server upload directory is unavailable.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not save the photograph.',
            UPLOAD_ERR_EXTENSION => 'The photograph upload was stopped by a server extension.',
        ];
        throw new InvalidArgumentException($uploadMessages[$uploadError] ?? 'The photograph could not be uploaded.');
    }

    $temporaryPath = (string) ($file['tmp_name'] ?? '');
    $originalName = basename((string) ($file['name'] ?? 'photograph'));
    $fileSize = (int) ($file['size'] ?? 0);

    if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
        throw new InvalidArgumentException('The photograph upload is invalid. Please select the file again.');
    }

    if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('The photograph must be smaller than 5 MB.');
    }

    $allowedTypes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($temporaryPath);

    if (!isset($allowedTypes[$mimeType]) || getimagesize($temporaryPath) === false) {
        throw new InvalidArgumentException('Please upload a valid JPG, PNG, or WebP photograph.');
    }

    $uploadDirectory = __DIR__ . '/assets/images/Registrations';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('The photograph storage directory could not be created.');
    }

    $safeName = preg_replace('/[^A-Za-z0-9]+/', '-', trim($registrantName));
    $safeName = trim((string) $safeName, '-');
    if ($safeName === '') {
        $safeName = 'Participant';
    }

    $uniqueName = $eventId . '-' . $registrationId . '-' . $safeName . '.' . $allowedTypes[$mimeType];

    $absolutePath = $uploadDirectory . '/' . $uniqueName;
    if (!move_uploaded_file($temporaryPath, $absolutePath)) {
        throw new RuntimeException('The photograph could not be saved. Please try again.');
    }

    return [
        'name' => $uniqueName,
        'original_name' => $originalName,
        'path' => 'assets/images/Registrations/' . $uniqueName,
        'absolute_path' => $absolutePath,
    ];
}

function updateRegistrationPhotograph(PDO $pdo, int $registrationId, array $photograph): void
{
    $statement = $pdo->prepare(
        'UPDATE event_registrations
         SET photograph_name = :photograph_name, photograph_path = :photograph_path
         WHERE registration_id = :registration_id'
    );
    $statement->execute([
        ':photograph_name' => (string) ($photograph['name'] ?? ''),
        ':photograph_path' => (string) ($photograph['path'] ?? ''),
        ':registration_id' => $registrationId,
    ]);
}

function saveEventRegistration(PDO $pdo, array $data, array $fieldSettings = [], array $files = []): int
{
    $fieldSettings = $fieldSettings ?: getDefaultEventRegistrationFieldSettings();
    $data = validateEventRegistrationFieldInput($data, $files, $fieldSettings);
    $payload = [
        ':event_id' => (int) ($data['event_id'] ?? 0),
        ':schedule_id' => (int) ($data['schedule_id'] ?? 0),
        ':registration_fee' => trim((string) ($data['registration_fee'] ?? '0.00')),
        ':salutation' => trim((string) ($data['salutation'] ?? '')),
        ':name' => trim((string) ($data['name'] ?? '')),
        ':designation' => trim((string) ($data['designation'] ?? '')),
        ':teacher_post' => trim((string) ($data['teacher_post'] ?? '')),
        ':role' => trim((string) ($data['role'] ?? '')),
        ':photograph_name' => trim((string) ($data['photograph_name'] ?? '')),
        ':photograph_path' => trim((string) ($data['photograph_path'] ?? '')),
        ':institution_name' => trim((string) ($data['institution_name'] ?? '')),
        ':affiliation_number' => trim((string) ($data['affiliation_number'] ?? '')),
        ':institution_level' => trim((string) ($data['institution_level'] ?? '')),
        ':experience' => trim((string) ($data['experience'] ?? '')),
        ':mobile' => trim((string) ($data['mobile'] ?? '')),
        ':whatsapp_number' => trim((string) ($data['whatsapp_number'] ?? '')),
        ':official_email' => trim((string) ($data['official_email'] ?? '')),
        ':institution_address' => trim((string) ($data['institution_address'] ?? '')),
        ':city' => trim((string) ($data['city'] ?? '')),
        ':district' => trim((string) ($data['district'] ?? '')),
        ':state' => trim((string) ($data['state'] ?? '')),
        ':country' => trim((string) ($data['country'] ?? '')),
        ':declaration_accepted' => !empty($data['declaration_accepted']) ? 1 : 0,
    ];

    if ($payload[':event_id'] <= 0 || $payload[':schedule_id'] <= 0) {
        throw new InvalidArgumentException('Please select a valid event registration schedule.');
    }
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $payload[':registration_fee'])) {
        throw new InvalidArgumentException('The registration schedule fee is invalid.');
    }
    if ($payload[':declaration_accepted'] !== 1) {
        throw new InvalidArgumentException('Please accept the declaration before submitting.');
    }

    $statement = $pdo->prepare(<<<'SQL'
        INSERT INTO event_registrations (
            event_id, schedule_id, registration_fee, salutation, name, designation, teacher_post, role, photograph_name, photograph_path,
            institution_name, affiliation_number, institution_level, experience, mobile, whatsapp_number,
            official_email, institution_address, city, district, state, country, declaration_accepted
        ) VALUES (
            :event_id, :schedule_id, :registration_fee, :salutation, :name, :designation, :teacher_post, :role, :photograph_name, :photograph_path,
            :institution_name, :affiliation_number, :institution_level, :experience, :mobile, :whatsapp_number,
            :official_email, :institution_address, :city, :district, :state, :country, :declaration_accepted
        )
SQL);
    $statement->execute($payload);
    return (int) $pdo->lastInsertId();
}

$pdo = null;
$event = null;
$eventSchedule = null;
$applicableRegistrationFee = '0.00';
$events = [];
$selectedEventId = 0;
$errorMessage = '';
$successMessage = '';
$paymentDeliveryMessage = '';
$paymentDeliveryError = '';
$paymentOffer = null;
$registrationOptions = [];
$accompanistSubmission = ['count' => 0, 'rows' => []];
$registrationFieldSettings = getDefaultEventRegistrationFieldSettings();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedEventId = (int) ($_POST['event_id'] ?? 0);
} else {
    $selectedEventId = (int) ($_GET['event_id'] ?? 0);
}

try {
    $pdo = createDbConnection();
    ensureEventRegistrationDeliverySettings($pdo);
    ensureEventRegistrationDurationFeeColumns($pdo);
    ensureEventScheduleFeeColumns($pdo);
    ensureEventRegistrationsTable($pdo);
    ensureEventAccompanistStorage($pdo);
    ensureEventRegistrationFieldSettingsTable($pdo);
    ensureEventPaymentMethodSettings($pdo);
    ensureAdminRegistrationTables($pdo);
    $registrationOptions = getRegistrationOptions($pdo, true);
    $events = getRegisterableEvents($pdo);

    if ($selectedEventId > 0) {
        $event = getEventById($pdo, $selectedEventId);
    }

    if ($event) {
        $registrationFieldSettings = getEventRegistrationFieldSettings($pdo, (int) $event['event_id']);
        $eventSchedule = getEventScheduleForToday($pdo, (int) $event['event_id']);
        if ($eventSchedule) {
            $applicableRegistrationFee = getApplicableRegistrationFee(
                $event,
                $eventSchedule,
                (string) ($eventSchedule['registration_fee_today'] ?? '')
            );
        }
    }

    $openSchedules = getOpenEventSchedules($pdo);
} catch (PDOException $exception) {
    $errorMessage = 'Database error: ' . $exception->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['registration_action'] ?? '') === 'send_upi_payment_link') {
    try {
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('The payment-link request could not be processed because the database is unavailable.');
        }
        $paymentToken = is_scalar($_POST['payment_token'] ?? null)
            ? trim((string) $_POST['payment_token'])
            : '';
        $paymentRequests = $_SESSION['event_payment_requests'] ?? [];
        $paymentRequest = is_array($paymentRequests) ? ($paymentRequests[$paymentToken] ?? null) : null;
        if ($paymentToken === '' || !is_array($paymentRequest)
            || !hash_equals((string) ($paymentRequest['token'] ?? ''), $paymentToken)) {
            throw new InvalidArgumentException('This payment-link request is invalid or has expired.');
        }

        $eventStatement = $pdo->prepare('SELECT * FROM events WHERE event_id = :event_id LIMIT 1');
        $eventStatement->execute([':event_id' => (int) $paymentRequest['event_id']]);
        $paymentEvent = $eventStatement->fetch();
        if (!$paymentEvent) {
            throw new InvalidArgumentException('The event for this payment link could not be found.');
        }

        $deliveryResult = sendEventRegistrationPaymentLinks($pdo, $paymentEvent, $paymentRequest);
        $paymentRequest['payment_email_sent'] = $deliveryResult['email_sent'];
        $paymentRequest['payment_whatsapp_sent'] = $deliveryResult['whatsapp_sent'];
        $paymentRequests[$paymentToken] = $paymentRequest;
        $_SESSION['event_payment_requests'] = $paymentRequests;
        $paymentOffer = [
            'token' => $paymentToken,
            'payment_link' => $paymentRequest['payment_link'],
            'amount' => $paymentRequest['amount'],
            'qr_path' => $paymentRequest['qr_path'],
            'cash_enabled' => $paymentRequest['cash_enabled'],
            'email_available' => filter_var($paymentRequest['official_email'], FILTER_VALIDATE_EMAIL) !== false,
            'whatsapp_available' => $deliveryResult['whatsapp_available'],
            'email_sent' => $deliveryResult['email_sent'],
            'whatsapp_sent' => $deliveryResult['whatsapp_sent'],
            'delivery_complete' => $deliveryResult['complete'],
        ];
        $successMessage = 'Your registration is saved. The registration fee is still pending.';
        $sentChannels = [];
        if ($deliveryResult['email_sent'] && !empty($paymentRequest['official_email'])) {
            $sentChannels[] = 'email';
        }
        if ($deliveryResult['whatsapp_available'] && $deliveryResult['whatsapp_sent']) {
            $sentChannels[] = 'WhatsApp';
        }
        if ($sentChannels) {
            $paymentDeliveryMessage = 'The UPI payment link was sent by ' . implode(' and ', $sentChannels) . '.';
        }
        if ($deliveryResult['errors']) {
            $paymentDeliveryError = implode(' ', $deliveryResult['errors']);
        }
        $event = $paymentEvent;
    } catch (InvalidArgumentException | RuntimeException $exception) {
        $paymentDeliveryError = $exception->getMessage();
    } catch (PDOException $exception) {
        $paymentDeliveryError = 'The payment-link request could not be processed. Please try again.';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $savedPhotograph = ['name' => '', 'path' => '', 'absolute_path' => ''];
    try {
        if (!$event || !$eventSchedule) {
            throw new InvalidArgumentException('Registration is closed because there is no active schedule for this event.');
        }
        $accompanistSubmission = validateEventAccompanists($event, $_POST);
        $registrationData = $_POST;
        $registrationData['schedule_id'] = (int) $eventSchedule['schedule_id'];
        $registrationData['registration_fee'] = calculateRegistrationFeeWithAccompanists(
            $applicableRegistrationFee,
            $event,
            $accompanistSubmission['count']
        );
        $registrationData['photograph_name'] = '';
        $registrationData['photograph_path'] = '';
        $registrationData = validateEventRegistrationFieldInput($registrationData, $_FILES, $registrationFieldSettings);

        $pdo->beginTransaction();
        $registrationId = saveEventRegistration($pdo, $registrationData, $registrationFieldSettings, $_FILES);
        saveEventRegistrationAccompanists($pdo, $registrationId, $accompanistSubmission, $event);
        if (isEventRegistrationFieldEnabled($registrationFieldSettings, 'photograph')) {
            $savedPhotograph = saveRegistrationPhotograph(
                $_FILES['photograph'] ?? [],
                (int) ($registrationData['event_id'] ?? 0),
                $registrationId,
                (string) ($registrationData['name'] ?? '')
            );
        }
        if ($savedPhotograph['path'] !== '') {
            updateRegistrationPhotograph($pdo, $registrationId, $savedPhotograph);
        }
        $pdo->commit();

        $eventName = trim((string) ($event['event_title'] ?? 'the selected event'));
        $eventStartDate = !empty($event['start_date'])
            ? date('d M, Y', strtotime((string) $event['start_date']))
            : '';
        $eventEndDate = !empty($event['end_date'])
            ? date('d M, Y', strtotime((string) $event['end_date']))
            : '';
        $eventDates = $eventStartDate;
        if ($eventEndDate !== '' && $eventEndDate !== $eventStartDate) {
            $eventDates .= ' to ' . $eventEndDate;
        }

        $mobile = trim((string) ($registrationData['mobile'] ?? ''));
        $whatsApp = trim((string) ($registrationData['whatsapp_number'] ?? ''));
        $email = trim((string) ($registrationData['official_email'] ?? ''));

        $successMessage = 'Thanks for registering. You have registered for '
            . $eventName
            . ($eventDates !== '' ? ' from ' . $eventDates : '')
            . '. Further communication will be sent to your provided Mobile: '
            . $mobile
            . ', WhatsApp: '
            . ($whatsApp !== '' ? $whatsApp : 'Not provided')
            . ', and Email: '
            . $email
            . '. Reference ID: '
            . $registrationId
            . '.';
        if ($event) {
            try {
                if (!sendEventRegistrationNotifications($pdo, $event, array_merge($registrationData, ['registration_id' => $registrationId]))) {
                    $successMessage .= ' WhatsApp confirmation or event file delivery could not be completed; please contact the event organizer.';
                }
            } catch (RuntimeException $exception) {
                $successMessage .= ' WhatsApp confirmation or event file delivery failed: ' . $exception->getMessage();
            }
        }
        if (!empty($event['payment_upi_enabled']) && (float) ($registrationData['registration_fee'] ?? 0) > 0) {
            $paymentLink = buildEventUpiPaymentLink(
                (string) ($event['payment_upi_id'] ?? ''),
                (string) ($event['event_title'] ?? ''),
                (string) $registrationData['registration_fee'],
                $registrationId
            );
            $paymentToken = bin2hex(random_bytes(32));
            $paymentRequest = [
                'token' => $paymentToken,
                'event_id' => (int) $event['event_id'],
                'registration_id' => $registrationId,
                'name' => (string) ($registrationData['name'] ?? ''),
                'official_email' => (string) ($registrationData['official_email'] ?? ''),
                'whatsapp_number' => (string) ($registrationData['whatsapp_number'] ?? ''),
                'payment_link' => $paymentLink,
                'amount' => (string) $registrationData['registration_fee'],
                'qr_path' => (string) ($event['payment_qr_path'] ?? ''),
                'cash_enabled' => !empty($event['payment_cash_on_event_day_enabled']),
                'payment_email_sent' => false,
                'payment_whatsapp_sent' => false,
            ];
            $storedPaymentRequests = is_array($_SESSION['event_payment_requests'] ?? null)
                ? $_SESSION['event_payment_requests']
                : [];
            $_SESSION['event_payment_requests'] = array_slice(
                array_merge($storedPaymentRequests, [$paymentToken => $paymentRequest]),
                -5,
                null,
                true
            );
            $paymentOffer = [
                'token' => $paymentToken,
                'payment_link' => $paymentLink,
                'amount' => (string) $registrationData['registration_fee'],
                'qr_path' => $paymentRequest['qr_path'],
                'cash_enabled' => $paymentRequest['cash_enabled'],
                'email_available' => filter_var($paymentRequest['official_email'], FILTER_VALIDATE_EMAIL) !== false,
                'whatsapp_available' => !empty($event['registration_whatsapp_enabled'])
                    && $paymentRequest['whatsapp_number'] !== ''
                    && trim((string) ($event['registration_whatsapp_template'] ?? '')) !== '',
                'email_sent' => false,
                'whatsapp_sent' => false,
                'delivery_complete' => false,
            ];
        } elseif (!empty($event['payment_cash_on_event_day_enabled']) && (float) ($registrationData['registration_fee'] ?? 0) > 0) {
            $paymentDeliveryMessage = 'You can pay the registration fee in cash on the event day.';
        }
    } catch (PDOException $exception) {
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($savedPhotograph['absolute_path'] !== '' && is_file($savedPhotograph['absolute_path'])) {
            unlink($savedPhotograph['absolute_path']);
        }
        $errorMessage = 'Unable to save registration: ' . $exception->getMessage();
    } catch (InvalidArgumentException | RuntimeException $exception) {
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($savedPhotograph['absolute_path'] !== '' && is_file($savedPhotograph['absolute_path'])) {
            unlink($savedPhotograph['absolute_path']);
        }
        $errorMessage = $exception->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register for Event</title>
    <link rel="stylesheet"
        href="<?php echo htmlspecialchars(buildUrl('assets/css/styles.css'), ENT_QUOTES, 'UTF-8'); ?>">
</head>

<body class="public-page register-page">
    <?php renderPublicHeader('register'); ?>
    <main class="content-panel public-register-content">
        <form method="get" class="event-select-form">
            <table class="event-select-table">
                <tr>
                    <td class="event-title-column">
                        <h1>Register for Event</h1>
                    </td>

                    <td class="event-label-column">
                        <label for="event_id">
                            Choose event to register
                        </label>
                    </td>

                    <td class="event-select-column">
                        <select id="event_id" name="event_id">
                            <option value="" <?php echo $selectedEventId <= 0 ? 'selected' : ''; ?>>Select an Event</option>

                            <?php foreach ($events as $evt): ?>
                                <?php
                                $eventId = (int) ($evt['event_id'] ?? 0);

                                $eventLabel = htmlspecialchars(
                                    (string) ($evt['event_title'] ?? '') .
                                    ' (' . (string) ($evt['event_code'] ?? '') . ')',
                                    ENT_QUOTES,
                                    'UTF-8'
                                );
                                ?>

                                <option value="<?php echo $eventId; ?>" <?php echo ((int) $selectedEventId === $eventId)
                                       ? 'selected'
                                       : ''; ?>>
                                    <?php echo $eventLabel; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
            </table>
        </form>

        <?php if ($errorMessage !== ''): ?>
            <div class="alert error"><?php echo htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
        <?php if ($successMessage !== ''): ?>
            <div class="alert success"><?php echo htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
        <?php if ($paymentDeliveryMessage !== ''): ?>
            <div class="alert success"><?php echo htmlspecialchars($paymentDeliveryMessage, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
        <?php if ($paymentDeliveryError !== ''): ?>
            <div class="alert error"><?php echo htmlspecialchars($paymentDeliveryError, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
        <?php if ($paymentOffer): ?>
            <?php
            $paymentQrPath = trim((string) ($paymentOffer['qr_path'] ?? ''));
            $paymentQrExists = $paymentQrPath !== '' && is_file(__DIR__ . '/' . $paymentQrPath);
            ?>
            <section class="event-payment-panel">
                <h2>Would you like to pay the registration fee now?</h2>
                <p>Amount due: <strong>₹<?php echo htmlspecialchars(number_format((float) $paymentOffer['amount'], 2), ENT_QUOTES, 'UTF-8'); ?></strong></p>
                <div class="event-payment-actions">
                    <a class="button-primary" href="<?php echo htmlspecialchars((string) $paymentOffer['payment_link'], ENT_QUOTES, 'UTF-8'); ?>">Yes, pay now with UPI</a>
                    <?php if (empty($paymentOffer['delivery_complete'])): ?>
                        <form method="post" class="event-payment-later-form">
                            <input type="hidden" name="event_id" value="<?php echo (int) ($event['event_id'] ?? 0); ?>">
                            <input type="hidden" name="registration_action" value="send_upi_payment_link">
                            <input type="hidden" name="payment_token" value="<?php echo htmlspecialchars((string) $paymentOffer['token'], ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="button-secondary">No, send me the payment link</button>
                        </form>
                    <?php endif; ?>
                </div>
                <p class="small">
                    Use the button to open a UPI app on this phone, or scan the QR code using another device.
                    <?php if (!empty($paymentOffer['email_available'])): ?>
                        The payment link can be sent by email<?php echo !empty($paymentOffer['whatsapp_available']) ? ' and WhatsApp' : ''; ?> if you choose to pay later.
                    <?php elseif (!empty($paymentOffer['whatsapp_available'])): ?>
                        The payment link will be sent by WhatsApp if you choose to pay later.
                    <?php endif; ?>
                    <?php if (!empty($paymentOffer['cash_enabled'])): ?>
                        Cash payment on the event day is also available.
                    <?php endif; ?>
                </p>
                <?php if ($paymentQrExists): ?>
                    <figure class="event-payment-qr">
                        <img src="<?php echo htmlspecialchars(buildUrl($paymentQrPath), ENT_QUOTES, 'UTF-8'); ?>" alt="UPI payment QR code">
                        <figcaption>Scan to pay the amount shown above.</figcaption>
                    </figure>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if (!$event): ?>
            <div class="schedule-note event-selection-prompt">
                Select an Event from the dropdown to view its details and registration form.
            </div>
        <?php else: ?>
            <div class="event-box">

                <div class="detail-cards">
                    <?php
                    $escape = static function ($value): string {
                        return htmlspecialchars(
                            (string) ($value ?? ''),
                            ENT_QUOTES,
                            'UTF-8'
                        );
                    };

                    $eventStatus = (string) ($event['event_status'] ?? 'Open');

                    $statusClass = strtolower(
                        preg_replace('/[^a-zA-Z0-9]+/', '-', $eventStatus)
                    );

                    $startDate = $escape($event['start_date'] ?? '');
                    $endDate = $escape($event['end_date'] ?? '');

                    $eventDate = $startDate;

                    if ($endDate !== '') {
                        $eventDate .= ' to ' . $endDate;
                    }
                    ?>

                    <div class="event-detail-table-wrapper">
                        <table class="event-detail-table">
                            <tr>
                                <th colspan=4>Event Details
                                    (<strong>Registration Window:</strong>
                                    <?php if (!empty($eventSchedule)): ?>
                                        <?php echo htmlspecialchars(date('d M, y', strtotime($eventSchedule['schedule_start_date'])), ENT_QUOTES, 'UTF-8'); ?>
                                        to
                                        <?php echo htmlspecialchars(!empty($eventSchedule['schedule_end_date']) ? date('d M, y', strtotime($eventSchedule['schedule_end_date'])) : 'ongoing', ENT_QUOTES, 'UTF-8'); ?>
                                    <?php else: ?>
                                        Closed
                                    <?php endif; ?>)
                                </th>
                            </tr>
                            <tr class="field-heading">
                                <th>Title</th>
                                <th>Theme</th>
                                <th>Type</th>
                                <th>Status</th>
                            </tr>

                            <tr>
                                <td>
                                    <?php echo $escape($event['event_title'] ?? ''); ?>

                                </td>

                                <td>
                                    <?php echo $escape($event['event_theme'] ?? ''); ?>
                                </td>

                                <td>
                                    <?php echo $escape($event['event_type'] ?? ''); ?>
                                </td>

                                <td>
                                    <span class="event-status event-status-<?php echo $statusClass; ?>">
                                        <?php echo $escape($eventStatus); ?>
                                    </span>
                                </td>
                            </tr>

                            <tr class="field-heading">
                                <th colspan="2">Date(s)</th>
                                <th colspan="2">Venue</th>
                            </tr>

                            <tr>
                                <td colspan="2">
                                    <?php echo $eventDate; ?>
                                </td>

                                <td colspan="2">
                                    <?php echo $escape($event['venue_name'] ?? ''); ?>
                                </td>
                            </tr>
                            <?php if (!empty($eventSchedule)): ?>
                                <tr class="field-heading">
                                    <th colspan="4">Registration Fee</th>
                                </tr>
                                <tr>
                                    <td colspan="4">
                                        <?php echo (float) $applicableRegistrationFee > 0
                                            ? '₹' . htmlspecialchars(number_format((float) $applicableRegistrationFee, 2), ENT_QUOTES, 'UTF-8')
                                            : 'Free'; ?>
                                    </td>
                                </tr>
                            <?php endif; ?>

                        </table>
                    </div>
                </div>
                <div class="detail-card">
                    <h3>Description</h3>
                    <p><?php echo htmlspecialchars((string) ($event['event_description'] ?? 'No description available.'), ENT_QUOTES, 'UTF-8'); ?>
                    </p>
                </div>
                <?php if (empty($eventSchedule)): ?>
                    <div class="schedule-note">Registration is currently closed for this event because there is no active registration schedule today.</div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($event && !empty($eventSchedule) && $successMessage === ''
            && ($_POST['registration_action'] ?? '') !== 'send_upi_payment_link'): ?>
            <form method="post" enctype="multipart/form-data" class="registration-form">
                <input type="hidden" name="event_id" value="<?php echo (int) $event['event_id']; ?>">
                <input type="hidden" name="schedule_id" value="<?php echo (int) $eventSchedule['schedule_id']; ?>">

                <?php renderEventRegistrationFields($registrationOptions, $registrationFieldSettings, $_POST); ?>

                <?php renderEventAccompanistFields($event, $registrationOptions, $_POST, $applicableRegistrationFee); ?>

                <label class="declaration-field">
                    <input type="checkbox" name="declaration_accepted" value="1" required>
                    I accept the declaration.
                </label>

                <p class="small">The form stores the submitted registration details in the database and records
                    created/updated timestamps.</p>
                <button type="submit">Submit Registration</button>
            </form>
            <dialog id="photo_camera_dialog" class="photo-camera-dialog">
                <div class="photo-camera-content">
                    <h2>Take Photograph</h2>
                    <video id="photo_camera_video" autoplay playsinline muted></video>
                    <canvas id="photo_camera_canvas" hidden></canvas>
                    <p id="photo_camera_message" class="small">Position your face inside the camera view.</p>
                    <div class="photo-camera-actions">
                        <button type="button" id="capture_photo">Capture</button>
                        <button type="button" id="close_photo_camera" class="button-secondary">Cancel</button>
                    </div>
                </div>
            </dialog>
        <?php endif; ?>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var eventSelect = document.getElementById('event_id');
                var main = document.querySelector('.public-register-content');
                if (!eventSelect || !main || eventSelect.dataset.ajaxBound === '1') return;
                eventSelect.dataset.ajaxBound = '1';

                eventSelect.addEventListener('change', async function () {
                    var eventId = eventSelect.value;
                    if (!eventId) return;
                    eventSelect.disabled = true;
                    main.classList.add('event-ajax-loading');
                    try {
                        var response = await fetch(<?php echo json_encode(buildUrl('register.php')); ?> + '?event_id=' + encodeURIComponent(eventId) + '&ajax_view=1', {
                            headers: { 'X-Requested-With': 'XMLHttpRequest' }
                        });
                        if (!response.ok) throw new Error('Unable to load event details.');
                        var html = await response.text();
                        var parsed = new DOMParser().parseFromString(html, 'text/html');
                        var incomingMain = parsed.querySelector('.public-register-content');
                        var incomingEventBox = incomingMain && incomingMain.querySelector('.event-box');
                        var currentEventBox = main.querySelector('.event-box');
                        var selectionPrompt = main.querySelector('.event-selection-prompt');
                        if (incomingEventBox && currentEventBox) {
                            currentEventBox.replaceWith(incomingEventBox);
                        } else if (incomingEventBox) {
                            (selectionPrompt || main.querySelector(':scope > script')).before(incomingEventBox);
                        }
                        selectionPrompt?.remove();

                        main.querySelectorAll(':scope > .schedule-note, :scope > .schedule-list').forEach(function (element) { element.remove(); });
                        var currentForm = main.querySelector('.registration-form');
                        var incomingForm = incomingMain && incomingMain.querySelector('.registration-form');
                        var incomingDialog = incomingMain && incomingMain.querySelector('#photo_camera_dialog');
                        var insertedForm = false;
                        if (!incomingForm) {
                            currentForm?.remove();
                            main.querySelector('#photo_camera_dialog')?.remove();
                            currentForm = null;
                        } else if (!currentForm) {
                            var insertionPoint = main.querySelector(':scope > script');
                            main.insertBefore(incomingForm, insertionPoint);
                            currentForm = incomingForm;
                            insertedForm = true;
                            if (incomingDialog) main.insertBefore(incomingDialog, insertionPoint);
                        } else {
                            currentForm.replaceWith(incomingForm);
                            currentForm = incomingForm;
                            main.querySelector('#photo_camera_dialog')?.remove();
                            if (incomingDialog) currentForm.after(incomingDialog);
                            insertedForm = true;
                        }
                        var currentEventInput = currentForm && currentForm.querySelector('input[name="event_id"]');
                        if (currentEventInput) currentEventInput.value = eventId;
                        var pageScript = main.querySelector(':scope > script');

                        incomingMain?.querySelectorAll(':scope > .schedule-note, :scope > .schedule-list').forEach(function (element) {
                            main.insertBefore(element, currentForm || pageScript);
                        });
                        history.replaceState(null, '', <?php echo json_encode(buildUrl('register.php')); ?> + '?event_id=' + encodeURIComponent(eventId));
                        if (insertedForm) document.dispatchEvent(new Event('DOMContentLoaded'));
                    } catch (error) {
                        var alert = document.createElement('div');
                        alert.className = 'alert error';
                        alert.textContent = error.message || 'Unable to load event details.';
                        currentEventBox?.before(alert);
                    } finally {
                        eventSelect.disabled = false;
                        main.classList.remove('event-ajax-loading');
                    }
                });
            });

            document.addEventListener('DOMContentLoaded', function () {
                document.querySelectorAll('[data-accompanist-fields]').forEach(function (container) {
                    if (container.dataset.initialized === '1') return;
                    container.dataset.initialized = '1';
                    var countSelect = container.querySelector('#accompanist_count');
                    var detailRows = Array.from(container.querySelectorAll('[data-accompanist-detail]'));
                    var total = container.querySelector('[data-accompanist-total]');
                    if (!countSelect) return;

                    function updateAccompanists() {
                        var count = Number(countSelect.value) || 0;
                        detailRows.forEach(function (row, index) {
                            var active = index < count;
                            row.hidden = !active;
                            row.disabled = !active;
                        });
                        if (total) {
                            var baseFee = Number(container.dataset.registrationFee) || 0;
                            var fee = Number(container.dataset.fee) || 0;
                            total.textContent = 'Total registration fee: ₹' + (baseFee + count * fee).toFixed(2);
                        }
                    }

                    countSelect.addEventListener('change', updateAccompanists);
                    updateAccompanists();
                });
            });

            document.addEventListener('DOMContentLoaded', function () {
                var searchInput = document.getElementById('event_search');
                var eventIdInput = document.getElementById('event_id');
                var results = Array.from(document.querySelectorAll('.event-result-item'));
                if (!searchInput || !eventIdInput || results.length === 0) return;

                function updateSelected() {
                    results.forEach(function (item) {
                        item.classList.toggle('selected', item.dataset.eventId === eventIdInput.value);
                    });
                }

                function filterResults() {
                    var term = searchInput.value.toLowerCase().trim();
                    var firstVisible = null;
                    results.forEach(function (item) {
                        var label = item.dataset.eventLabel.toLowerCase();
                        var visible = term === '' || label.includes(term);
                        item.style.display = visible ? 'block' : 'none';
                        if (visible && !firstVisible) {
                            firstVisible = item;
                        }
                    });
                    if (firstVisible && !document.querySelector('.event-result-item.selected')) {
                        firstVisible.classList.add('selected');
                    }
                }

                results.forEach(function (item) {
                    item.addEventListener('click', function () {
                        eventIdInput.value = this.dataset.eventId;
                        this.form.submit();
                    });
                });

                searchInput.addEventListener('input', function () {
                    filterResults();
                });

                updateSelected();
            });

            document.addEventListener('DOMContentLoaded', function () {
                var photograph = document.getElementById('photograph');
                var openButton = document.getElementById('open_photo_camera');
                var dialog = document.getElementById('photo_camera_dialog');
                var video = document.getElementById('photo_camera_video');
                var canvas = document.getElementById('photo_camera_canvas');
                var captureButton = document.getElementById('capture_photo');
                var closeButton = document.getElementById('close_photo_camera');
                var message = document.getElementById('photo_camera_message');
                var preview = document.getElementById('photograph_preview');
                var cameraStream = null;

                if (!photograph || !openButton || !dialog) return;

                function stopCamera() {
                    if (cameraStream) cameraStream.getTracks().forEach(function (track) { track.stop(); });
                    cameraStream = null;
                    video.srcObject = null;
                }

                function showPreview(file) {
                    if (!file) return;
                    preview.src = URL.createObjectURL(file);
                    preview.hidden = false;
                }

                photograph.addEventListener('change', function () {
                    showPreview(photograph.files && photograph.files[0]);
                });

                openButton.addEventListener('click', async function () {
                    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                        photograph.setAttribute('capture', 'user');
                        photograph.click();
                        return;
                    }
                    try {
                        cameraStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user' }, audio: false });
                        video.srcObject = cameraStream;
                        message.textContent = 'Position your face inside the camera view.';
                        dialog.showModal();
                    } catch (error) {
                        message.textContent = 'Camera access was unavailable. Please select a photograph instead.';
                        photograph.setAttribute('capture', 'user');
                        photograph.click();
                    }
                });

                captureButton.addEventListener('click', function () {
                    if (!video.videoWidth || !video.videoHeight) return;
                    var maxWidth = 1200;
                    var scale = Math.min(1, maxWidth / video.videoWidth);
                    canvas.width = Math.round(video.videoWidth * scale);
                    canvas.height = Math.round(video.videoHeight * scale);
                    canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
                    canvas.toBlob(function (blob) {
                        if (!blob) return;
                        var file = new File([blob], 'camera-photograph.jpg', { type: 'image/jpeg', lastModified: Date.now() });
                        var transfer = new DataTransfer();
                        transfer.items.add(file);
                        photograph.files = transfer.files;
                        showPreview(file);
                        stopCamera();
                        dialog.close();
                    }, 'image/jpeg', 0.9);
                });

                closeButton.addEventListener('click', function () {
                    stopCamera();
                    dialog.close();
                });
                dialog.addEventListener('close', stopCamera);
                dialog.addEventListener('cancel', stopCamera);
            });
        </script>
    </main>
    <?php renderPublicFooter(); ?>
</body>

</html>
