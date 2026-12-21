<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/events_funcs.php';
require_once __DIR__ . '/layout.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function requireAdminAuthentication(): void
{
    if (!($_SESSION['admin_authenticated'] ?? false)) {
        $_SESSION['admin_error'] = 'Please sign in to access the admin panel.';
        header('Location: ' . buildUrl('admin'));
        exit;
    }
}

$pdo = null;
$eventSchedules = [];
$postedScheduleFeeEnabled = [];
$postedScheduleFeeAmounts = [];
$hasPostedScheduleFees = false;
$initialScheduleEnabled = false;
$accompanistsMaxCountError = '';
$accompanistsFeeError = '';
$paymentMethodError = '';
$selectedEvent = null;
$selectedEventId = 0;
$registrationFieldSettings = getDefaultEventRegistrationFieldSettings();
$eventFormData = [
    'event_id' => '',
    'event_title' => '',
    'event_code' => '',
    'event_tagline' => '',
    'event_theme' => '',
    'event_type' => 'Other',
    'event_status' => 'Open',
    'event_description' => '',
    'start_date' => '',
    'end_date' => '',
    'start_time' => '09:00',
    'end_time' => '16:00',
    'venue_name' => '',
    'venue_address' => '',
    'city' => '',
    'state' => '',
    'country' => '',
    'registration_required' => 0,
    'registration_start_date' => '',
    'registration_end_date' => '',
    'payment_upi_enabled' => 0,
    'payment_cash_on_event_day_enabled' => 0,
    'payment_upi_id' => '',
    'payment_qr_path' => '',
    'payment_qr_name' => '',
    'accompanists_enabled' => 0,
    'accompanists_max_count' => 0,
    'accompanists_fee_enabled' => 0,
    'accompanists_fee' => '0.00',
    'accompanists_details_enabled' => 0,
    'registration_duration_fee_enabled' => 0,
    'registration_duration_fee' => '0.00',
    'registration_fee' => '0.00',
    'registration_link_whatsapp_template' => '',
    'registration_link_email_template' => '',
    'registration_whatsapp_enabled' => 0,
    'registration_whatsapp_template' => '',
    'registration_file_enabled' => 0,
    'registration_file_path' => '',
    'registration_file_name' => '',
];
$initialScheduleData = [
    'schedule_start_date' => '',
    'schedule_end_date' => '',
    'schedule_description' => '',
    'registration_fee_enabled' => 0,
    'registration_fee' => $eventFormData['registration_fee'],
];

