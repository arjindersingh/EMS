<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_funcs.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/settings_funcs.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function getLatestAttendanceForDisplay(PDO $pdo): ?array
{
    $statement = $pdo->query(<<<'SQL'
        SELECT
            ea.attendance_id,
            ea.checked_in_at,
            ea.mode,
            er.registration_id,
            er.salutation,
            er.name,
            er.designation,
            er.institution_name,
            er.city,
            er.district,
            er.photograph_path,
            e.event_title
        FROM event_attendance ea
        INNER JOIN event_registrations er
            ON er.registration_id = ea.registration_id
           AND er.event_id = ea.event_id
        INNER JOIN events e ON e.event_id = ea.event_id
        ORDER BY ea.attendance_id DESC
        LIMIT 1
SQL);
    $record = $statement ? $statement->fetch() : false;
    if (!$record) {
        return null;
    }

    $photoPath = trim((string) ($record['photograph_path'] ?? ''));
    if (str_starts_with(ltrim($photoPath, '/'), 'images/')) {
        $photoPath = 'assets/' . ltrim($photoPath, '/');
    }
    $record['photo_url'] = $photoPath !== '' ? buildUrl(ltrim($photoPath, '/')) : '';
    unset($record['photograph_path']);
    return $record;
}

$record = null;
$loadError = '';
$settingsError = '';
$settingsSuccess = $_SESSION['attendance_settings_success'] ?? '';
unset($_SESSION['attendance_settings_success']);
$attendanceSettings = [
    'attendance_view_enabled' => ['type' => 'boolean', 'value' => '1', 'description' => 'Controls whether the live attendance display is enabled.'],
    'attendance_view_duration_seconds' => ['type' => 'number', 'value' => '8', 'description' => 'How long each attendance slide remains visible.'],
    'attendance_view_idle_seconds' => ['type' => 'number', 'value' => '12', 'description' => 'Seconds to wait before cycling to the next slide.'],
    'attendance_view_title' => ['type' => 'text', 'value' => 'Welcome Attendee', 'description' => 'Title shown on the attendance display.'],
    'attendance_view_message' => ['type' => 'text', 'value' => 'Welcome to the event', 'description' => 'Message shown on the attendance display.'],
];

try {
    $pdo = createDbConnection();
    ensureSettingsTable($pdo);
    foreach ($attendanceSettings as $name => &$setting) {
        $storedSetting = getSettingByName($pdo, $name);
        if ($storedSetting) {
            $setting['value'] = (string) ($storedSetting['setting_value'] ?? '');
        }
    }
    unset($setting);
    $attendanceEnabled = in_array(
        strtolower(trim($attendanceSettings['attendance_view_enabled']['value'])),
        ['1', 'true', 'yes', 'on'],
        true
    );

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_attendance_settings') {
        requireAdminAuthentication();
        $submittedSettings = [
            'attendance_view_enabled' => filter_var($_POST['attendance_view_enabled'] ?? '0', FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            'attendance_view_duration_seconds' => trim((string) ($_POST['attendance_view_duration_seconds'] ?? '')),
            'attendance_view_idle_seconds' => trim((string) ($_POST['attendance_view_idle_seconds'] ?? '')),
            'attendance_view_title' => trim((string) ($_POST['attendance_view_title'] ?? '')),
            'attendance_view_message' => trim((string) ($_POST['attendance_view_message'] ?? '')),
        ];

        foreach (['attendance_view_duration_seconds', 'attendance_view_idle_seconds'] as $name) {
            if (!ctype_digit($submittedSettings[$name]) || (int) $submittedSettings[$name] > 3600) {
                throw new InvalidArgumentException('Display timing values must be whole numbers from 0 to 3600.');
            }
        }

        $pdo->beginTransaction();
        foreach ($submittedSettings as $name => $value) {
            saveSetting($pdo, [
                'setting_id' => (int) (getSettingByName($pdo, $name)['setting_id'] ?? 0),
                'setting_name' => $name,
                'setting_type' => $attendanceSettings[$name]['type'],
                'setting_value' => $value,
                'setting_description' => $attendanceSettings[$name]['description'],
            ]);
        }
        $pdo->commit();

        $_SESSION['attendance_settings_success'] = 'Attendance display settings saved.';
        header('Location: ' . buildUrl('admin/attendance_view.php'));
        exit;
    }

    $record = $attendanceEnabled ? getLatestAttendanceForDisplay($pdo) : null;
} catch (InvalidArgumentException $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $settingsError = $exception->getMessage();
} catch (PDOException $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $loadError = 'Waiting for the attendance service…';
}

