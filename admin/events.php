<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/events_funcs.php';
require_once __DIR__ . '/layout.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['admin_authenticated'])) {
    $_SESSION['admin_error'] = 'Please sign in to access the admin panel.';
    header('Location: ' . buildUrl('admin'));
    exit;
}

if (empty($_SESSION['admin_events_csrf'])) {
    $_SESSION['admin_events_csrf'] = bin2hex(random_bytes(24));
}

function sendEventStatusJsonResponse(array $payload, int $statusCode): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
    exit;
}

$pdo = null;
$events = [];
$adminError = '';
$adminSuccess = (string) ($_SESSION['admin_success'] ?? '');
unset($_SESSION['admin_success']);
$isStatusToggleRequest = $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'toggle_event_status';

try {
    $pdo = createDbConnection();
    ensureEventsTable($pdo);
    if (!$isStatusToggleRequest) {
        $events = getAllEvents($pdo);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['admin_events_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
            if ($isStatusToggleRequest) {
                sendEventStatusJsonResponse(['success' => false, 'message' => 'Your request could not be verified. Refresh the page and try again.'], 403);
            }
            http_response_code(403);
            exit('Invalid request token.');
        }
        if ($isStatusToggleRequest) {
            $eventId = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT);
            if ($eventId === false || $eventId <= 0) {
                throw new InvalidArgumentException('Select a valid event.');
            }
            $status = toggleEventOpenClosed($pdo, $eventId);
            sendEventStatusJsonResponse([
                'success' => true,
                'event_id' => $eventId,
                'event_status' => $status,
            ], 200);
        }
        if (($_POST['action'] ?? '') !== 'delete_event') {
            throw new InvalidArgumentException('Invalid event action.');
        }

        $eventId = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT);
        if ($eventId === false || $eventId <= 0) {
            throw new InvalidArgumentException('Select a valid event to delete.');
        }

        deleteEvent($pdo, $eventId);
        $_SESSION['admin_success'] = 'Event deleted successfully.';
        header('Location: ' . buildUrl('admin/events.php'));
        exit;
    }
} catch (InvalidArgumentException $exception) {
    if ($isStatusToggleRequest) {
        sendEventStatusJsonResponse(['success' => false, 'message' => $exception->getMessage()], 400);
    }
    $adminError = $exception->getMessage();
} catch (PDOException $exception) {
    if ($isStatusToggleRequest) {
        sendEventStatusJsonResponse(['success' => false, 'message' => 'Unable to update event status: ' . $exception->getMessage()], 500);
    }
    $adminError = 'Unable to load or delete events: ' . $exception->getMessage();
} catch (RuntimeException $exception) {
    if ($isStatusToggleRequest) {
        sendEventStatusJsonResponse(['success' => false, 'message' => $exception->getMessage()], 500);
    }
    $adminError = 'Unable to load or delete events: ' . $exception->getMessage();
}

$csrfToken = htmlspecialchars($_SESSION['admin_events_csrf'], ENT_QUOTES, 'UTF-8');

ob_start();
?>
<p><a href="<?php echo htmlspecialchars(buildUrl('admin'), ENT_QUOTES, 'UTF-8'); ?>">Back to admin</a></p>

<?php if ($adminError !== ''): ?>
    <div class="alert error"><?php echo htmlspecialchars($adminError, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>
<?php if ($adminSuccess !== ''): ?>
    <div class="alert success"><?php echo htmlspecialchars($adminSuccess, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<p><a class="button-secondary" href="<?php echo htmlspecialchars(buildUrl('admin/create_event.php'), ENT_QUOTES, 'UTF-8'); ?>">Create Event</a></p>

<?php if ($events): ?>
    <div class="event-report-table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Title</th>
                    <th>Code</th>
                    <th>Type</th>
                    <th>Status</th>
                    <th>Start Date</th>
                    <th>Venue</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($events as $event): ?>
                    <?php $status = (string) ($event['event_status'] ?? 'Open'); ?>
                    <?php
                    $startDate = (string) ($event['start_date'] ?? '');
                    $startDateValue = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
                    $formattedStartDate = $startDateValue ? $startDateValue->format('d M y') : $startDate;
                    ?>
                    <tr>
                        <td><?php echo htmlspecialchars((string) ($event['event_title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($event['event_code'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($event['event_type'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td>
                            <button
                                type="button"
                                class="button-secondary event-status-toggle <?php echo $status === 'Open' ? 'event-status-toggle--off' : 'event-status-toggle--on'; ?>"
                                role="switch"
                                aria-checked="<?php echo $status === 'Open' ? 'true' : 'false'; ?>"
                                aria-label="<?php echo htmlspecialchars('Event status for ' . (string) ($event['event_title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                data-event-id="<?php echo (int) $event['event_id']; ?>"
                                data-event-title="<?php echo htmlspecialchars((string) ($event['event_title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                data-csrf-token="<?php echo $csrfToken; ?>"
                            >
                                <span class="event-status-toggle-label"><?php echo $status === 'Open' ? 'Open' : 'Close'; ?></span>
                                <span class="event-status-toggle-thumb" aria-hidden="true"></span>
                            </button>
                            <span class="event-status-feedback" role="status" aria-live="polite"></span>
                        </td>
                        <td><?php echo htmlspecialchars($formattedStartDate, ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($event['venue_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td>
                            <a href="<?php echo htmlspecialchars(buildUrl('admin/create_event.php') . '?edit=' . (int) $event['event_id'], ENT_QUOTES, 'UTF-8'); ?>">Edit</a>
                            |
                            <form class="inline-form" method="post" onsubmit="return confirm('Delete this event?');">
                                <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                                <input type="hidden" name="action" value="delete_event">
                                <input type="hidden" name="event_id" value="<?php echo (int) $event['event_id']; ?>">
                                <button type="submit">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php else: ?>
    <p>No events found yet.</p>
<?php endif; ?>

<script>
document.querySelectorAll('.event-status-toggle').forEach(button => {
    button.addEventListener('click', async () => {
        const row = button.closest('tr');
        const feedback = row.querySelector('.event-status-feedback');
        button.disabled = true;
        feedback.textContent = '';

        const body = new URLSearchParams({
            action: 'toggle_event_status',
            event_id: button.dataset.eventId,
            csrf_token: button.dataset.csrfToken
        });

        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
                },
                body: body.toString()
            });
            const result = await response.json().catch(() => null);
            if (!response.ok || !result || !result.success) {
                throw new Error(result && result.message ? result.message : 'Unable to update event status.');
            }

            const status = result.event_status;
            const isOpen = status === 'Open';
            button.querySelector('.event-status-toggle-label').textContent = isOpen ? 'Open' : 'Close';
            button.classList.toggle('event-status-toggle--on', !isOpen);
            button.classList.toggle('event-status-toggle--off', isOpen);
            button.setAttribute('aria-checked', isOpen ? 'true' : 'false');
        } catch (error) {
            feedback.textContent = error instanceof Error ? error.message : 'Unable to update event status.';
        } finally {
            button.disabled = false;
        }
    });
});
</script>

<?php
$content = ob_get_clean();
renderAdminLayout('Events', $content, ['current_path' => 'events', 'page_heading' => 'Manage Events']);
