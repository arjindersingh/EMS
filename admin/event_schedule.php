<?php

require_once __DIR__ . '/event_schedule_funcs.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/layout.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!($_SESSION['admin_authenticated'] ?? false)) {
    header('Location: ' . buildUrl('admin'));
    exit;
}
if (empty($_SESSION['admin_event_schedule_csrf'])) {
    $_SESSION['admin_event_schedule_csrf'] = bin2hex(random_bytes(24));
}

function requireAdminAuthentication(): void
{
    if (!($_SESSION['admin_authenticated'] ?? false)) {
        $_SESSION['admin_error'] = 'Please sign in to access the admin panel.';
        header('Location: ' . buildUrl('admin'));
        exit;
    }
}

function formatScheduleDate(?string $date): string
{
    $date = trim((string) $date);
    if ($date === '') {
        return 'Open ended';
    }

    $parsedDate = DateTimeImmutable::createFromFormat('Y-m-d', $date);
    return $parsedDate ? $parsedDate->format('d, M, y') : $date;
}

$pdo = null;
$adminError = '';
$eventSchedules = [];
$events = [];
$selectedEventId = 0;
$selectedScheduleId = 0;
$formData = [
    'schedule_id' => '',
    'event_id' => '',
    'schedule_start_date' => '',
    'schedule_end_date' => '',
    'schedule_description' => '',
    'registration_fee_enabled' => 0,
    'registration_fee' => '0.00',
];
$selectedEventId = (int) ($_GET['event_id'] ?? 0);
$formData['event_id'] = $selectedEventId;

