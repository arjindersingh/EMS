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

$pdo = null;
$events = [];
$adminError = '';
$adminSuccess = (string) ($_SESSION['admin_success'] ?? '');
unset($_SESSION['admin_success']);

try {
    $pdo = createDbConnection();
    ensureEventsTable($pdo);
    $events = getAllEvents($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['admin_events_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
            http_response_code(403);
            exit('Invalid request token.');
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
    $adminError = $exception->getMessage();
} catch (PDOException $exception) {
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
                    <tr>
                        <td><?php echo htmlspecialchars((string) ($event['event_title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($event['event_code'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($event['event_type'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><span class="event-status event-status-<?php echo strtolower(htmlspecialchars($status, ENT_QUOTES, 'UTF-8')); ?>"><?php echo htmlspecialchars($status, ENT_QUOTES, 'UTF-8'); ?></span></td>
                        <td><?php echo htmlspecialchars((string) ($event['start_date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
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

<?php
$content = ob_get_clean();
renderAdminLayout('Events', $content, ['current_path' => 'events', 'page_heading' => 'Manage Events']);