try {
    $pdo = createDbConnection();
    ensureEventsTable($pdo);
} catch (PDOException $exception) {
    $adminError = 'Database connection failed: ' . $exception->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_event') {
        requireAdminAuthentication();
        $selectedEventId = (int) ($_POST['event_id'] ?? 0);
        $postedScheduleFeeEnabled = is_array($_POST['schedule_fee_enabled'] ?? null)
            ? $_POST['schedule_fee_enabled']
            : [];
        $postedScheduleFeeAmounts = is_array($_POST['schedule_fee'] ?? null)
            ? $_POST['schedule_fee']
            : [];
        $hasPostedScheduleFees = array_key_exists('schedule_fee_schedule_ids', $_POST);
        $postedRegistrationFieldEnabled = is_array($_POST['registration_field_enabled'] ?? null)
            ? $_POST['registration_field_enabled']
            : [];
        $postedRegistrationFieldRequired = is_array($_POST['registration_field_required'] ?? null)
            ? $_POST['registration_field_required']
            : [];

        $eventFormData = [
            'event_id' => (int) ($_POST['event_id'] ?? 0),
            'event_title' => trim((string) ($_POST['event_title'] ?? '')),
            'event_code' => trim((string) ($_POST['event_code'] ?? '')),
            'event_tagline' => trim((string) ($_POST['event_tagline'] ?? '')),
            'event_theme' => trim((string) ($_POST['event_theme'] ?? '')),
            'event_type' => trim((string) ($_POST['event_type'] ?? 'Other')),
            'event_status' => trim((string) ($_POST['event_status'] ?? 'Open')),
            'event_description' => trim((string) ($_POST['event_description'] ?? '')),
            'start_date' => trim((string) ($_POST['start_date'] ?? '')),
            'end_date' => trim((string) ($_POST['end_date'] ?? '')),
            'start_time' => trim((string) ($_POST['start_time'] ?? '')),
            'end_time' => trim((string) ($_POST['end_time'] ?? '')),
            'venue_name' => trim((string) ($_POST['venue_name'] ?? '')),
            'venue_address' => trim((string) ($_POST['venue_address'] ?? '')),
            'city' => trim((string) ($_POST['city'] ?? '')),
            'state' => trim((string) ($_POST['state'] ?? '')),
            'country' => trim((string) ($_POST['country'] ?? '')),
            'registration_required' => !empty($_POST['registration_required']) ? 1 : 0,
            'registration_start_date' => trim((string) ($_POST['registration_start_date'] ?? '')),
            'registration_end_date' => trim((string) ($_POST['registration_end_date'] ?? '')),
            'payment_upi_enabled' => !empty($_POST['payment_upi_enabled']) ? 1 : 0,
            'payment_cash_on_event_day_enabled' => !empty($_POST['payment_cash_on_event_day_enabled']) ? 1 : 0,
            'payment_upi_id' => trim((string) ($_POST['payment_upi_id'] ?? '')),
            'accompanists_enabled' => !empty($_POST['accompanists_enabled']) ? 1 : 0,
            'accompanists_max_count' => trim((string) ($_POST['accompanists_max_count'] ?? '0')),
            'accompanists_fee_enabled' => !empty($_POST['accompanists_fee_enabled']) ? 1 : 0,
            'accompanists_fee' => trim((string) ($_POST['accompanists_fee'] ?? '0.00')),
            'accompanists_details_enabled' => !empty($_POST['accompanists_details_enabled']) ? 1 : 0,
            'registration_duration_fee_enabled' => !empty($_POST['registration_duration_fee_enabled']) ? 1 : 0,
            'registration_duration_fee' => trim((string) ($_POST['registration_duration_fee'] ?? '0.00')),
            'registration_fee' => trim((string) ($_POST['registration_fee'] ?? '0.00')),
            'registration_link_whatsapp_template' => trim((string) ($_POST['registration_link_whatsapp_template'] ?? '')),
            'registration_link_email_template' => (string) ($_POST['registration_link_email_template'] ?? ''),
            'registration_whatsapp_enabled' => !empty($_POST['registration_whatsapp_enabled']) ? 1 : 0,
            'registration_whatsapp_template' => trim((string) ($_POST['registration_whatsapp_template'] ?? '')),
            'registration_file_enabled' => !empty($_POST['registration_file_enabled']) ? 1 : 0,
        ];
        $initialScheduleEnabled = !empty($_POST['initial_schedule_enabled']);
        $postedInitialSchedule = $_POST['initial_schedule'] ?? [];
        $initialScheduleData['registration_fee'] = $eventFormData['registration_fee'];
        $initialScheduleData['registration_fee_enabled'] = (float) $eventFormData['registration_fee'] > 0 ? 1 : 0;
        if (is_array($postedInitialSchedule)) {
            foreach (['schedule_start_date', 'schedule_end_date', 'schedule_description', 'registration_fee', 'registration_fee_enabled'] as $field) {
                if (is_scalar($postedInitialSchedule[$field] ?? null)) {
                    $initialScheduleData[$field] = trim((string) $postedInitialSchedule[$field]);
                }
            }
            if ($initialScheduleEnabled) {
                $initialScheduleData['registration_fee_enabled'] = !empty($postedInitialSchedule['registration_fee_enabled']) ? 1 : 0;
            }
        }

        try {
            $initialScheduleToSave = null;
            $initialScheduleToggle = $_POST['initial_schedule_enabled'] ?? null;
            if ($initialScheduleToggle !== null && (!is_scalar($initialScheduleToggle) || (string) $initialScheduleToggle !== '1')) {
                throw new InvalidArgumentException('The initial registration schedule setting is invalid.');
            }
            $initialScheduleEnabled = $initialScheduleToggle !== null;
            if ($initialScheduleEnabled) {
                if (!is_array($postedInitialSchedule)) {
                    throw new InvalidArgumentException('Enter valid initial registration schedule details.');
                }
                foreach (['schedule_start_date', 'schedule_end_date', 'schedule_description', 'registration_fee', 'registration_fee_enabled'] as $field) {
                    if (isset($postedInitialSchedule[$field]) && !is_scalar($postedInitialSchedule[$field])) {
                        throw new InvalidArgumentException('Enter valid initial registration schedule details.');
                    }
                }
                $scheduleStartDate = trim((string) ($postedInitialSchedule['schedule_start_date'] ?? ''));
                $scheduleEndDate = trim((string) ($postedInitialSchedule['schedule_end_date'] ?? ''));
                $scheduleStart = $scheduleStartDate !== ''
                    ? DateTimeImmutable::createFromFormat('!Y-m-d', $scheduleStartDate)
                    : false;
                $scheduleEnd = $scheduleEndDate !== ''
                    ? DateTimeImmutable::createFromFormat('!Y-m-d', $scheduleEndDate)
                    : false;
                if ($scheduleStart === false || $scheduleStart->format('Y-m-d') !== $scheduleStartDate) {
                    throw new InvalidArgumentException('Provide a valid start date for the initial registration schedule.');
                }
                if ($scheduleEndDate !== '' && ($scheduleEnd === false || $scheduleEnd->format('Y-m-d') !== $scheduleEndDate)) {
                    throw new InvalidArgumentException('Provide a valid end date for the initial registration schedule.');
                }
                if ($scheduleEnd !== false && $scheduleEnd < $scheduleStart) {
                    throw new InvalidArgumentException('The initial registration schedule end date cannot be before its start date.');
                }
                $initialScheduleFeeEnabled = !empty($postedInitialSchedule['registration_fee_enabled']) ? 1 : 0;
                $initialScheduleToSave = [
                    'schedule_start_date' => $scheduleStartDate,
                    'schedule_end_date' => $scheduleEndDate,
                    'schedule_description' => trim((string) ($postedInitialSchedule['schedule_description'] ?? '')),
                    'registration_fee_enabled' => $initialScheduleFeeEnabled,
                    'registration_fee' => normalizeScheduleRegistrationFee(
                        $postedInitialSchedule['registration_fee'] ?? '',
                        $initialScheduleFeeEnabled === 1
                    ),
                ];
            }

            $registrationFieldSettings = normalizeEventRegistrationFieldSettings(
                $postedRegistrationFieldEnabled,
                $postedRegistrationFieldRequired
            );
            $currentDeliverySettings = (int) $eventFormData['event_id'] > 0
                ? getEventRegistrationDeliverySettings($pdo, (int) $eventFormData['event_id'])
                : null;
            validateEventRegistrationDeliveryInput(
                $eventFormData,
                $_FILES['registration_info_file'] ?? [],
                $currentDeliverySettings
            );
            $currentPaymentSettings = (int) $eventFormData['event_id'] > 0
                ? getEventPaymentMethodSettings($pdo, (int) $eventFormData['event_id'])
                : null;
            try {
                validateEventPaymentMethodInput(
                    $eventFormData,
                    $_FILES['payment_qr'] ?? [],
                    $currentPaymentSettings
                );
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('PAYMENT_METHOD|' . $exception->getMessage());
            }
            $scheduleFeeIds = is_array($_POST['schedule_fee_schedule_ids'] ?? null)
                ? $_POST['schedule_fee_schedule_ids']
                : [];
            getEventScheduleFeeUpdates(
                $pdo,
                (int) $eventFormData['event_id'],
                $scheduleFeeIds,
                $postedScheduleFeeEnabled,
                $postedScheduleFeeAmounts
            );
            if (!empty($eventFormData['accompanists_enabled'])) {
                $maxAccompanists = filter_var($eventFormData['accompanists_max_count'], FILTER_VALIDATE_INT);
                if ($maxAccompanists === false || $maxAccompanists < 1 || $maxAccompanists > 50) {
                    throw new InvalidArgumentException('ACCOMPANISTS_MAX_COUNT|Enter a whole number from 1 to 50.');
                }
                if (!empty($eventFormData['accompanists_fee_enabled'])) {
                    try {
                        normalizeScheduleRegistrationFee($eventFormData['accompanists_fee'], true);
                    } catch (InvalidArgumentException $exception) {
                        throw new InvalidArgumentException('ACCOMPANISTS_FEE|' . $exception->getMessage());
                    }
                }
            }
            $pdo->beginTransaction();
            try {
                $savedEventId = saveEvent($pdo, $eventFormData);
                if ($initialScheduleToSave !== null) {
                    $initialScheduleToSave['event_id'] = $savedEventId;
                    $initialScheduleToSave['schedule_id'] = 0;
                    saveEventSchedule($pdo, $initialScheduleToSave);
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            saveEventPaymentMethodSettings($pdo, $savedEventId, $eventFormData, $_FILES['payment_qr'] ?? []);
            saveEventRegistrationFieldSettings($pdo, $savedEventId, $registrationFieldSettings);
            saveEventScheduleFees($pdo, $savedEventId, $scheduleFeeIds, $postedScheduleFeeEnabled, $postedScheduleFeeAmounts);
            saveEventRegistrationDeliverySettings(
                $pdo,
                $savedEventId,
                $eventFormData,
                $_FILES['registration_info_file'] ?? []
            );
            $_SESSION['admin_success'] = $eventFormData['event_id'] > 0
                ? 'Event updated successfully.'
                : ($initialScheduleToSave !== null
                    ? 'Event and initial registration schedule created successfully.'
                    : 'Event created successfully.');
            $redirectUrl = buildUrl('admin/create_event.php');
            if ((int) $eventFormData['event_id'] > 0) {
                $redirectUrl .= '?edit=' . $savedEventId;
            }
            header('Location: ' . $redirectUrl);
            exit;
        } catch (InvalidArgumentException $exception) {
            $message = $exception->getMessage();
            if (str_starts_with($message, 'ACCOMPANISTS_MAX_COUNT|')) {
                $accompanistsMaxCountError = substr($message, strlen('ACCOMPANISTS_MAX_COUNT|'));
                $adminError = $accompanistsMaxCountError;
            } elseif (str_starts_with($message, 'ACCOMPANISTS_FEE|')) {
                $accompanistsFeeError = substr($message, strlen('ACCOMPANISTS_FEE|'));
                $adminError = $accompanistsFeeError;
            } elseif (str_starts_with($message, 'PAYMENT_METHOD|')) {
                $paymentMethodError = substr($message, strlen('PAYMENT_METHOD|'));
                $adminError = $paymentMethodError;
            } else {
                $adminError = $message;
            }
        } catch (PDOException $exception) {
            $adminError = 'Unable to save event: ' . $exception->getMessage();
        } catch (RuntimeException $exception) {
            $adminError = $exception->getMessage();
        } catch (Throwable $exception) {
            $adminError = 'Unable to save event: ' . $exception->getMessage();
        }
    }
}

if (isset($_GET['edit']) && $pdo !== null) {
    $editEventId = (int) $_GET['edit'];
    $selectedEvent = getEventById($pdo, $editEventId);
    if ($selectedEvent) {
        $selectedEventId = $editEventId;
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $eventFormData = $selectedEvent;
            $registrationFieldSettings = getEventRegistrationFieldSettings($pdo, $editEventId);
        } else {
            $eventFormData['payment_qr_path'] = $selectedEvent['payment_qr_path'] ?? '';
            $eventFormData['payment_qr_name'] = $selectedEvent['payment_qr_name'] ?? '';
        }
    } else {
        $adminError = 'Event not found.';
    }
}
if ($pdo !== null) {
    if ($selectedEventId <= 0) {
        $selectedEventId = (int) ($eventFormData['event_id'] ?? 0);
    }
    if ($selectedEventId > 0) {
        $eventSchedules = getEventSchedulesByEventId($pdo, $selectedEventId);
    }
}

