<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/events_funcs.php';
require_once __DIR__ . '/registration_approval_funcs.php';
require_once __DIR__ . '/layout.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!($_SESSION['admin_authenticated'] ?? false)) {
    $_SESSION['admin_error'] = 'Please sign in to access the admin panel.';
    header('Location: ' . buildUrl('admin'));
    exit;
}

if (empty($_SESSION['fee_verification_csrf'])) {
    $_SESSION['fee_verification_csrf'] = bin2hex(random_bytes(24));
}

$pdo = null;
$events = [];
$registrations = [];
$settings = null;
$selectedEventId = (int) ($_GET['event_id'] ?? $_POST['event_id'] ?? 0);
$includeEventsWithoutRegistration = (string) ($_GET['include_non_registration_events'] ?? $_POST['include_non_registration_events'] ?? '') === '1';
$errorMessage = '';
$successMessage = (string) ($_SESSION['fee_verification_success'] ?? '');
unset($_SESSION['fee_verification_success']);
$settingsOpen = false;

try {
    $pdo = createDbConnection();
    ensureEventsTable($pdo);
    ensureRegistrationApprovalStorage($pdo);
    $events = getOpenEventsForApproval($pdo, $includeEventsWithoutRegistration);

    if ($selectedEventId === 0 && !empty($events)) {
        $selectedEventId = (int) $events[0]['event_id'];
    }

    if ($selectedEventId > 0 && openEventExists($pdo, $selectedEventId, $includeEventsWithoutRegistration)) {
        $registrations = getEventRegistrationsForFeeVerification($pdo, $selectedEventId);
        $settings = getEventFeeVerificationSettings($pdo, $selectedEventId);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_settings') {
        if (!hash_equals($_SESSION['fee_verification_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
            http_response_code(403);
            throw new InvalidArgumentException('Your request could not be verified. Refresh the page and try again.');
        }
        if (!openEventExists($pdo, $selectedEventId, $includeEventsWithoutRegistration)) {
            throw new InvalidArgumentException('Please select a valid open event.');
        }
        try {
            saveEventFeeVerificationSettings($pdo, $selectedEventId, $_POST);
        } catch (InvalidArgumentException $exception) {
            $settings['fee_verification_whatsapp_enabled'] = !empty($_POST['fee_verification_whatsapp_enabled']) ? 1 : 0;
            $settings['fee_verification_email_enabled'] = !empty($_POST['fee_verification_email_enabled']) ? 1 : 0;
            $settings['fee_verification_whatsapp_template'] = $_POST['fee_verification_whatsapp_template'] ?? '';
            $settings['fee_verification_email_template'] = $_POST['fee_verification_email_template'] ?? '';
            throw $exception;
        }
        $_SESSION['fee_verification_success'] = 'Fee verification message settings saved.';
        $query = ['event_id' => $selectedEventId];
        if ($includeEventsWithoutRegistration) {
            $query['include_non_registration_events'] = '1';
        }
        header('Location: ' . buildUrl('admin/registration_fee_verification.php') . '?' . http_build_query($query));
        exit;
    }

    if ($selectedEventId > 0 && !openEventExists($pdo, $selectedEventId, $includeEventsWithoutRegistration)) {
        $errorMessage = 'The selected event is not available for fee verification.';
        $selectedEventId = 0;
    }
} catch (InvalidArgumentException $exception) {
    $errorMessage = $exception->getMessage();
    $settingsOpen = true;
} catch (Throwable $exception) {
    $errorMessage = 'Unable to load fee verification: ' . $exception->getMessage();
}

$feePending = 0;
$feeVerified = 0;
foreach ($registrations as $registration) {
    if ((float) $registration['registration_fee'] <= 0) {
        continue;
    }
    if (($registration['fee_verification_status'] ?? 'pending') === 'verified') {
        $feeVerified++;
    } else {
        $feePending++;
    }
}

ob_start();
?>
<div id="fee-verification-message" aria-live="polite">
    <?php if ($errorMessage !== ''): ?><div class="alert error"><?php echo htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <?php if ($successMessage !== ''): ?><div class="alert success"><?php echo htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
</div>

<div class="fee-verification-heading">
    <p>Verify each paid registration before approving it. Free registrations do not require fee verification.</p>
    <?php if ($selectedEventId > 0 && $settings !== null): ?>
        <details class="fee-verification-settings" <?php echo $settingsOpen ? 'open' : ''; ?>>
            <summary aria-label="Fee verification message settings" title="Fee verification message settings"><span aria-hidden="true">⚙</span> Settings</summary>
            <form method="post" class="fee-verification-settings-form">
                <input type="hidden" name="action" value="save_settings">
                <input type="hidden" name="event_id" value="<?php echo $selectedEventId; ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['fee_verification_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
                <?php if ($includeEventsWithoutRegistration): ?><input type="hidden" name="include_non_registration_events" value="1"><?php endif; ?>
                <fieldset>
                    <legend>Send fee verification message</legend>
                    <label><input type="checkbox" name="fee_verification_whatsapp_enabled" value="1" <?php echo !empty($settings['fee_verification_whatsapp_enabled']) ? 'checked' : ''; ?>> WhatsApp</label>
                    <label><input type="checkbox" name="fee_verification_email_enabled" value="1" <?php echo !empty($settings['fee_verification_email_enabled']) ? 'checked' : ''; ?>> Email</label>
                </fieldset>
                <label for="fee-verification-whatsapp-template">WhatsApp fee verification template name</label>
                <input id="fee-verification-whatsapp-template" name="fee_verification_whatsapp_template" type="text" maxlength="255" value="<?php echo htmlspecialchars((string) ($settings['fee_verification_whatsapp_template'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                <small>Enter the approved template name from your WhatsApp provider. Parameters are sent in this order: candidate name, event title, registration ID, fee amount.</small>
                <label for="fee-verification-email-template">Email message format</label>
                <textarea id="fee-verification-email-template" name="fee_verification_email_template" rows="7" maxlength="20000"><?php echo htmlspecialchars((string) ($settings['fee_verification_email_template'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                <small>Available placeholders: {{candidate_name}}, {{event_title}}, {{registration_id}}, {{fee_amount}}.</small>
                <button type="submit">Save settings</button>
            </form>
        </details>
    <?php endif; ?>
</div>

<form method="get" class="approval-event-picker">
    <label for="event_id">Open event</label>
    <select id="event_id" name="event_id" onchange="this.form.submit()">
        <option value="">Select an event</option>
        <?php foreach ($events as $event): ?>
            <option value="<?php echo (int) $event['event_id']; ?>" <?php echo $selectedEventId === (int) $event['event_id'] ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars((string) $event['event_title'] . ((string) ($event['event_code'] ?? '') !== '' ? ' (' . $event['event_code'] . ')' : ''), ENT_QUOTES, 'UTF-8'); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <label class="approval-include-events"><input type="checkbox" name="include_non_registration_events" value="1" <?php echo $includeEventsWithoutRegistration ? 'checked' : ''; ?> onchange="this.form.submit()"> Include open events that do not require registration</label>
</form>

<?php if ($selectedEventId > 0): ?>
    <div class="approval-summary">
        <span><strong><?php echo count($registrations); ?></strong> Total</span>
        <span><strong id="fee-pending-count"><?php echo $feePending; ?></strong> Fee pending</span>
        <span class="approved"><strong id="fee-verified-count"><?php echo $feeVerified; ?></strong> Fee verified</span>
        <a class="button-secondary" href="<?php echo htmlspecialchars(buildUrl('admin/registration_approvals.php') . '?event_id=' . $selectedEventId, ENT_QUOTES, 'UTF-8'); ?>">Continue to Registration Approvals</a>
    </div>

    <?php if (empty($registrations)): ?>
        <div class="approval-empty">No registrations have been received for this event.</div>
    <?php else: ?>
        <div class="schedule-responsive-table approval-table">
            <table>
                <thead><tr><th>Name</th><th>Fee</th><th>Contact</th><th>Fee status</th><th>Action</th></tr></thead>
                <tbody>
                    <?php foreach ($registrations as $registration): ?>
                        <?php
                        $fee = (float) $registration['registration_fee'];
                        $isVerified = ($registration['fee_verification_status'] ?? 'pending') === 'verified';
                        $statusLabel = $fee <= 0 ? 'Not required' : ($isVerified ? 'Verified' : 'Pending');
                        ?>
                        <tr data-fee-status="<?php echo $fee <= 0 ? 'not_required' : ($isVerified ? 'verified' : 'pending'); ?>">
                            <td data-label="Name">
                                <strong><?php echo htmlspecialchars((string) $registration['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                <?php if (!empty($registration['institution_name'])): ?><small><?php echo htmlspecialchars((string) $registration['institution_name'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?>
                            </td>
                            <td data-label="Fee"><?php echo $fee > 0 ? '₹' . htmlspecialchars(number_format($fee, 2), ENT_QUOTES, 'UTF-8') : 'Free'; ?></td>
                            <td data-label="Contact">
                                <?php if (!empty($registration['whatsapp_number'])): ?><div>WhatsApp: <?php echo htmlspecialchars((string) $registration['whatsapp_number'], ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
                                <?php if (!empty($registration['official_email'])): ?><div>Email: <?php echo htmlspecialchars((string) $registration['official_email'], ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
                                <?php if (empty($registration['whatsapp_number']) && empty($registration['official_email'])): ?>—<?php endif; ?>
                            </td>
                            <td data-label="Fee status" class="fee-status-label">
                                <?php echo htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8'); ?>
                                <?php if ($isVerified && !empty($registration['fee_verified_at'])): ?><small>Verified <?php echo htmlspecialchars((string) $registration['fee_verified_at'], ENT_QUOTES, 'UTF-8'); ?><?php echo !empty($registration['fee_verified_by']) ? ' by ' . htmlspecialchars((string) $registration['fee_verified_by'], ENT_QUOTES, 'UTF-8') : ''; ?></small><?php endif; ?>
                                <?php if ((float) $registration['registration_fee'] > 0 && !$isVerified && $registration['approval_status'] === 'approved'): ?><small>Previously approved</small><?php endif; ?>
                            </td>
                            <td data-label="Action">
                                <?php if ($fee > 0 && !$isVerified): ?>
                                    <button type="button" class="fee-verify-button" data-registration-id="<?php echo (int) $registration['registration_id']; ?>">Verify fee</button>
                                <?php elseif ($fee > 0): ?>
                                    <span class="approved">Verified</span>
                                <?php else: ?>
                                    <span>Not required</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
<?php elseif (empty($events)): ?>
    <div class="approval-empty">There are no open events available.</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var messageBox = document.getElementById('fee-verification-message');
    var pendingCount = document.getElementById('fee-pending-count');
    var verifiedCount = document.getElementById('fee-verified-count');
    var settingsPanel = document.querySelector('.fee-verification-settings');
    var ajaxUrl = new URL('ajax/registration_fee_verification_ajax.php', window.location.href).href;

    if (settingsPanel) {
        document.addEventListener('click', function (event) {
            if (settingsPanel.open && !settingsPanel.contains(event.target)) {
                settingsPanel.open = false;
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && settingsPanel.open) {
                settingsPanel.open = false;
            }
        });
    }

    function showMessage(message, type) {
        if (!messageBox) return;
        messageBox.innerHTML = '';
        var alert = document.createElement('div');
        alert.className = 'alert ' + type;
        alert.textContent = message;
        messageBox.appendChild(alert);
    }

    document.querySelectorAll('.fee-verify-button').forEach(function (button) {
        button.addEventListener('click', async function () {
            var row = button.closest('tr');
            var data = new FormData();
            data.set('event_id', '<?php echo $selectedEventId; ?>');
            data.set('registration_id', button.dataset.registrationId || '');
            data.set('include_non_registration_events', '<?php echo $includeEventsWithoutRegistration ? '1' : '0'; ?>');
            data.set('csrf_token', '<?php echo htmlspecialchars($_SESSION['fee_verification_csrf'], ENT_QUOTES, 'UTF-8'); ?>');
            button.disabled = true;
            try {
                var response = await fetch(ajaxUrl, {
                    method: 'POST',
                    body: data,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin'
                });
                var result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Unable to verify the fee.');
                }

                row.dataset.feeStatus = 'verified';
                row.querySelector('.fee-status-label').textContent = 'Verified just now';
                button.replaceWith(document.createTextNode('Verified'));
                if (pendingCount) pendingCount.textContent = Math.max(0, Number(pendingCount.textContent) - 1);
                if (verifiedCount) verifiedCount.textContent = Number(verifiedCount.textContent) + 1;
                showMessage(result.message, result.notifications_sent ? 'success' : 'error');
            } catch (error) {
                showMessage(error.message || 'Unable to verify the fee.', 'error');
                button.disabled = false;
            }
        });
    });
});
</script>
<?php
$content = ob_get_clean();

renderAdminLayout('Registration Fee Verification', $content, [
    'current_path' => 'registration_fee_verification',
    'page_heading' => 'Registration Fee Verification',
]);