try {
    $pdo = createDbConnection();
    ensureEventsTable($pdo);
    $events = getOpenEvents($pdo);
    if ($selectedEventId > 0) {
        $eventSchedules = getEventSchedulesForEvent($pdo, $selectedEventId);
        $selectedEvent = getEventById($pdo, $selectedEventId);
        if ($selectedEvent) {
            $defaultFee = trim((string) ($selectedEvent['registration_fee'] ?? '0.00'));
            $formData['registration_fee'] = $defaultFee === '' ? '0.00' : $defaultFee;
            $formData['registration_fee_enabled'] = (float) $formData['registration_fee'] > 0 ? 1 : 0;
        }
    }
} catch (PDOException $exception) {
    $adminError = 'Database connection failed: ' . $exception->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_registration_delivery_settings') {
        requireAdminAuthentication();
        if (!hash_equals($_SESSION['admin_event_schedule_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
            http_response_code(403);
            exit('Invalid request token.');
        }
        $selectedEventId = (int) ($_POST['event_id'] ?? 0);
        try {
            saveEventRegistrationDeliverySettings(
                $pdo,
                $selectedEventId,
                $_POST,
                $_FILES['registration_info_file'] ?? []
            );
            $_SESSION['admin_success'] = 'Registration delivery settings saved successfully.';
            header('Location: ' . buildUrl('admin/event_schedule.php') . '?event_id=' . $selectedEventId);
            exit;
        } catch (InvalidArgumentException $exception) {
            $adminError = $exception->getMessage();
        } catch (PDOException $exception) {
            $adminError = 'Unable to save registration delivery settings: ' . $exception->getMessage();
        } catch (RuntimeException $exception) {
            $adminError = $exception->getMessage();
        }
    } elseif ($action === 'save_schedule') {
        requireAdminAuthentication();
        $selectedEventId = (int) ($_POST['event_id'] ?? 0);
        $selectedScheduleId = (int) ($_POST['schedule_id'] ?? 0);

        $formData = [
            'schedule_id' => $selectedScheduleId,
            'event_id' => $selectedEventId,
            'schedule_start_date' => trim((string) ($_POST['schedule_start_date'] ?? '')),
            'schedule_end_date' => trim((string) ($_POST['schedule_end_date'] ?? '')),
            'schedule_description' => trim((string) ($_POST['schedule_description'] ?? '')),
            'registration_fee_enabled' => isset($_POST['registration_fee_enabled']) && is_scalar($_POST['registration_fee_enabled']) && (string) $_POST['registration_fee_enabled'] === '1' ? 1 : 0,
            'registration_fee' => is_scalar($_POST['registration_fee'] ?? null) ? trim((string) $_POST['registration_fee']) : '',
        ];

        try {
            saveEventSchedule($pdo, $formData);
            $_SESSION['admin_success'] = $selectedScheduleId > 0 ? 'Schedule updated successfully.' : 'Schedule created successfully.';
            header('Location: ' . buildUrl('admin/event_schedule.php') . '?event_id=' . $selectedEventId);
            exit;
        } catch (InvalidArgumentException $exception) {
            $adminError = $exception->getMessage();
        } catch (PDOException $exception) {
            $adminError = 'Unable to save schedule: ' . $exception->getMessage();
        }
    } elseif ($action === 'delete_schedule') {
        requireAdminAuthentication();
        $scheduleId = (int) ($_POST['schedule_id'] ?? 0);
        if ($scheduleId > 0 && $pdo !== null) {
            try {
                deleteEventSchedule($pdo, $scheduleId);
                $_SESSION['admin_success'] = 'Schedule deleted successfully.';
                $returnEventId = (int) ($_POST['event_id'] ?? 0);
                header('Location: ' . buildUrl('admin/event_schedule.php') . ($returnEventId > 0 ? '?event_id=' . $returnEventId : ''));
                exit;
            } catch (PDOException $exception) {
                $adminError = 'Unable to delete schedule: ' . $exception->getMessage();
            }
        }
    }
}

if (isset($_GET['edit']) && $pdo !== null) {
    $scheduleId = (int) $_GET['edit'];
    $schedule = getEventScheduleById($pdo, $scheduleId);
    if ($schedule) {
        $selectedScheduleId = (int) $schedule['schedule_id'];
        $selectedEventId = (int) $schedule['event_id'];
        $formData = [
            'schedule_id' => $selectedScheduleId,
            'event_id' => $selectedEventId,
            'schedule_start_date' => $schedule['schedule_start_date'] ?? '',
            'schedule_end_date' => $schedule['schedule_end_date'] ?? '',
            'schedule_description' => $schedule['schedule_description'] ?? '',
            'registration_fee_enabled' => (int) ($schedule['registration_fee_enabled'] ?? 0),
            'registration_fee' => $schedule['registration_fee'] ?? '0.00',
        ];
    } else {
        $adminError = 'Schedule not found.';
    }
}

if ($selectedEventId > 0 && $pdo !== null) {
    $eventSchedules = getEventSchedulesForEvent($pdo, $selectedEventId);
}
$deliverySettings = $selectedEventId > 0 && $pdo !== null
    ? getEventRegistrationDeliverySettings($pdo, $selectedEventId)
    : null;
ob_start();
?>

    <?php if (!empty($adminError)): ?><div class="alert error"><?php echo htmlspecialchars($adminError, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <?php if (!empty($_SESSION['admin_success'])): ?><div class="alert success"><?php echo htmlspecialchars((string) $_SESSION['admin_success'], ENT_QUOTES, 'UTF-8'); ?></div><?php unset($_SESSION['admin_success']); endif; ?>

    <form method="post" class="schedule-form schedule-form-two-column">
        <input type="hidden" name="action" value="save_schedule">
        <input type="hidden" name="schedule_id" value="<?php echo htmlspecialchars((string) ($formData['schedule_id'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">

        <div class="form-grid schedule-creation-grid">
        <div class="form-field schedule-event-field">
            <label for="event_id">Select Event</label>
            <select id="event_id" name="event_id" required onchange="if (this.value) window.location.href='<?php echo htmlspecialchars(buildUrl('admin/event_schedule.php'), ENT_QUOTES, 'UTF-8'); ?>?event_id=' + encodeURIComponent(this.value)">
                <option value="">Choose an event</option>
                <?php foreach ($events as $event): ?>
                    <option value="<?php echo (int) $event['event_id']; ?>" <?php echo ((int) ($formData['event_id'] ?? 0) === (int) $event['event_id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) ($event['event_title'] ?? '') . ' — ' . ($event['event_status'] ?? 'Open'), ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-field">
            <label for="schedule_start_date">Schedule Start Date</label>
            <input id="schedule_start_date" name="schedule_start_date" type="date" value="<?php echo htmlspecialchars((string) ($formData['schedule_start_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required>
        </div>

        <div class="form-field">
            <label for="schedule_end_date">Schedule End Date</label>
            <input id="schedule_end_date" name="schedule_end_date" type="date" value="<?php echo htmlspecialchars((string) ($formData['schedule_end_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
        </div>

        <div class="form-field schedule-description-field">
            <label for="schedule_description">Schedule Description</label>
            <textarea id="schedule_description" name="schedule_description"><?php echo htmlspecialchars((string) ($formData['schedule_description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
        </div>
        <div class="form-field full-width">
            <label>
                <input type="checkbox" name="registration_fee_enabled" value="1" <?php echo !empty($formData['registration_fee_enabled']) ? 'checked' : ''; ?>>
                Use a schedule-specific fee (overrides the registration-period fee)
            </label>
            <label for="registration_fee">Registration Fee</label>
            <input id="registration_fee" name="registration_fee" type="number" min="0" max="99999999.99" step="0.01" value="<?php echo htmlspecialchars((string) ($formData['registration_fee'] ?? '0.00'), ENT_QUOTES, 'UTF-8'); ?>">
            <small>If unchecked, the event's registration-period fee applies during its date window; otherwise, this schedule is free.</small>
        </div>
        </div>

        <div class="form-footer">
            <button type="submit" class="button-primary">Save Schedule</button>
            <?php if (!empty($formData['schedule_id'])): ?>
                <a href="<?php echo htmlspecialchars(buildUrl('admin/event_schedule.php'), ENT_QUOTES, 'UTF-8'); ?>" class="button-secondary">Cancel Edit</a>
            <?php endif; ?>
            
        </div>
    </form>

    <script>
        (() => {
            const startDate = document.getElementById('schedule_start_date');
            const endDate = document.getElementById('schedule_end_date');
            if (!startDate || !endDate) return;
            startDate.addEventListener('change', () => {
                if (startDate.value) endDate.value = startDate.value;
            });
        })();
    </script>

    <?php if ($selectedEventId > 0 && $deliverySettings): ?>
        <section class="feedback-panel">
            <h2>Registration Confirmation and Event File</h2>
            <p class="small">These settings apply to new registrations for the selected event. WhatsApp delivery uses the recipient's WhatsApp number.</p>
            <form method="post" enctype="multipart/form-data" class="registration-delivery-settings">
                <input type="hidden" name="action" value="save_registration_delivery_settings">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string) $_SESSION['admin_event_schedule_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="event_id" value="<?php echo (int) $selectedEventId; ?>">
                <div class="form-grid">
                    <div class="registration-delivery-row full-width">
                        <label class="registration-delivery-toggle" for="registration_whatsapp_enabled">
                            <input id="registration_whatsapp_enabled" type="checkbox" name="registration_whatsapp_enabled" value="1" <?php echo !empty($deliverySettings['registration_whatsapp_enabled']) ? 'checked' : ''; ?>>
                            <span>Send WhatsApp registration confirmation</span>
                        </label>
                        <div class="registration-delivery-content">
                            <label for="registration_whatsapp_template">WhatsApp Registration Confirmation Template Name</label>
                            <input id="registration_whatsapp_template" name="registration_whatsapp_template" type="text" maxlength="255" value="<?php echo htmlspecialchars((string) ($deliverySettings['registration_whatsapp_template'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="Approved template name">
                            <small class="registration-delivery-help">Enter the approved template name configured with your WhatsApp provider.</small>
                        </div>
                    </div>
                    <div class="registration-delivery-row full-width">
                        <strong class="registration-link-channel">First-step WhatsApp registration link</strong>
                        <div class="registration-delivery-content">
                            <label for="registration_link_whatsapp_template">WhatsApp Registration Template Name</label>
                            <input id="registration_link_whatsapp_template" name="registration_link_whatsapp_template" type="text" maxlength="255" value="<?php echo htmlspecialchars((string) ($deliverySettings['registration_link_whatsapp_template'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="Approved template name">
                            <small class="registration-delivery-help">The approved template receives registration ID and completion link, in that order.</small>
                        </div>
                    </div>
                    <div class="registration-delivery-row full-width">
                        <strong class="registration-link-channel">First-step email registration link</strong>
                        <div class="registration-delivery-content">
                            <label for="registration_link_email_template">Email Registration Template</label>
                            <textarea id="registration_link_email_template" name="registration_link_email_template" maxlength="20000" placeholder="Use {{candidate_name}}, {{event_title}}, {{registration_id}}, and {{registration_link}}"><?php echo htmlspecialchars((string) ($deliverySettings['registration_link_email_template'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                            <small class="registration-delivery-help">Missing registration ID or completion link placeholders are appended automatically.</small>
                        </div>
                    </div>
                    <div class="registration-delivery-row full-width">
                        <label class="registration-delivery-toggle" for="registration_file_enabled">
                            <input id="registration_file_enabled" type="checkbox" name="registration_file_enabled" value="1" <?php echo !empty($deliverySettings['registration_file_enabled']) ? 'checked' : ''; ?>>
                            <span>Send an event information PDF after registration</span>
                        </label>
                        <div class="registration-delivery-content">
                            <label for="registration_info_file">Event information PDF (max 10 MB)</label>
                            <input id="registration_info_file" name="registration_info_file" type="file" accept="application/pdf,.pdf">
                            <small class="registration-delivery-help">The public portal URL in Admin Settings must be reachable by your WhatsApp provider.
                                <?php if (!empty($deliverySettings['registration_file_name'])): ?>
                                    Current file: <?php echo htmlspecialchars((string) $deliverySettings['registration_file_name'], ENT_QUOTES, 'UTF-8'); ?>. Choose a new PDF to replace it.
                                <?php endif; ?>
                            </small>
                        </div>
                    </div>
                </div>
                <button type="submit" class="button-primary">Save Registration Settings</button>
            </form>
        </section>
    <?php endif; ?>

    <div class="schedule-list-heading">
        <div><span class="schedule-kicker">Selected event</span><h2>Existing Schedules</h2></div>
        <span class="schedule-total"><?php echo count($eventSchedules); ?> total</span>
    </div>
    <?php if ($selectedEventId <= 0): ?>
        <div class="schedule-empty-state">Select an open event above to view its registration schedules.</div>
    <?php elseif (!empty($eventSchedules)): ?>
        <div class="schedule-responsive-table">
            <table>
                <thead>
                    <tr>
                        
                        <th>Event</th>
                        <th>Registration Period</th>
                        <th>Description</th>
                        <th>Schedule Fee Override</th>
                        <th class="schedule-actions-column">Actions</th>
                    </tr>
                </thead>
                <tbody>
            <?php foreach ($eventSchedules as $schedule): ?>
                <tr>
                    
                    <td data-label="Event">
                        <strong class="schedule-event-name"><?php echo htmlspecialchars((string) ($schedule['event_title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></strong>
                        
                    </td>
                    <td data-label="Registration Period">
                        <div class="schedule-period"><strong><?php echo htmlspecialchars(formatScheduleDate($schedule['schedule_start_date'] ?? null), ENT_QUOTES, 'UTF-8'); ?></strong><span> to </span><strong><?php echo htmlspecialchars(formatScheduleDate($schedule['schedule_end_date'] ?? null), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                    </td>
                    <td data-label="Description" class="schedule-description-cell"><?php echo nl2br(htmlspecialchars((string) ($schedule['schedule_description'] ?? 'No description provided.'), ENT_QUOTES, 'UTF-8')); ?></td>
                    <td data-label="Schedule Fee Override"><?php echo !empty($schedule['registration_fee_enabled']) ? htmlspecialchars(number_format((float) ($schedule['registration_fee'] ?? 0), 2), ENT_QUOTES, 'UTF-8') : 'None'; ?></td>
                    <td data-label="Actions">
                        <div class="schedule-row-actions">
                        <form class="inline-form" method="get" action="<?php echo htmlspecialchars(buildUrl('admin/event_schedule.php'), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="edit" value="<?php echo (int) $schedule['schedule_id']; ?>">
                            <button class="schedule-action-button schedule-edit-button" type="submit">Edit</button>
                        </form>
                        <form class="inline-form" method="post" onsubmit="return confirm('Delete this schedule?');">
                            <input type="hidden" name="action" value="delete_schedule">
                            <input type="hidden" name="schedule_id" value="<?php echo (int) $schedule['schedule_id']; ?>">
                            <input type="hidden" name="event_id" value="<?php echo (int) $selectedEventId; ?>">
                            <button class="schedule-action-button schedule-delete-button" type="submit">Delete</button>
                        </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p>No schedules found yet.</p>
    <?php endif; ?>

        <p><a href="<?php echo htmlspecialchars(buildUrl('admin'), ENT_QUOTES, 'UTF-8'); ?>">Back to admin</a></p>
</div>
<?php
$content = ob_get_clean();

renderAdminLayout('Event Registration Schedule Manager', $content, [
    'current_path' => 'event_schedule',
    'page_heading' => 'Event Registration Schedule Manager',
    'body_class' => 'event-schedule-page',
]);