$eventTypeOptions = ['Conclave','Seminar','Workshop','Conference','Meeting','Competition','Other'];
$eventStatusOptions = ['Open','Suspended','Delayed','Postponed','Closed'];

ob_start();
?>
        <p class="event-editor-back"><a href="<?php echo htmlspecialchars(buildUrl('admin'), ENT_QUOTES, 'UTF-8'); ?>">Back to admin</a></p>

        <div class="event-editor-intro">
            <div>
                <span class="event-editor-eyebrow">EVENT WORKSPACE</span>
                <p>Set up the details, schedule, registration options, and fees for your event.</p>
            </div>
            <span class="event-editor-badge"><?php echo !empty($eventFormData['event_id']) ? 'EDITING EVENT' : 'NEW EVENT'; ?></span>
        </div>

        <?php if (!empty($adminError ?? '')): ?>
            <div class="alert error"><?php echo htmlspecialchars((string) $adminError, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <?php if (!empty($_SESSION['admin_success'] ?? '')): ?>
            <div class="alert success"><?php echo htmlspecialchars((string) ($_SESSION['admin_success'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
        <form method="post" enctype="multipart/form-data" class="event-form" id="eventForm">
            <input type="hidden" name="action" value="save_event">
            <input type="hidden" name="event_id" value="<?php echo htmlspecialchars((string) ($eventFormData['event_id'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">

            <div class="event-form-tabs" role="tablist" aria-label="Event details">
                <button type="button" class="event-form-tab active" id="event-basics-tab" role="tab" aria-selected="true" aria-controls="event-basics-panel" tabindex="0" data-event-tab="event-basics-panel">Basics</button>
                <button type="button" class="event-form-tab" id="event-schedule-tab" role="tab" aria-selected="false" aria-controls="event-schedule-panel" tabindex="-1" data-event-tab="event-schedule-panel">Schedule</button>
                <button type="button" class="event-form-tab" id="event-registration-tab" role="tab" aria-selected="false" aria-controls="event-registration-panel" tabindex="-1" data-event-tab="event-registration-panel">Registration</button>
                <button type="button" class="event-form-tab" id="event-user-registration-tab" role="tab" aria-selected="false" aria-controls="event-user-registration-panel" tabindex="-1" data-event-tab="event-user-registration-panel">User Registration</button>
                <button type="button" class="event-form-tab" id="event-accompanists-tab" role="tab" aria-selected="false" aria-controls="event-accompanists-panel" tabindex="-1" data-event-tab="event-accompanists-panel">Accompanist</button>
                <button type="button" class="event-form-tab" id="event-fee-tab" role="tab" aria-selected="false" aria-controls="event-fee-panel" tabindex="-1" data-event-tab="event-fee-panel">Fee</button>
            </div>

            <section class="event-form-panel" id="event-basics-panel" role="tabpanel" aria-labelledby="event-basics-tab">
                <div class="event-panel-heading">
                    <span class="event-panel-number">01</span>
                    <div><h2>Event basics</h2><p>Give your event a clear identity and description.</p></div>
                </div>
                <div class="form-grid">
                    <div class="form-group">
                        <label for="event_title">Event Title</label>
                        <input id="event_title" name="event_title" type="text" value="<?php echo htmlspecialchars((string) ($eventFormData['event_title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="event_code">Event Code</label>
                        <input id="event_code" name="event_code" type="text" value="<?php echo htmlspecialchars((string) ($eventFormData['event_code'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="event_tagline">Event Tagline</label>
                        <input id="event_tagline" name="event_tagline" type="text" value="<?php echo htmlspecialchars((string) ($eventFormData['event_tagline'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="event_theme">Event Theme</label>
                        <input id="event_theme" name="event_theme" type="text" value="<?php echo htmlspecialchars((string) ($eventFormData['event_theme'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="event_type">Event Type</label>
                        <select id="event_type" name="event_type">
                            <?php foreach ($eventTypeOptions as $option): ?>
                                <option value="<?php echo htmlspecialchars($option, ENT_QUOTES, 'UTF-8'); ?>" <?php echo (($eventFormData['event_type'] ?? 'Other') === $option) ? 'selected' : ''; ?>><?php echo htmlspecialchars($option, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="event_status">Event Status</label>
                        <select id="event_status" name="event_status" required>
                            <?php foreach ($eventStatusOptions as $option): ?>
                                <option value="<?php echo htmlspecialchars($option, ENT_QUOTES, 'UTF-8'); ?>" <?php echo (($eventFormData['event_status'] ?? 'Open') === $option) ? 'selected' : ''; ?>><?php echo htmlspecialchars($option, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group full-width">
                        <label for="event_description">Event Description</label>
                        <textarea id="event_description" name="event_description"><?php echo htmlspecialchars((string) ($eventFormData['event_description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                    </div>
                </div>
            </section>

            <section class="event-form-panel" id="event-schedule-panel" role="tabpanel" aria-labelledby="event-schedule-tab">
                <div class="event-panel-heading">
                    <span class="event-panel-number">02</span>
                    <div><h2>Schedule & venue</h2><p>Set the event dates, hours, and location.</p></div>
                </div>
                <div class="form-grid">
                    <div class="form-group">
                        <label for="start_date">Start Date</label>
                        <input id="start_date" name="start_date" type="date" value="<?php echo htmlspecialchars((string) ($eventFormData['start_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="end_date">End Date</label>
                        <input id="end_date" name="end_date" type="date" value="<?php echo htmlspecialchars((string) ($eventFormData['end_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="start_time">Start Time</label>
                        <input id="start_time" name="start_time" type="time" value="<?php echo htmlspecialchars(substr((string) ($eventFormData['start_time'] ?? '09:00'), 0, 5), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="end_time">End Time</label>
                        <input id="end_time" name="end_time" type="time" value="<?php echo htmlspecialchars(substr((string) ($eventFormData['end_time'] ?? '16:00'), 0, 5), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="venue_name">Venue Name</label>
                        <input id="venue_name" name="venue_name" type="text" value="<?php echo htmlspecialchars((string) ($eventFormData['venue_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group full-width">
                        <label for="venue_address">Venue Address</label>
                        <textarea id="venue_address" name="venue_address"><?php echo htmlspecialchars((string) ($eventFormData['venue_address'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                    </div>
                    <div class="form-group">
                        <label for="city">City</label>
                        <input id="city" name="city" type="text" value="<?php echo htmlspecialchars((string) ($eventFormData['city'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="state">State</label>
                        <input id="state" name="state" type="text" value="<?php echo htmlspecialchars((string) ($eventFormData['state'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="country">Country</label>
                        <input id="country" name="country" type="text" value="<?php echo htmlspecialchars((string) ($eventFormData['country'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>
            </section>

            <section class="event-form-panel" id="event-registration-panel" role="tabpanel" aria-labelledby="event-registration-tab">
                <div class="event-panel-heading">
                    <span class="event-panel-number">03</span>
                    <div><h2>Registration window</h2><p>Choose when participants can register and configure delivery options.</p></div>
                </div>
                <div class="form-grid">
                    <div class="form-group checkbox-group full-width">
                        <input id="registration_required" type="checkbox" name="registration_required" value="1" <?php echo !empty($eventFormData['registration_required']) ? 'checked' : ''; ?>>
                        <label for="registration_required">Registration Required</label>
                    </div>
                    <div class="form-group">
                        <label for="registration_start_date">Registration Start Date</label>
                        <input id="registration_start_date" name="registration_start_date" type="date" value="<?php echo htmlspecialchars((string) ($eventFormData['registration_start_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="registration_end_date">Registration End Date</label>
                        <input id="registration_end_date" name="registration_end_date" type="date" value="<?php echo htmlspecialchars((string) ($eventFormData['registration_end_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="registration-delivery-row full-width registration-duration-fee-row">
                        <label class="registration-delivery-toggle" for="registration_duration_fee_enabled">
                            <input id="registration_duration_fee_enabled" type="checkbox" name="registration_duration_fee_enabled" value="1" <?php echo !empty($eventFormData['registration_duration_fee_enabled']) ? 'checked' : ''; ?>>
                            <span>Apply a fee during the registration period</span>
                        </label>
                        <div class="registration-delivery-content registration-duration-fee-content">
                            <label for="registration_duration_fee">Registration Period Fee</label>
                            <input id="registration_duration_fee" name="registration_duration_fee" type="number" min="0" max="99999999.99" step="0.01" data-fee-sync-target value="<?php echo htmlspecialchars((string) ($eventFormData['registration_duration_fee'] ?? '0.00'), ENT_QUOTES, 'UTF-8'); ?>">
                            <small class="registration-delivery-help">Applies between the registration start and end dates (when set). An enabled schedule-specific fee takes precedence.</small>
                        </div>
                    </div>
                    <h3 class="full-width">First-step Registration Link Templates</h3>
                    <div class="registration-delivery-row full-width">
                        <strong class="registration-link-channel">WhatsApp registration link</strong>
                        <div class="registration-delivery-content">
                            <label for="registration_link_whatsapp_template">WhatsApp Registration Template Name</label>
                            <input id="registration_link_whatsapp_template" name="registration_link_whatsapp_template" type="text" maxlength="255" value="<?php echo htmlspecialchars((string) ($eventFormData['registration_link_whatsapp_template'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="Approved template name">
                            <small class="registration-delivery-help">Used when sending the link to complete registration. The approved provider template must accept two parameters in this order: registration ID, completion link.</small>
                        </div>
                    </div>
                    <div class="registration-delivery-row full-width">
                        <strong class="registration-link-channel">Email registration link</strong>
                        <div class="registration-delivery-content">
                            <label for="registration_link_email_template">Email Registration Template</label>
                            <textarea id="registration_link_email_template" name="registration_link_email_template" maxlength="20000" placeholder="Dear {{candidate_name}}, complete registration for {{event_title}}. ID: {{registration_id}}. Link: {{registration_link}}"><?php echo htmlspecialchars((string) ($eventFormData['registration_link_email_template'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                            <small class="registration-delivery-help">Use {{candidate_name}}, {{event_title}}, {{registration_id}}, and {{registration_link}}. Missing ID or link placeholders are appended automatically.</small>
                        </div>
                    </div>
                    <div class="registration-delivery-row full-width">
                        <label class="registration-delivery-toggle" for="registration_whatsapp_enabled">
                            <input id="registration_whatsapp_enabled" type="checkbox" name="registration_whatsapp_enabled" value="1" <?php echo !empty($eventFormData['registration_whatsapp_enabled']) ? 'checked' : ''; ?>>
                            <span>Send WhatsApp registration confirmation</span>
                        </label>
                        <div class="registration-delivery-content">
                            <label for="registration_whatsapp_template">WhatsApp Registration Confirmation Template Name</label>
                            <input id="registration_whatsapp_template" name="registration_whatsapp_template" type="text" maxlength="255" value="<?php echo htmlspecialchars((string) ($eventFormData['registration_whatsapp_template'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="Approved template name">
                            <small class="registration-delivery-help">Enter the approved template name configured with your WhatsApp provider. To send a payment link with Pay Later, this template must accept one parameter for the UPI link.</small>
                        </div>
                    </div>
                    <div class="registration-delivery-row full-width">
                        <label class="registration-delivery-toggle" for="registration_file_enabled">
                            <input id="registration_file_enabled" type="checkbox" name="registration_file_enabled" value="1" <?php echo !empty($eventFormData['registration_file_enabled']) ? 'checked' : ''; ?>>
                            <span>Send an event information PDF after registration</span>
                        </label>
                        <div class="registration-delivery-content">
                            <label for="registration_info_file">Event information PDF (max 10 MB)</label>
                            <input id="registration_info_file" name="registration_info_file" type="file" accept="application/pdf,.pdf">
                            <small class="registration-delivery-help">The public portal URL in Admin Settings must be reachable by your WhatsApp provider.
                                <?php if (!empty($eventFormData['registration_file_name'])): ?>
                                    Current file: <?php echo htmlspecialchars((string) $eventFormData['registration_file_name'], ENT_QUOTES, 'UTF-8'); ?>. Choose a new PDF to replace it.
                                <?php endif; ?>
                            </small>
                        </div>
                    </div>
                </div>
                <?php if (!empty($eventFormData['event_id'])): ?>
                    <div class="event-report-table-wrap">
                        <div class="schedule-list-heading">
                            <h3>Registration Schedules (<?php echo count($eventSchedules); ?>)</h3>
                            <a class="button-secondary" href="<?php echo htmlspecialchars(buildUrl('admin/event_schedule.php') . '?event_id=' . (int) $eventFormData['event_id'], ENT_QUOTES, 'UTF-8'); ?>">Manage Schedules</a>
                        </div>
                        <?php if ($eventSchedules): ?>
                            <table>
                                <thead>
                                    <tr>
                                        <th>Registration Period</th>
                                        <th>Description</th>
                                        <th>Fee</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($eventSchedules as $schedule): ?>
                                        <?php
                                        if (!empty($schedule['registration_fee_enabled'])) {
                                            $scheduleFeeLabel = 'Schedule fee: ₹' . number_format((float) ($schedule['registration_fee'] ?? 0), 2);
                                        } elseif (!empty($eventFormData['registration_duration_fee_enabled'])) {
                                            $scheduleFeeLabel = 'Registration period fee applies';
                                        } else {
                                            $scheduleFeeLabel = 'Free';
                                        }
                                        $editScheduleUrl = buildUrl('admin/event_schedule.php') . '?' . http_build_query([
                                            'edit' => (int) $schedule['schedule_id'],
                                            'event_id' => (int) $eventFormData['event_id'],
                                        ]);
                                        ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars((string) $schedule['schedule_start_date'], ENT_QUOTES, 'UTF-8'); ?> to <?php echo htmlspecialchars((string) ($schedule['schedule_end_date'] ?: 'Ongoing'), ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo htmlspecialchars((string) ($schedule['schedule_description'] ?? 'No description provided.'), ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo htmlspecialchars($scheduleFeeLabel, ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><a class="button-secondary" href="<?php echo htmlspecialchars($editScheduleUrl, ENT_QUOTES, 'UTF-8'); ?>">Edit Schedule</a></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php else: ?>
                            <p class="small">No registration schedules have been configured for this event.</p>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="event-report-table-wrap">
                        <h3>Initial Registration Schedule</h3>
                        <p class="small">Optionally create the first schedule now. It will be saved to the Event Registration Schedule Manager with the same dates, description, and fee settings.</p>
                        <div class="form-group checkbox-group full-width">
                            <input id="initial_schedule_enabled" type="checkbox" name="initial_schedule_enabled" value="1" <?php echo $initialScheduleEnabled ? 'checked' : ''; ?>>
                            <label for="initial_schedule_enabled">Create an initial registration schedule with this event</label>
                        </div>
                        <fieldset id="initial-schedule-fields" class="form-grid" <?php echo $initialScheduleEnabled ? '' : 'disabled'; ?>>
                            <div class="form-group">
                                <label for="initial_schedule_start_date">Schedule Start Date</label>
                                <input id="initial_schedule_start_date" name="initial_schedule[schedule_start_date]" type="date" value="<?php echo htmlspecialchars((string) $initialScheduleData['schedule_start_date'], ENT_QUOTES, 'UTF-8'); ?>" required>
                            </div>
                            <div class="form-group">
                                <label for="initial_schedule_end_date">Schedule End Date</label>
                                <input id="initial_schedule_end_date" name="initial_schedule[schedule_end_date]" type="date" value="<?php echo htmlspecialchars((string) $initialScheduleData['schedule_end_date'], ENT_QUOTES, 'UTF-8'); ?>">
                            </div>
                            <div class="form-group full-width">
                                <label for="initial_schedule_description">Schedule Description</label>
                                <textarea id="initial_schedule_description" name="initial_schedule[schedule_description]"><?php echo htmlspecialchars((string) $initialScheduleData['schedule_description'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                            </div>
                            <div class="form-group full-width">
                                <label>
                                    <input type="checkbox" name="initial_schedule[registration_fee_enabled]" value="1" data-initial-schedule-fee-toggle data-fee-toggle-touched="<?php echo $initialScheduleEnabled ? '1' : '0'; ?>" <?php echo !empty($initialScheduleData['registration_fee_enabled']) ? 'checked' : ''; ?>>
                                    Use a schedule-specific fee (overrides the registration-period fee)
                                </label>
                                <label for="initial_schedule_fee">Registration Fee</label>
                                <input id="initial_schedule_fee" name="initial_schedule[registration_fee]" type="number" min="0" max="99999999.99" step="0.01" data-fee-sync-target value="<?php echo htmlspecialchars((string) $initialScheduleData['registration_fee'], ENT_QUOTES, 'UTF-8'); ?>">
                                <small>If unchecked, the event's registration-period fee applies during its date window; otherwise, this schedule is free.</small>
                            </div>
                        </fieldset>
                    </div>
                <?php endif; ?>
            </section>

            <section class="event-form-panel" id="event-user-registration-panel" role="tabpanel" aria-labelledby="event-user-registration-tab">
                <div class="event-panel-heading">
                    <span class="event-panel-number">04</span>
                    <div><h2>Registration form fields</h2><p>Choose which participant fields appear and which enabled fields are required.</p></div>
                </div>
                <div class="event-report-table-wrap">
                    <table class="registration-field-settings-table">
                        <thead>
                            <tr>
                                <th>Registration field</th>
                                <th>
                                    <div class="registration-field-header-control">
                                        <span>Show</span>
                                        <label class="registration-field-bulk-toggle">
                                            <input id="registration-field-show-all" type="checkbox" aria-label="Show all registration fields">
                                            <span data-bulk-toggle-label>All off</span>
                                        </label>
                                    </div>
                                </th>
                                <th>
                                    <div class="registration-field-header-control">
                                        <span>Required</span>
                                        <label class="registration-field-bulk-toggle">
                                            <input id="registration-field-required-all" type="checkbox" aria-label="Make all registration fields required">
                                            <span data-bulk-toggle-label>All off</span>
                                        </label>
                                    </div>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (getEventRegistrationFieldDefinitions() as $field => $definition): ?>
                                <?php
                                $fieldEnabled = isEventRegistrationFieldEnabled($registrationFieldSettings, $field);
                                $fieldRequired = isEventRegistrationFieldRequired($registrationFieldSettings, $field);
                                ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($definition['label'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <label class="registration-field-setting-toggle">
                                            <input type="checkbox" name="registration_field_enabled[<?php echo htmlspecialchars($field, ENT_QUOTES, 'UTF-8'); ?>]" value="1" data-registration-field-enabled <?php echo $fieldEnabled ? 'checked' : ''; ?>>
                                            <span data-field-toggle-label><?php echo $fieldEnabled ? 'On' : 'Off'; ?></span>
                                        </label>
                                    </td>
                                    <td>
                                        <label class="registration-field-setting-toggle">
                                            <input type="checkbox" name="registration_field_required[<?php echo htmlspecialchars($field, ENT_QUOTES, 'UTF-8'); ?>]" value="1" data-registration-field-required <?php echo $fieldRequired ? 'checked' : ''; ?> <?php echo !$fieldEnabled ? 'disabled' : ''; ?>>
                                            <span>Required</span>
                                        </label>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="event-form-panel" id="event-accompanists-panel" role="tabpanel" aria-labelledby="event-accompanists-tab">
                <div class="event-panel-heading">
                    <span class="event-panel-number">05</span>
                    <div><h2>Accompanist options</h2><p>Allow additional attendees and decide whether to collect their details.</p></div>
                </div>
                <div class="form-grid">
                    <div class="form-group checkbox-group full-width">
                        <input id="accompanists_enabled" type="checkbox" name="accompanists_enabled" value="1" <?php echo !empty($eventFormData['accompanists_enabled']) ? 'checked' : ''; ?>>
                        <label for="accompanists_enabled">Allow accompanists with the main registration</label>
                    </div>
                </div>
                <fieldset id="accompanist-settings" class="form-grid" <?php echo empty($eventFormData['accompanists_enabled']) ? 'disabled' : ''; ?>>
                    <legend>Accompanist details</legend>
                    <div class="form-group">
                        <label for="accompanists_max_count">Maximum accompanists per main registration</label>
                        <input id="accompanists_max_count" name="accompanists_max_count" type="number" min="1" max="50" step="1" value="<?php echo htmlspecialchars((string) ($eventFormData['accompanists_max_count'] ?? 0), ENT_QUOTES, 'UTF-8'); ?>" aria-describedby="accompanists_max_count_error" aria-invalid="<?php echo $accompanistsMaxCountError === '' ? 'false' : 'true'; ?>" required>
                        <small>Set the maximum number of additional people allowed for each registration.</small>
                        <small class="event-field-error" id="accompanists_max_count_error" data-field-error <?php echo $accompanistsMaxCountError === '' ? 'hidden' : ''; ?>><?php echo htmlspecialchars($accompanistsMaxCountError, ENT_QUOTES, 'UTF-8'); ?></small>
                    </div>
                    <div class="form-group checkbox-group">
                        <input id="accompanists_fee_enabled" type="checkbox" name="accompanists_fee_enabled" value="1" <?php echo !empty($eventFormData['accompanists_fee_enabled']) ? 'checked' : ''; ?>>
                        <label for="accompanists_fee_enabled">Charge a fee for each accompanist</label>
                    </div>
                    <div class="form-group">
                        <label for="accompanists_fee">Fee per accompanist</label>
                        <input id="accompanists_fee" name="accompanists_fee" type="number" min="0" max="99999999.99" step="0.01" data-fee-sync-target aria-describedby="accompanists_fee_error" aria-invalid="<?php echo $accompanistsFeeError === '' ? 'false' : 'true'; ?>" value="<?php echo htmlspecialchars((string) ($eventFormData['accompanists_fee'] ?? '0.00'), ENT_QUOTES, 'UTF-8'); ?>">
                        <small>When enabled, this is added to the main registration fee for each accompanist.</small>
                        <small class="event-field-error" id="accompanists_fee_error" data-field-error <?php echo $accompanistsFeeError === '' ? 'hidden' : ''; ?>><?php echo htmlspecialchars($accompanistsFeeError, ENT_QUOTES, 'UTF-8'); ?></small>
                    </div>
                    <div class="form-group checkbox-group full-width">
                        <input id="accompanists_details_enabled" type="checkbox" name="accompanists_details_enabled" value="1" <?php echo !empty($eventFormData['accompanists_details_enabled']) ? 'checked' : ''; ?>>
                        <label for="accompanists_details_enabled">Collect minimum details for each accompanist</label>
                    </div>
                    <p class="small full-width">When enabled, the public form collects salutation, name, mobile, WhatsApp, and email for each accompanist. Name is required; contact details are optional.</p>
                </fieldset>
            </section>

            <section class="event-form-panel" id="event-fee-panel" role="tabpanel" aria-labelledby="event-fee-tab">
                <div class="event-panel-heading">
                    <span class="event-panel-number">06</span>
                    <div><h2>Fees & payment</h2><p>Set the event fee and choose the payment methods participants can use.</p></div>
                </div>
                <div class="form-grid">
                    <div class="form-group checkbox-group">
                        <input id="payment_upi_enabled" type="checkbox" name="payment_upi_enabled" value="1" <?php echo !empty($eventFormData['payment_upi_enabled']) ? 'checked' : ''; ?>>
                        <label for="payment_upi_enabled">UPI</label>
                    </div>
                    <div class="form-group checkbox-group">
                        <input id="payment_cash_on_event_day_enabled" type="checkbox" name="payment_cash_on_event_day_enabled" value="1" <?php echo !empty($eventFormData['payment_cash_on_event_day_enabled']) ? 'checked' : ''; ?>>
                        <label for="payment_cash_on_event_day_enabled">Cash on Event Day</label>
                    </div>
                    <div class="registration-delivery-row full-width event-payment-method-row">
                        <div class="registration-delivery-content event-payment-method-content">
                            <label for="payment_upi_id">UPI ID to receive payments</label>
                            <input id="payment_upi_id" name="payment_upi_id" type="text" maxlength="255" autocomplete="off" value="<?php echo htmlspecialchars((string) ($eventFormData['payment_upi_id'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" aria-describedby="payment_upi_id_error">
                            <small class="event-field-error" id="payment_upi_id_error" data-field-error hidden></small>
                            <label for="payment_qr">UPI QR image (JPG, PNG, or WebP; max 5 MB)</label>
                            <input id="payment_qr" name="payment_qr" type="file" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" aria-describedby="payment_qr_error" data-has-existing-qr="<?php echo !empty($eventFormData['payment_qr_path']) && is_file(__DIR__ . '/../' . $eventFormData['payment_qr_path']) ? '1' : '0'; ?>">
                            <small class="event-field-error" id="payment_qr_error" data-field-error hidden></small>
                            <small class="registration-delivery-help">
                                <?php if (!empty($eventFormData['payment_qr_name'])): ?>
                                    Current QR: <?php echo htmlspecialchars((string) $eventFormData['payment_qr_name'], ENT_QUOTES, 'UTF-8'); ?>. Upload a new image to replace it.
                                <?php else: ?>
                                    A QR image is required when UPI payments are enabled.
                                <?php endif; ?>
                            </small>
                            <img id="event-payment-qr-preview" class="event-payment-qr-preview" src="<?php echo !empty($eventFormData['payment_qr_path']) && is_file(__DIR__ . '/../' . $eventFormData['payment_qr_path']) ? htmlspecialchars(buildUrl((string) $eventFormData['payment_qr_path']), ENT_QUOTES, 'UTF-8') : ''; ?>" alt="UPI payment QR preview" <?php echo !empty($eventFormData['payment_qr_path']) && is_file(__DIR__ . '/../' . $eventFormData['payment_qr_path']) ? '' : 'hidden'; ?>>
                        </div>
                    </div>
                </div>
                <div class="form-grid">
                    <div class="form-group">
                        <label for="registration_fee">Default Fee for New Registration Schedules</label>
                        <input id="registration_fee" name="registration_fee" type="number" min="0" max="99999999.99" step="0.01" data-fee-default value="<?php echo htmlspecialchars((string) ($eventFormData['registration_fee'] ?? '0.00'), ENT_QUOTES, 'UTF-8'); ?>">
                        <small>Changing this amount also fills the other fee fields on this form; edit individual amounts afterward if needed. New schedules use this default.</small>
                    </div>
                </div>
                <h3>Registration Schedule Fees</h3>
                <?php if (!empty($eventSchedules)): ?>
                    <p class="small">A schedule-specific fee overrides the registration-period fee. When no schedule fee is enabled, the registration-period fee applies within its date window; otherwise, the schedule is free.</p>
                    <div class="schedule-fee-list">
                        <?php foreach ($eventSchedules as $schedule): ?>
                            <?php $scheduleId = (int) $schedule['schedule_id']; ?>
                            <?php
                            $postedScheduleFeeAmount = $postedScheduleFeeAmounts[$scheduleId] ?? null;
                            $displayedScheduleFeeAmount = $hasPostedScheduleFees && is_scalar($postedScheduleFeeAmount)
                                ? $postedScheduleFeeAmount
                                : ($schedule['registration_fee'] ?? '0.00');
                            ?>
                            <input type="hidden" name="schedule_fee_schedule_ids[]" value="<?php echo $scheduleId; ?>">
                            <div class="schedule-fee-row">
                                <label class="schedule-fee-toggle" for="schedule_fee_enabled_<?php echo $scheduleId; ?>">
                                    <input id="schedule_fee_enabled_<?php echo $scheduleId; ?>" type="checkbox" name="schedule_fee_enabled[<?php echo $scheduleId; ?>]" value="1" <?php echo $hasPostedScheduleFees ? (!empty($postedScheduleFeeEnabled[$scheduleId]) ? 'checked' : '') : (!empty($schedule['registration_fee_enabled']) ? 'checked' : ''); ?>>
                                    <span>
                                        <?php echo htmlspecialchars((string) $schedule['schedule_start_date'], ENT_QUOTES, 'UTF-8'); ?>
                                        to
                                        <?php echo htmlspecialchars((string) ($schedule['schedule_end_date'] ?: 'ongoing'), ENT_QUOTES, 'UTF-8'); ?>
                                        <?php if (!empty($schedule['schedule_description'])): ?>
                                            — <?php echo htmlspecialchars((string) $schedule['schedule_description'], ENT_QUOTES, 'UTF-8'); ?>
                                        <?php endif; ?>
                                    </span>
                                </label>
                                <div class="form-group">
                                    <label for="schedule_fee_<?php echo $scheduleId; ?>">Fee amount</label>
                                    <input id="schedule_fee_<?php echo $scheduleId; ?>" name="schedule_fee[<?php echo $scheduleId; ?>]" type="number" min="0" max="99999999.99" step="0.01" data-fee-sync-target value="<?php echo htmlspecialchars((string) $displayedScheduleFeeAmount, ENT_QUOTES, 'UTF-8'); ?>">
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php elseif (!empty($eventFormData['event_id'])): ?>
                    <p class="small">This event has no registration schedules yet. <a href="<?php echo htmlspecialchars(buildUrl('admin/event_schedule.php') . '?event_id=' . (int) $eventFormData['event_id'], ENT_QUOTES, 'UTF-8'); ?>">Create a schedule</a> to configure its fee.</p>
                <?php else: ?>
                    <p class="small">Save the event and create registration schedules to configure fees for each schedule.</p>
                <?php endif; ?>
            </section>

            <div class="actions">
                <button type="submit" class="primary-button">Save Event</button>
                <?php if (!empty($eventFormData['event_id'])): ?>
                    <a href="<?php echo htmlspecialchars(buildUrl('admin/create_event.php'), ENT_QUOTES, 'UTF-8'); ?>"><button type="button" class="secondary-button">Cancel Edit</button></a>
                <?php endif; ?>
            </div>
        </form>

        <script>
        (() => {
            const form = document.getElementById('eventForm');
            const tabs = Array.from(form.querySelectorAll('[data-event-tab]'));
            const panels = tabs.map((tab) => document.getElementById(tab.dataset.eventTab));
            const activateTab = (index, focusTab = false) => {
                tabs.forEach((tab, tabIndex) => {
                    const selected = tabIndex === index;
                    tab.classList.toggle('active', selected);
                    tab.setAttribute('aria-selected', String(selected));
                    tab.tabIndex = selected ? 0 : -1;
                    panels[tabIndex].hidden = !selected;
                });
                if (focusTab) tabs[index].focus();
            };

            form.noValidate = true;
            form.classList.add('event-form-tabs-enabled');
            tabs.forEach((tab, index) => {
                tab.addEventListener('click', () => activateTab(index));
                tab.addEventListener('keydown', (event) => {
                    let nextIndex = index;
                    if (event.key === 'ArrowRight') nextIndex = (index + 1) % tabs.length;
                    else if (event.key === 'ArrowLeft') nextIndex = (index - 1 + tabs.length) % tabs.length;
                    else if (event.key === 'Home') nextIndex = 0;
                    else if (event.key === 'End') nextIndex = tabs.length - 1;
                    else return;
                    event.preventDefault();
                    activateTab(nextIndex, true);
                });
            });
            activateTab(<?php echo $accompanistsMaxCountError !== '' || $accompanistsFeeError !== '' ? '4' : ($paymentMethodError !== '' ? '5' : '0'); ?>);

            const accompanistsEnabled = form.querySelector('#accompanists_enabled');
            const accompanistSettings = form.querySelector('#accompanist-settings');
            const accompanistsFeeEnabled = form.querySelector('#accompanists_fee_enabled');
            const accompanistsFee = form.querySelector('#accompanists_fee');
            const accompanistsMaxCount = form.querySelector('#accompanists_max_count');
            const accompanistsMaxCountError = form.querySelector('#accompanists_max_count_error');
            const accompanistsFeeError = form.querySelector('#accompanists_fee_error');
            const setFieldError = (input, errorElement, message) => {
                input.setCustomValidity(message);
                input.setAttribute('aria-invalid', message ? 'true' : 'false');
                errorElement.textContent = message;
                errorElement.hidden = message === '';
            };
            const validateAccompanistSettings = () => {
                if (!accompanistsEnabled.checked) {
                    setFieldError(accompanistsMaxCount, accompanistsMaxCountError, '');
                    setFieldError(accompanistsFee, accompanistsFeeError, '');
                    return;
                }

                const maxCount = Number(accompanistsMaxCount.value);
                const maxCountMessage = accompanistsMaxCount.value === ''
                    ? 'Enter the maximum number of accompanists.'
                    : (!Number.isInteger(maxCount) || maxCount < 1 || maxCount > 50
                        ? 'Enter a whole number from 1 to 50.'
                        : '');
                setFieldError(accompanistsMaxCount, accompanistsMaxCountError, maxCountMessage);

                if (!accompanistsFeeEnabled.checked) {
                    setFieldError(accompanistsFee, accompanistsFeeError, '');
                    return;
                }
                const feeMessage = accompanistsFee.value === ''
                    ? 'Enter a fee per accompanist, or turn off the fee option.'
                    : (!/^\d{1,8}(?:\.\d{1,2})?$/.test(accompanistsFee.value)
                        ? 'Enter a non-negative fee with up to two decimal places.'
                        : '');
                setFieldError(accompanistsFee, accompanistsFeeError, feeMessage);
            };
            const updateAccompanistSettings = () => {
                accompanistSettings.disabled = !accompanistsEnabled.checked;
                accompanistsMaxCount.required = accompanistsEnabled.checked;
                accompanistsFee.required = accompanistsEnabled.checked && accompanistsFeeEnabled.checked;
                validateAccompanistSettings();
            };
            accompanistsEnabled.addEventListener('change', updateAccompanistSettings);
            accompanistsFeeEnabled.addEventListener('change', updateAccompanistSettings);
            accompanistsMaxCount.addEventListener('input', validateAccompanistSettings);
            accompanistsFee.addEventListener('input', validateAccompanistSettings);
            updateAccompanistSettings();

            const enabledFields = Array.from(form.querySelectorAll('[data-registration-field-enabled]'));
            const registrationFieldRows = enabledFields.map((enabledField) => ({
                enabled: enabledField,
                required: enabledField.closest('tr').querySelector('[data-registration-field-required]'),
                enabledLabel: enabledField.closest('tr').querySelector('[data-field-toggle-label]'),
            }));
            const showAllFields = form.querySelector('#registration-field-show-all');
            const requiredAllFields = form.querySelector('#registration-field-required-all');
            const updateRegistrationFieldRow = ({ enabled, required, enabledLabel }) => {
                required.disabled = !enabled.checked;
                if (!enabled.checked) required.checked = false;
                enabledLabel.textContent = enabled.checked ? 'On' : 'Off';
            };
            const syncBulkFieldToggles = () => {
                [
                    [showAllFields, registrationFieldRows.map((row) => row.enabled)],
                    [requiredAllFields, registrationFieldRows.map((row) => row.required)],
                ].forEach(([bulkToggle, fields]) => {
                    const checkedCount = fields.filter((field) => field.checked).length;
                    bulkToggle.checked = fields.length > 0 && checkedCount === fields.length;
                    bulkToggle.indeterminate = checkedCount > 0 && checkedCount < fields.length;
                    bulkToggle.closest('label').querySelector('[data-bulk-toggle-label]').textContent =
                        bulkToggle.indeterminate ? 'Mixed' : (bulkToggle.checked ? 'All on' : 'All off');
                });
            };
            registrationFieldRows.forEach((row) => {
                row.enabled.addEventListener('change', () => {
                    updateRegistrationFieldRow(row);
                    syncBulkFieldToggles();
                });
                row.required.addEventListener('change', () => {
                    row.enabled.checked = row.required.checked;
                    updateRegistrationFieldRow(row);
                    syncBulkFieldToggles();
                });
                updateRegistrationFieldRow(row);
            });
            showAllFields.addEventListener('change', () => {
                registrationFieldRows.forEach((row) => {
                    row.enabled.checked = showAllFields.checked;
                    updateRegistrationFieldRow(row);
                });
                syncBulkFieldToggles();
            });
            requiredAllFields.addEventListener('change', () => {
                registrationFieldRows.forEach((row) => {
                    row.enabled.checked = requiredAllFields.checked;
                    row.required.checked = requiredAllFields.checked;
                    updateRegistrationFieldRow(row);
                });
                syncBulkFieldToggles();
            });
            syncBulkFieldToggles();

            const setMatchingEndDate = (startId, endId) => {
                const startDate = form.querySelector('#' + startId);
                const endDate = form.querySelector('#' + endId);
                if (!startDate || !endDate) return;
                startDate.addEventListener('change', () => {
                    if (startDate.value) endDate.value = startDate.value;
                });
            };
            setMatchingEndDate('start_date', 'end_date');
            setMatchingEndDate('registration_start_date', 'registration_end_date');
            setMatchingEndDate('initial_schedule_start_date', 'initial_schedule_end_date');

            const initialScheduleToggle = form.querySelector('#initial_schedule_enabled');
            const initialScheduleFields = form.querySelector('#initial-schedule-fields');
            const updateInitialScheduleFields = () => {
                if (!initialScheduleToggle || !initialScheduleFields) return;
                initialScheduleFields.disabled = !initialScheduleToggle.checked;
            };
            if (initialScheduleToggle && initialScheduleFields) {
                initialScheduleToggle.addEventListener('change', updateInitialScheduleFields);
                updateInitialScheduleFields();
            }

            const defaultFee = form.querySelector('[data-fee-default]');
            const feeTargets = Array.from(form.querySelectorAll('[data-fee-sync-target]'));
            const initialScheduleFeeToggle = form.querySelector('[data-initial-schedule-fee-toggle]');
            let initialScheduleFeeToggleChanged = Boolean(
                initialScheduleFeeToggle && initialScheduleFeeToggle.dataset.feeToggleTouched === '1'
            );
            const syncInitialScheduleFeeToggle = () => {
                if (!initialScheduleFeeToggle || !defaultFee || initialScheduleFeeToggleChanged) return;
                initialScheduleFeeToggle.checked = Number(defaultFee.value) > 0;
            };
            if (defaultFee) {
                defaultFee.addEventListener('input', () => {
                    if (defaultFee.value === '') return;
                    feeTargets.forEach((feeInput) => {
                        feeInput.value = defaultFee.value;
                    });
                    syncInitialScheduleFeeToggle();
                    validateAccompanistSettings();
                });
            }
            if (initialScheduleFeeToggle) {
                initialScheduleFeeToggle.addEventListener('change', () => {
                    initialScheduleFeeToggleChanged = true;
                });
                syncInitialScheduleFeeToggle();
            }

            const upiEnabled = form.querySelector('#payment_upi_enabled');
            const upiId = form.querySelector('#payment_upi_id');
            const upiIdError = form.querySelector('#payment_upi_id_error');
            const qrInput = form.querySelector('#payment_qr');
            const qrError = form.querySelector('#payment_qr_error');
            const qrPreview = form.querySelector('#event-payment-qr-preview');
            const upiIdPattern = /^[A-Za-z0-9._-]{1,256}@[A-Za-z0-9.-]{2,64}$/;
            const updateUpiRequirements = () => {
                const enabled = upiEnabled.checked;
                upiId.required = enabled;
                const upiIdMessage = !enabled
                    ? ''
                    : (upiId.value.trim() === ''
                        ? 'Enter the UPI ID that will receive event payments.'
                        : (!upiIdPattern.test(upiId.value.trim())
                            ? 'Enter a valid UPI ID, for example name@bank.'
                            : ''));
                setFieldError(upiId, upiIdError, upiIdMessage);

                const hasExistingQr = qrInput.dataset.hasExistingQr === '1';
                qrInput.required = enabled && !hasExistingQr;
                const hasNewQr = qrInput.files && qrInput.files.length > 0;
                const qrMessage = enabled && !hasExistingQr && !hasNewQr
                    ? 'Upload a UPI QR image when UPI payment is enabled.'
                    : '';
                setFieldError(qrInput, qrError, qrMessage);
            };
            upiEnabled.addEventListener('change', updateUpiRequirements);
            upiId.addEventListener('input', updateUpiRequirements);
            qrInput.addEventListener('change', () => {
                const file = qrInput.files && qrInput.files[0];
                if (file) {
                    qrPreview.src = URL.createObjectURL(file);
                    qrPreview.hidden = false;
                }
                updateUpiRequirements();
            });
            updateUpiRequirements();

            form.addEventListener('submit', (event) => {
                if (form.checkValidity()) return;
                event.preventDefault();
                const invalidField = form.querySelector(':invalid');
                const panelIndex = panels.findIndex((panel) => panel.contains(invalidField));
                if (panelIndex >= 0) activateTab(panelIndex);
                invalidField.focus();
                invalidField.reportValidity();
            });
        })();
        </script>

        <hr>
        <p><a href="<?php echo htmlspecialchars(buildUrl('admin/event_schedule.php'), ENT_QUOTES, 'UTF-8'); ?>">Manage event registration schedules from a dedicated page</a></p>

<?php
$content = ob_get_clean();

renderAdminLayout('Create Event', $content, [
    'current_path' => 'create_event',
    'page_heading' => 'Create Event',
    'body_class' => 'create-event-page',
]);
