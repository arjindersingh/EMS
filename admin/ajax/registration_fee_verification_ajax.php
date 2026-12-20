<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../events_funcs.php';
require_once __DIR__ . '/../registration_approval_funcs.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=UTF-8');

function sendFeeVerificationJson(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    echo json_encode($payload);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendFeeVerificationJson(405, ['success' => false, 'message' => 'Only POST requests are accepted.']);
}
if (!($_SESSION['admin_authenticated'] ?? false)) {
    sendFeeVerificationJson(401, ['success' => false, 'message' => 'Your admin session has expired. Please sign in again.']);
}
$csrfToken = (string) ($_SESSION['fee_verification_csrf'] ?? '');
if ($csrfToken === '' || !hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
    sendFeeVerificationJson(403, ['success' => false, 'message' => 'Your request could not be verified. Refresh the page and try again.']);
}

try {
    $pdo = createDbConnection();
    ensureEventsTable($pdo);
    ensureRegistrationApprovalStorage($pdo);
    $eventId = (int) ($_POST['event_id'] ?? 0);
    $registrationId = (int) ($_POST['registration_id'] ?? 0);
    $includeEventsWithoutRegistration = (string) ($_POST['include_non_registration_events'] ?? '') === '1';
    if ($eventId <= 0 || !openEventExists($pdo, $eventId, $includeEventsWithoutRegistration)) {
        throw new InvalidArgumentException('Please select a valid open event.');
    }
    if ($registrationId <= 0) {
        throw new InvalidArgumentException('Select a valid registration.');
    }

    $reviewedByUserId = isset($_SESSION['admin_user_id']) ? (int) $_SESSION['admin_user_id'] : null;
    $reviewedBy = (string) ($_SESSION['admin_name'] ?? $_SESSION['admin_username'] ?? 'admin');
    $notificationErrors = verifyRegistrationFee($pdo, $eventId, $registrationId, $reviewedByUserId, $reviewedBy);
    $message = 'Fee payment verified.';
    if ($notificationErrors) {
        $message .= ' ' . implode(' ', $notificationErrors);
    }

    sendFeeVerificationJson(200, [
        'success' => true,
        'message' => $message,
        'notifications_sent' => !$notificationErrors,
    ]);
} catch (InvalidArgumentException $exception) {
    sendFeeVerificationJson(422, ['success' => false, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    sendFeeVerificationJson(500, ['success' => false, 'message' => 'Unable to verify the registration fee.']);
}
