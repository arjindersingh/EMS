<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/events_funcs.php';
require_once __DIR__ . '/registration_approval_funcs.php';
require_once __DIR__ . '/registration_delivery_funcs.php';
require_once __DIR__ . '/fee_payment_links_funcs.php';
require_once __DIR__ . '/layout.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!($_SESSION['admin_authenticated'] ?? false)) {
    $_SESSION['admin_error'] = 'Please sign in to access the admin panel.';
    header('Location: ' . buildUrl('admin'));
    exit;
}

if (empty($_SESSION['fee_payment_links_csrf'])) {
    $_SESSION['fee_payment_links_csrf'] = bin2hex(random_bytes(24));
}

$pdo = null;
$events = [];
$selectedEvent = null;
$registrations = [];
$selectedEventId = 0;
$errorMessage = '';
$deliverySummary = null;
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$requestedEventId = $isPost ? ($_POST['event_id'] ?? '') : ($_GET['event_id'] ?? '');

if (is_scalar($requestedEventId) && filter_var($requestedEventId, FILTER_VALIDATE_INT) !== false) {
    $selectedEventId = (int) $requestedEventId;
}

try {
    $pdo = createDbConnection();
    ensureEventsTable($pdo);
    ensureRegistrationApprovalStorage($pdo);
    $events = getAllEvents($pdo);

    if ($selectedEventId > 0) {
        $selectedEvent = getEventById($pdo, $selectedEventId);
        if ($selectedEvent === null) {
            throw new InvalidArgumentException('The selected event could not be found.');
        }
        $registrations = getPendingFeePaymentRegistrations($pdo, $selectedEventId);
    }

    if ($isPost && ($_POST['action'] ?? '') === 'send_payment_links') {
        $postedCsrfToken = is_scalar($_POST['csrf_token'] ?? null) ? (string) $_POST['csrf_token'] : '';
        if (!hash_equals($_SESSION['fee_payment_links_csrf'], $postedCsrfToken)) {
            http_response_code(403);
            throw new InvalidArgumentException('Your request could not be verified. Refresh the page and try again.');
        }
        if ($selectedEvent === null) {
            throw new InvalidArgumentException('Select a valid event before sending payment links.');
        }
        if (!isEventPaymentLinkConfigured($selectedEvent)) {
            throw new InvalidArgumentException('Enable UPI and save a valid UPI ID in this event’s payment settings before sending payment links.');
        }

        $postedRegistrationIds = $_POST['registration_ids'] ?? [];
        if (!is_array($postedRegistrationIds) || $postedRegistrationIds === []) {
            throw new InvalidArgumentException('Select at least one unpaid registration.');
        }

        $selectedIds = [];
        foreach ($postedRegistrationIds as $value) {
            $registrationId = is_scalar($value) ? filter_var((string) $value, FILTER_VALIDATE_INT) : false;
            if ($registrationId === false || $registrationId <= 0 || isset($selectedIds[$registrationId])) {
                throw new InvalidArgumentException('The selected registrations are invalid. Refresh the page and try again.');
            }
            $selectedIds[$registrationId] = true;
        }

        $pendingById = [];
        foreach ($registrations as $registration) {
            $pendingById[(int) $registration['registration_id']] = $registration;
        }
        if (array_diff_key($selectedIds, $pendingById)) {
            throw new InvalidArgumentException('Some selected registrations are no longer fee-pending. Refresh the page and try again.');
        }

        $details = [];
        $delivered = 0;
        $failed = 0;
        $issues = 0;
        foreach (array_keys($selectedIds) as $registrationId) {
            $registration = $pendingById[$registrationId];
            try {
                $registration['payment_link'] = buildEventUpiPaymentLink(
                    (string) $selectedEvent['payment_upi_id'],
                    (string) $selectedEvent['event_title'],
                    (string) $registration['registration_fee'],
                    (int) $registration['registration_id']
                );
                $registration['payment_email_sent'] = false;
                $registration['payment_whatsapp_sent'] = false;
                $result = sendEventRegistrationPaymentLinks($pdo, $selectedEvent, $registration);

                $channels = [];
                if (filter_var((string) ($registration['official_email'] ?? ''), FILTER_VALIDATE_EMAIL)
                    && !empty($result['email_sent'])) {
                    $channels[] = 'Email';
                }
                if (!empty($result['whatsapp_available']) && !empty($result['whatsapp_sent'])) {
                    $channels[] = 'WhatsApp';
                }
                if ($channels !== []) {
                    $delivered++;
                } else {
                    $failed++;
                }
                $errors = (array) ($result['errors'] ?? []);
                if ($errors !== []) {
                    $issues++;
                }
                $details[] = [
                    'name' => (string) ($registration['name'] ?? 'Registration ' . $registrationId),
                    'status' => $channels !== [] ? 'Sent by ' . implode(' and ', $channels) : 'Failed',
                    'errors' => $errors,
                ];
            } catch (Throwable $exception) {
                $failed++;
                $issues++;
                $details[] = [
                    'name' => (string) ($registration['name'] ?? 'Registration ' . $registrationId),
                    'status' => 'Failed',
                    'errors' => [$exception->getMessage()],
                ];
            }
        }

        $_SESSION['fee_payment_link_result'] = [
            'event_id' => $selectedEventId,
            'attempted' => count($selectedIds),
            'delivered' => $delivered,
            'failed' => $failed,
            'issues' => $issues,
            'details' => $details,
        ];
        header('Location: ' . buildUrl('admin/fee_payment_links.php') . '?event_id=' . $selectedEventId);
        exit;
    }
} catch (InvalidArgumentException $exception) {
    $errorMessage = $exception->getMessage();
} catch (Throwable $exception) {
    $errorMessage = 'Unable to load or send payment links: ' . $exception->getMessage();
}