if (isset($_GET['live']) && $_GET['live'] === '1') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode([
        'success' => $loadError === '',
        'record' => $record,
        'enabled' => $attendanceEnabled ?? true,
        'message' => $loadError,
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

ob_start();
?>
<div class="attendance-display" id="attendanceDisplay">
    <div class="attendance-ambient attendance-ambient-one"></div>
    <div class="attendance-ambient attendance-ambient-two"></div>

    <button type="button" class="attendance-refresh" id="attendanceRefresh" title="Refresh attendance" aria-label="Refresh attendance">
        <span aria-hidden="true">↻</span>
    </button>

    <?php if (!empty($_SESSION['admin_authenticated'])): ?>
        <details class="attendance-settings-menu">
            <summary title="Attendance display settings" aria-label="Attendance display settings"><span aria-hidden="true">⚙</span></summary>
            <div class="attendance-settings-panel">
                <h2>Attendance display settings</h2>
                <?php if ($settingsError !== ''): ?>
                    <div class="alert error"><?php echo htmlspecialchars($settingsError, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <?php if ($settingsSuccess !== ''): ?>
                    <div class="alert success"><?php echo htmlspecialchars((string) $settingsSuccess, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <form method="post" class="attendance-settings-form">
                    <input type="hidden" name="action" value="save_attendance_settings">
                    <label class="attendance-settings-enabled">
                        <input type="hidden" name="attendance_view_enabled" value="0">
                        <input type="checkbox" name="attendance_view_enabled" value="1" <?php echo !empty($attendanceEnabled) ? 'checked' : ''; ?>>
                        Enable live attendance display
                    </label>
                    <label for="attendanceViewTitle">Display title</label>
                    <input id="attendanceViewTitle" name="attendance_view_title" type="text" value="<?php echo htmlspecialchars($attendanceSettings['attendance_view_title']['value'], ENT_QUOTES, 'UTF-8'); ?>">
                    <label for="attendanceViewMessage">Display message</label>
                    <textarea id="attendanceViewMessage" name="attendance_view_message" rows="2"><?php echo htmlspecialchars($attendanceSettings['attendance_view_message']['value'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                    <div class="attendance-settings-timings">
                        <div>
                            <label for="attendanceViewDuration">Slide duration (seconds)</label>
                            <input id="attendanceViewDuration" name="attendance_view_duration_seconds" type="number" min="0" max="3600" step="1" value="<?php echo htmlspecialchars($attendanceSettings['attendance_view_duration_seconds']['value'], ENT_QUOTES, 'UTF-8'); ?>" required>
                        </div>
                        <div>
                            <label for="attendanceViewIdle">Idle time (seconds)</label>
                            <input id="attendanceViewIdle" name="attendance_view_idle_seconds" type="number" min="0" max="3600" step="1" value="<?php echo htmlspecialchars($attendanceSettings['attendance_view_idle_seconds']['value'], ENT_QUOTES, 'UTF-8'); ?>" required>
                        </div>
                    </div>
                    <button type="submit">Save settings</button>
                </form>
            </div>
        </details>
    <?php endif; ?>

    <main class="attendance-person" id="attendancePerson" <?php echo $record ? '' : 'hidden'; ?>>
        <section class="attendance-photo-panel">
            <div class="attendance-photo-frame">
                <img id="attendeePhoto" alt="">
                <div class="attendance-photo-fallback" id="attendeePhotoFallback"></div>
                <div class="attendance-photo-glow"></div>
            </div>
        </section>

        <section class="attendance-info-panel">
            <div class="attendance-welcome"><?php echo htmlspecialchars($attendanceSettings['attendance_view_title']['value'], ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="attendance-event" id="attendeeEvent"></div>
            <div class="attendance-message"><?php echo htmlspecialchars($attendanceSettings['attendance_view_message']['value'], ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="attendance-divider"></div>
            <h1 class="attendance-name" id="attendeeName"></h1>
            <div class="attendance-designation" id="attendeeDesignation"></div>
            <div class="attendance-institution" id="attendeeInstitution"></div>
            <div class="attendance-location" id="attendeeLocation"></div>
            <div class="attendance-confirmation">
                <span class="attendance-checkmark" aria-hidden="true">✓</span>
                <div>
                    <strong>Check-in confirmed</strong>
                    <span id="attendeeCheckin"></span>
                </div>
            </div>
        </section>
    </main>

    <div class="attendance-waiting" id="attendanceWaiting" <?php echo $record ? 'hidden' : ''; ?>>
        <div class="attendance-waiting-mark"><span></span></div>
        <strong><?php echo !($attendanceEnabled ?? true) ? 'Attendance display is disabled' : 'Waiting for the next check-in'; ?></strong>
    </div>
</div>

<script>
    const initialAttendance = <?php echo json_encode($record, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES); ?>;
    const attendanceEndpoint = <?php echo json_encode(buildUrl('admin/attendance_view.php') . '?live=1'); ?>;
    const attendanceEnabled = <?php echo !empty($attendanceEnabled) ? 'true' : 'false'; ?>;
    const attendanceDurationMilliseconds = <?php echo max(0, min(3600, (int) $attendanceSettings['attendance_view_duration_seconds']['value'])) * 1000; ?>;
    const attendancePerson = document.getElementById('attendancePerson');
    const attendanceWaiting = document.getElementById('attendanceWaiting');
    const attendanceRefresh = document.getElementById('attendanceRefresh');
    const attendeePhoto = document.getElementById('attendeePhoto');
    const attendeePhotoFallback = document.getElementById('attendeePhotoFallback');
    const attendeeEvent = document.getElementById('attendeeEvent');
    const attendeeName = document.getElementById('attendeeName');
    const attendeeDesignation = document.getElementById('attendeeDesignation');
    const attendeeInstitution = document.getElementById('attendeeInstitution');
    const attendeeLocation = document.getElementById('attendeeLocation');
    const attendeeCheckin = document.getElementById('attendeeCheckin');
    let currentAttendanceId = 0;
    let requestInProgress = false;
    let attendanceDisplayTimeout = 0;

    function initials(name) {
        return String(name || 'Guest')
            .trim()
            .split(/\s+/)
            .slice(0, 2)
            .map(part => part.charAt(0).toUpperCase())
            .join('');
    }

    function formatCheckinTime(value) {
        if (!value) return 'Just now';
        const parsed = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(parsed.getTime())
            ? value
            : parsed.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
    }

    function renderAttendance(record, animate = true) {
        if (!record) {
            attendancePerson.hidden = true;
            attendanceWaiting.hidden = false;
            return;
        }

        currentAttendanceId = Number(record.attendance_id || 0);
        attendeeEvent.textContent = record.event_title || 'The Event';
        const displayName = [record.salutation, record.name].filter(Boolean).join(' ').trim();
        attendeeName.textContent = displayName || 'Guest';
        attendeeDesignation.textContent = record.designation || '';
        attendeeDesignation.hidden = !record.designation;
        attendeeInstitution.textContent = record.institution_name || '';
        attendeeInstitution.hidden = !record.institution_name;
        const location = [record.city, record.district].filter(Boolean).join(', ');
        attendeeLocation.textContent = location;
        attendeeLocation.hidden = !location;
        attendeeCheckin.textContent = formatCheckinTime(record.checked_in_at);
        attendeePhoto.alt = record.name ? 'Photograph of ' + record.name : 'Attendee photograph';
        attendeePhotoFallback.textContent = initials(record.name);

        if (record.photo_url) {
            attendeePhoto.src = record.photo_url;
            attendeePhoto.hidden = false;
            attendeePhotoFallback.hidden = true;
            attendeePhoto.onerror = () => {
                attendeePhoto.hidden = true;
                attendeePhotoFallback.hidden = false;
            };
        } else {
            attendeePhoto.removeAttribute('src');
            attendeePhoto.hidden = true;
            attendeePhotoFallback.hidden = false;
        }

        attendanceWaiting.hidden = true;
        attendancePerson.hidden = false;
        window.clearTimeout(attendanceDisplayTimeout);
        if (attendanceDurationMilliseconds > 0) {
            attendanceDisplayTimeout = window.setTimeout(() => {
                attendancePerson.hidden = true;
                attendanceWaiting.hidden = false;
            }, attendanceDurationMilliseconds);
        }
        if (animate) {
            attendancePerson.classList.remove('attendance-enter');
            void attendancePerson.offsetWidth;
            attendancePerson.classList.add('attendance-enter');
        }
    }

    async function refreshAttendance(force = false) {
        if (!attendanceEnabled || requestInProgress) return;
        requestInProgress = true;
        attendanceRefresh.classList.add('refreshing');
        try {
            const response = await fetch(attendanceEndpoint + '&_=' + Date.now(), { cache: 'no-store' });
            const data = await response.json();
            if (data && data.enabled === false) {
                currentAttendanceId = 0;
                attendancePerson.hidden = true;
                attendanceWaiting.hidden = false;
                return;
            }
            const nextRecord = data && data.record ? data.record : null;
            const nextId = Number(nextRecord?.attendance_id || 0);
            if (nextRecord && (force || nextId !== currentAttendanceId)) {
                renderAttendance(nextRecord, true);
            } else if (!nextRecord && !currentAttendanceId) {
                renderAttendance(null);
            }
        } catch (error) {
            // Keep the current attendee visible during a temporary network interruption.
        } finally {
            requestInProgress = false;
            attendanceRefresh.classList.remove('refreshing');
        }
    }

    attendanceRefresh.addEventListener('click', () => refreshAttendance(true));
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshAttendance();
    });

    if (initialAttendance) renderAttendance(initialAttendance, false);
    if (attendanceEnabled) window.setInterval(refreshAttendance, 1200);
</script>
<?php
$content = ob_get_clean();

renderAdminLayout('Attendance View', $content, [
    'current_path' => 'attendance_view',
    'page_heading' => '',
    'show_sidebar' => false,
    'show_footer' => false,
    'body_class' => 'attendance-view',
]);