$storedDeliverySummary = $_SESSION['fee_payment_link_result'] ?? null;
unset($_SESSION['fee_payment_link_result']);
if (is_array($storedDeliverySummary) && (int) ($storedDeliverySummary['event_id'] ?? 0) === $selectedEventId) {
    $deliverySummary = $storedDeliverySummary;
}

$upiConfigured = $selectedEvent !== null && isEventPaymentLinkConfigured($selectedEvent);

ob_start();
?>
<div aria-live="polite">
    <?php if ($errorMessage !== ''): ?><div class="alert error"><?php echo htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <?php if ($deliverySummary !== null): ?>
        <div class="alert <?php echo (int) $deliverySummary['issues'] > 0 ? 'error' : 'success'; ?>">
            Sent payment links to <?php echo (int) $deliverySummary['delivered']; ?> of <?php echo (int) $deliverySummary['attempted']; ?> selected registrations.
            <?php if ((int) $deliverySummary['failed'] > 0): ?><?php echo (int) $deliverySummary['failed']; ?> had no successful delivery channel.<?php endif; ?>
            <?php if ((int) $deliverySummary['issues'] > 0): ?>Review the delivery details below for channel errors.<?php endif; ?>
        </div>
        <?php if (!empty($deliverySummary['details'])): ?>
            <div class="schedule-responsive-table">
                <table>
                    <thead><tr><th>Registrant</th><th>Delivery</th><th>Details</th></tr></thead>
                    <tbody>
                    <?php foreach ($deliverySummary['details'] as $detail): ?>
                        <tr>
                            <td><?php echo htmlspecialchars((string) $detail['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) $detail['status'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars(implode(' ', (array) ($detail['errors'] ?? [])) ?: '—', ENT_QUOTES, 'UTF-8'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<p>Send an event-specific UPI payment link to registrants whose fee is still pending. Email and WhatsApp delivery use the selected event’s registration messaging settings.</p>

<form method="get" class="approval-event-picker">
    <label for="event_id">Event</label>
    <select id="event_id" name="event_id" onchange="this.form.submit()">
        <option value="">Select an event</option>
        <?php foreach ($events as $event): ?>
            <option value="<?php echo (int) $event['event_id']; ?>" <?php echo $selectedEventId === (int) $event['event_id'] ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars((string) $event['event_title'] . ' (' . (string) $event['event_status'] . ')', ENT_QUOTES, 'UTF-8'); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <noscript><button type="submit">Show event</button></noscript>
</form>

<?php if ($selectedEvent !== null): ?>
    <div class="approval-summary">
        <span><strong><?php echo count($registrations); ?></strong> Unpaid registrations</span>
        <span>UPI payment: <strong><?php echo $upiConfigured ? 'Ready' : 'Not configured'; ?></strong></span>
        <a class="button-secondary" href="<?php echo htmlspecialchars(buildUrl('admin/create_event.php') . '?edit=' . $selectedEventId, ENT_QUOTES, 'UTF-8'); ?>">Edit event sending settings</a>
    </div>
    <p class="small">
        Email uses the event’s registration-link email template (or the default payment message).
        WhatsApp is sent only when enabled for the event and its approved template is configured.
    </p>

    <?php if (!$upiConfigured): ?>
        <div class="alert error">Enable UPI and configure a valid UPI ID in this event before sending payment links.</div>
    <?php elseif ($registrations === []): ?>
        <div class="approval-empty">There are no unpaid registrations for this event.</div>
    <?php else: ?>
        <form method="post" class="fee-payment-links-form" onsubmit="return confirm('Send payment links to the selected registrants using this event’s delivery settings?');">
            <input type="hidden" name="action" value="send_payment_links">
            <input type="hidden" name="event_id" value="<?php echo $selectedEventId; ?>">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['fee_payment_links_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
            <div class="schedule-responsive-table approval-table">
                <table>
                    <thead>
                        <tr>
                            <th><label><input type="checkbox" id="select-all-pending"> Select</label></th>
                            <th>Registrant</th>
                            <th>Fee</th>
                            <th>Contact</th>
                            <th>Fee status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($registrations as $registration): ?>
                            <tr>
                                <td><input type="checkbox" name="registration_ids[]" value="<?php echo (int) $registration['registration_id']; ?>" aria-label="Select <?php echo htmlspecialchars((string) $registration['name'], ENT_QUOTES, 'UTF-8'); ?>"></td>
                                <td>
                                    <strong><?php echo htmlspecialchars((string) $registration['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    <?php if (!empty($registration['institution_name'])): ?><small><?php echo htmlspecialchars((string) $registration['institution_name'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
                                </td>
                                <td>₹<?php echo htmlspecialchars(number_format((float) $registration['registration_fee'], 2), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <?php if (!empty($registration['official_email'])): ?><div>Email: <?php echo htmlspecialchars((string) $registration['official_email'], ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
                                    <?php if (!empty($registration['whatsapp_number'])): ?><div>WhatsApp: <?php echo htmlspecialchars((string) $registration['whatsapp_number'], ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
                                    <?php if (empty($registration['official_email']) && empty($registration['whatsapp_number'])): ?>No contact details<?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars(ucfirst((string) ($registration['fee_verification_status'] ?? 'pending')), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <button type="submit" class="button-primary">Send Payment Links to Selected</button>
        </form>
        <script>
        var selectAllPending = document.getElementById('select-all-pending');
        if (selectAllPending) {
            selectAllPending.addEventListener('change', function () {
                document.querySelectorAll('input[name="registration_ids[]"]').forEach(function (checkbox) {
                    checkbox.checked = selectAllPending.checked;
                });
            });
        }
        </script>
    <?php endif; ?>
<?php elseif ($events === []): ?>
    <div class="approval-empty">No events are available.</div>
<?php else: ?>
    <div class="approval-empty">Select an event to see registrations with unpaid fees.</div>
<?php endif; ?>

<?php
$content = ob_get_clean();

renderAdminLayout('Fee Payment Links', $content, [
    'current_path' => 'fee_payment_links',
    'page_heading' => 'Fee Payment Links',
]);
