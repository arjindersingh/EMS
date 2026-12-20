<?php

require_once __DIR__ . '/settings_funcs.php';
require_once __DIR__ . '/registration_approval_funcs.php';
require_once __DIR__ . '/playback_funcs.php';
require_once __DIR__ . '/event_checkin_funcs.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/layout.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!($_SESSION['admin_authenticated'] ?? false)) {
    header('Location: ' . buildUrl('admin'));
    exit;
}

$pdo = null;
$events = [];
$selectedEventId = 0;
$searchTerm = '';
$searchResults = [];
$recentAttendance = [];
$approvedRegistrations = [];
$adminError = '';
$adminSuccess = '';
$checkinWhatsappTemplateName = '';
$announcement = '';
$checkedInName = '';
$checkinMode = '';
$checkedInRegistrationId = 0;
$lookupCandidate = null;
$checkedInAttendance = null;
$detailsCandidate = null;
$announcementConfig = [
    'enabled' => true,
    'style' => 'warm',
    'language' => 'en-IN',
    'gender' => 'female',
    'rate' => 0.9,
    'pitch' => 1,
];
$playbackConfig = [
    'enabled' => false,
    'volume' => 0.35,
    'shuffle' => false,
    'repeat' => true,
    'fadeSeconds' => 1.5,
    'tracks' => [],
];

try {
    $pdo = createDbConnection();
    ensureSettingsTable($pdo);
    $checkinWhatsappTemplateName = trim((string) getSettingValue($pdo, 'checkin_whatsapp_template_name', ''));
    ensureCheckinAnnouncementSettings($pdo);
    ensurePlaybackSettings($pdo);
    ensureRegistrationApprovalStorage($pdo);
    ensureEventAttendanceTable($pdo);
    ensureEventAttendanceColumns($pdo);
    $announcementConfig = getCheckinAnnouncementConfig($pdo);
    $playbackConfig = getPlaybackConfig($pdo);
    $events = getAllEvents($pdo);
} catch (PDOException $exception) {
    $adminError = 'Database connection failed: ' . $exception->getMessage();
}

if (!empty($events) && $selectedEventId === 0) {
    $selectedEventId = (int) ($events[0]['event_id'] ?? 0);
}

if (isset($_GET['event']) && $pdo !== null) {
    $selectedEventId = (int) $_GET['event'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedEventId = (int) ($_POST['event_id'] ?? $selectedEventId);
    $searchTerm = trim((string) ($_POST['search_term'] ?? ''));
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_announcement_settings' && $pdo !== null) {
        $style = (string) ($_POST['announcement_style'] ?? 'warm');
        $language = (string) ($_POST['announcement_language'] ?? 'en-IN');
        $gender = (string) ($_POST['announcement_gender'] ?? 'female');
        $rate = max(0.5, min(2, (float) ($_POST['announcement_rate'] ?? 0.9)));
        $pitch = max(0, min(2, (float) ($_POST['announcement_pitch'] ?? 1)));
        $allowedStyles = ['warm', 'formal', 'concise', 'celebratory'];
        $allowedLanguages = ['en-IN', 'hi-IN', 'en-GB', 'en-US'];
        $allowedGenders = ['female', 'male', 'any'];

        foreach ([
            ['checkin_announcement_enabled', 'boolean', isset($_POST['announcement_enabled']) ? '1' : '0'],
            ['checkin_announcement_style', 'text', in_array($style, $allowedStyles, true) ? $style : 'warm'],
            ['checkin_announcement_language', 'text', in_array($language, $allowedLanguages, true) ? $language : 'en-IN'],
            ['checkin_announcement_gender', 'text', in_array($gender, $allowedGenders, true) ? $gender : 'female'],
            ['checkin_announcement_rate', 'number', (string) $rate],
            ['checkin_announcement_pitch', 'number', (string) $pitch],
        ] as [$name, $type, $value]) {
            $existing = getSettingByName($pdo, $name);
            saveSetting($pdo, [
                'setting_id' => (int) ($existing['setting_id'] ?? 0),
                'setting_name' => $name,
                'setting_type' => $type,
                'setting_value' => $value,
                'setting_description' => (string) ($existing['setting_description'] ?? ''),
            ]);
        }
        $announcementConfig = getCheckinAnnouncementConfig($pdo);
        $adminSuccess = 'Announcement preferences saved.';
    } elseif ($action === 'save_checkin_whatsapp_template' && $pdo !== null) {
        $templateName = $_POST['checkin_whatsapp_template_name'] ?? '';
        if (!is_string($templateName)) {
            $adminError = 'Enter a valid WhatsApp template name.';
        } elseif (strlen(trim($templateName)) > 255) {
            $adminError = 'The WhatsApp template name must be 255 characters or fewer.';
        } else {
            $templateName = trim($templateName);
            $existing = getSettingByName($pdo, 'checkin_whatsapp_template_name');
            saveSetting($pdo, [
                'setting_id' => (int) ($existing['setting_id'] ?? 0),
                'setting_name' => 'checkin_whatsapp_template_name',
                'setting_type' => 'text',
                'setting_value' => $templateName,
                'setting_description' => 'Approved WhatsApp template name used for check-in messages.',
            ]);
            $checkinWhatsappTemplateName = $templateName;
            $adminSuccess = 'Check-in WhatsApp template saved.';
        }
    } elseif ($action === 'search_candidates' && $selectedEventId > 0 && $pdo !== null) {
        $searchResults = findRegistrationsByName($pdo, $selectedEventId, $searchTerm);
        if ($searchResults === []) {
            $adminError = 'No candidate matched your search.';
        } else {
            $adminSuccess = 'Found ' . count($searchResults) . ' matching candidate(s).';
        }
    } elseif ($action === 'lookup_checkin_code' && $selectedEventId > 0 && $pdo !== null) {
        $registration = getApprovedRegistrationByPassCode(
            $pdo,
            $selectedEventId,
            (string) ($_POST['checkin_code'] ?? '')
        );
        if ($registration) {
            $lookupCandidate = $registration;
            $adminSuccess = 'Registered candidate found.';
        } else {
            $adminError = 'No approved candidate matched this check-in code for the selected event.';
        }
    } elseif (in_array($action, ['mark_manual', 'mark_checkin_code', 'mark_qr'], true) && $selectedEventId > 0 && $pdo !== null) {
        $scanData = $action === 'mark_qr' ? parseQrPayload(trim((string) ($_POST['qr_payload'] ?? ''))) : [];
        $registrationId = $action === 'mark_qr'
            ? (int) ($scanData['registration_id'] ?? 0)
            : (int) ($_POST['registration_id'] ?? 0);
        $eventIdFromScan = (int) ($scanData['event_id'] ?? 0);
        $eventIdToUse = $eventIdFromScan > 0 ? $eventIdFromScan : $selectedEventId;
        $registration = $registrationId > 0 ? getRegistrationById($pdo, $registrationId) : null;
        $event = getEventById($pdo, $eventIdToUse);

        if (!$registration || !$event || (int) $registration['event_id'] !== $eventIdToUse
            || (string) ($registration['approval_status'] ?? '') !== 'approved') {
            $adminError = $action === 'mark_qr'
                ? 'The QR code does not belong to an approved registration for this event.'
                : 'Only an approved registration for the selected event can be checked in.';
        } elseif (!isAjaxRequest()) {
            $adminError = 'JavaScript is required to complete the check-in details.';
        } elseif (($_POST['details_confirmed'] ?? '') !== '1') {
            if (getAttendanceRecord($pdo, $eventIdToUse, $registrationId)) {
                $adminError = 'This candidate is already checked in.';
            } else {
                $detailsCandidate = [
                    'registration_id' => $registrationId,
                    'event_id' => $eventIdToUse,
                    'event_title' => $event['event_title'],
                    'name' => $registration['name'],
                    'designation' => $registration['designation'],
                    'institution_name' => $registration['institution_name'],
                    'mobile' => $registration['mobile'],
                    'official_email' => $registration['official_email'],
                ];
                $adminSuccess = 'Enter the check-in details to complete attendance.';
            }
        } else {
            $accompanistCount = parseCheckinAccompanistCount($_POST['accompanist_count'] ?? null);
            if ($accompanistCount === null) {
                $adminError = 'Enter a valid non-negative whole number of accompanists.';
            } else {
                $checkinMode = $action === 'mark_qr' ? 'qr' : ($action === 'mark_checkin_code' ? 'Check in Code' : 'manual');
                $announcement = buildWelcomeAnnouncement($pdo, $registration, $event);
                $adminUserId = isset($_SESSION['admin_user_id']) ? (int) $_SESSION['admin_user_id'] : null;
                $adminUserName = (string) ($_SESSION['admin_name'] ?? $_SESSION['admin_username'] ?? 'admin');
                $result = recordAttendance($pdo, $eventIdToUse, $registrationId, $checkinMode, $adminUserId, $adminUserName, $announcement, $accompanistCount);
                $checkedInName = trim((string) ($registration['name'] ?? ''));
                $checkedInRegistrationId = $registrationId;
                $checkedInAttendance = $result['attendance'] ?? null;
                if ($result['success']) {
                    $adminSuccess = 'Checked in ' . $checkedInName . '.';
                } else {
                    $announcement = '';
                    $adminError = $result['message'] ?? 'Unable to mark attendance.';
                }
            }
        }
    }

    if ($selectedEventId > 0 && $pdo !== null) {
        $recentAttendance = getRecentAttendance($pdo, $selectedEventId);
    }

    if (isAjaxRequest()) {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => $adminError === '' && $adminSuccess !== '',
            'message' => $adminSuccess !== '' ? $adminSuccess : $adminError,
            'announcement' => $announcement,
            'name' => $checkedInName,
            'mode' => $checkinMode,
            'registration_id' => $checkedInRegistrationId,
            'candidate' => $lookupCandidate,
            'details_candidate' => $detailsCandidate,
            'attendance' => $checkedInAttendance,
        ]);
        exit;
    }
}

if ($selectedEventId > 0 && $pdo !== null) {
    $recentAttendance = getRecentAttendance($pdo, $selectedEventId);
    $approvedRegistrations = getApprovedRegistrationsForCheckin($pdo, $selectedEventId);
}
ob_start();
?>
<section id="checkinDetailsScreen" class="card checkin-details-screen" aria-labelledby="checkinDetailsHeading" hidden>
    <h2 id="checkinDetailsHeading" tabindex="-1">Confirm check-in details</h2>
    <p>Attendance is recorded when you save these details.</p>
    <div class="checkin-details-grid">
        <div><span>Name</span><strong data-details-field="name"></strong></div>
        <div><span>Event</span><strong data-details-field="event_title"></strong></div>
        <div><span>Designation</span><strong data-details-field="designation"></strong></div>
        <div><span>Institution</span><strong data-details-field="institution_name"></strong></div>
        <div><span>Mobile</span><strong data-details-field="mobile"></strong></div>
        <div><span>Email</span><strong data-details-field="official_email"></strong></div>
        <div><span>Registration ID</span><strong data-details-field="registration_id"></strong></div>
    </div>
    <form id="checkinDetailsForm">
        <label for="accompanistCount">Number of accompanists</label>
        <p class="muted">Count people accompanying the main invitee, not the invitee.</p>
        <input id="accompanistCount" name="accompanist_count" type="number" min="0" max="2147483647" step="1" value="0" required>
        <p id="checkinDetailsError" class="alert error" role="alert" hidden></p>
        <div class="actions">
            <button type="submit">Save and complete check-in</button>
            <button type="button" id="cancelCheckinDetails" class="button-secondary">Cancel</button>
        </div>
    </form>
</section>
<div class="card" id="checkinMain">
        <?php if ($adminError !== ''): ?><div class="alert error"><?php echo htmlspecialchars($adminError, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <?php if ($adminSuccess !== ''): ?><div class="alert success"><?php echo htmlspecialchars($adminSuccess, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

    <form method="get" class="actions checkin-event-form">
        <table class="checkin-event-table">
            <tr>
                <td class="checkin-instructions">
                    Scan QR code, search by name, mark attendance, and send a check-in message.
                </td>
                <th>
                    <label for="event_id">Select event</label>
                </th>
                <td class="checkin-event-select">
                    <select id="event_id" name="event" onchange="this.form.submit()">
                        <?php foreach ($events as $event): ?>
                            <option value="<?php echo (int) $event['event_id']; ?>" <?php echo (int) $event['event_id'] === $selectedEventId ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) ($event['event_title'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
            </tr>
        </table>
    </form>

    <details class="checkin-announcement-settings">
        <summary>Check-in message and announcement settings</summary>
        <form method="post" class="announcement-settings-form">
            <input type="hidden" name="action" value="save_announcement_settings">
            <input type="hidden" name="event_id" value="<?php echo (int) $selectedEventId; ?>">
            <label class="announcement-toggle">
                <input type="checkbox" name="announcement_enabled" value="1" <?php echo !empty($announcementConfig['enabled']) ? 'checked' : ''; ?>>
                Speak after check-in
            </label>
            <label>Message
                <select name="announcement_style" id="announcementStyle">
                    <?php foreach (['warm' => 'Warm welcome', 'formal' => 'Formal confirmation', 'concise' => 'Short and concise', 'celebratory' => 'Celebratory welcome'] as $value => $label): ?>
                        <option value="<?php echo $value; ?>" <?php echo $announcementConfig['style'] === $value ? 'selected' : ''; ?>><?php echo $label; ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Accent / language
                <select name="announcement_language" id="announcementLanguage">
                    <option value="en-IN" <?php echo $announcementConfig['language'] === 'en-IN' ? 'selected' : ''; ?>>Indian English</option>
                    <option value="hi-IN" <?php echo $announcementConfig['language'] === 'hi-IN' ? 'selected' : ''; ?>>Hindi (India)</option>
                    <option value="en-GB" <?php echo $announcementConfig['language'] === 'en-GB' ? 'selected' : ''; ?>>British English</option>
                    <option value="en-US" <?php echo $announcementConfig['language'] === 'en-US' ? 'selected' : ''; ?>>American English</option>
                </select>
            </label>
            <label>Voice preference
                <select name="announcement_gender" id="announcementGender">
                    <option value="female" <?php echo $announcementConfig['gender'] === 'female' ? 'selected' : ''; ?>>Female</option>
                    <option value="male" <?php echo $announcementConfig['gender'] === 'male' ? 'selected' : ''; ?>>Male</option>
                    <option value="any" <?php echo $announcementConfig['gender'] === 'any' ? 'selected' : ''; ?>>Any available</option>
                </select>
            </label>
            <label>Speed
                <input name="announcement_rate" id="announcementRate" type="number" min="0.5" max="2" step="0.1" value="<?php echo htmlspecialchars((string) $announcementConfig['rate'], ENT_QUOTES, 'UTF-8'); ?>">
            </label>
            <label>Pitch
                <input name="announcement_pitch" id="announcementPitch" type="number" min="0" max="2" step="0.1" value="<?php echo htmlspecialchars((string) $announcementConfig['pitch'], ENT_QUOTES, 'UTF-8'); ?>">
            </label>
            <div class="announcement-actions">
                <button type="button" id="previewAnnouncementBtn" class="button-secondary">Preview voice</button>
                <button type="submit">Save settings</button>
            </div>
        </form>
        <p class="muted announcement-note">Voice availability depends on the browser and device. The closest matching installed voice is used.</p>
        <form method="post" class="announcement-settings-form">
            <input type="hidden" name="action" value="save_checkin_whatsapp_template">
            <input type="hidden" name="event_id" value="<?php echo (int) $selectedEventId; ?>">
            <label for="checkin-whatsapp-template">WhatsApp template name</label>
            <input id="checkin-whatsapp-template" name="checkin_whatsapp_template_name" type="text" maxlength="255" value="<?php echo htmlspecialchars($checkinWhatsappTemplateName, ENT_QUOTES, 'UTF-8'); ?>">
            <small>Used for check-in WhatsApp messages. Leave blank to use the generated check-in message.</small>
            <button type="submit">Save WhatsApp template</button>
        </form>
    </details>

    <div class="actions checkin-playback-actions">
        <button type="button" id="startPlaybackBtn" class="button-secondary" <?php echo (!$playbackConfig['enabled'] || empty($playbackConfig['tracks'])) ? 'disabled title="Enable playback and select at least one track in dPlayback first"' : ''; ?>>Start background music</button>
        <button type="button" id="stopPlaybackBtn" class="button-secondary" disabled>Stop background music</button>
    </div>

    <div class="checkin-tabs" role="tablist" aria-label="Check-in methods">
        <button type="button" class="checkin-tab active" id="qr-tab" role="tab" aria-selected="true" aria-controls="qr-checkin-panel" data-checkin-tab="qr-checkin-panel">1. QR Check-in</button>
        <button type="button" class="checkin-tab" id="manual-tab" role="tab" aria-selected="false" aria-controls="manual-checkin-panel" data-checkin-tab="manual-checkin-panel">2. Manual Check-in</button>
        <button type="button" class="checkin-tab" id="code-tab" role="tab" aria-selected="false" aria-controls="code-checkin-panel" data-checkin-tab="code-checkin-panel">3. Check-in Code</button>
    </div>

    <div class="checkin-tab-panel" id="code-checkin-panel" role="tabpanel" aria-labelledby="code-tab" hidden>
        <div class="panel">
            <div class="manual-checkin-heading">
                <div>
                    <h2>Check in with registration code</h2>
                    <p class="muted">Enter the candidate's unique five-digit Pass Code from their Event Pass email.</p>
                </div>
                <form id="checkinCodeLookupForm" class="manual-checkin-search">
                    <input type="hidden" name="action" value="lookup_checkin_code">
                    <input type="hidden" name="event_id" value="<?php echo (int) $selectedEventId; ?>">
                    <label for="checkinCodeInput"><span>Check-in code</span></label>
                    <div class="checkin-code-entry">
                        <input id="checkinCodeInput" name="checkin_code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{5}" maxlength="5" placeholder="Enter 5-digit Pass Code" required>
                        <button type="submit">Find candidate</button>
                    </div>
                </form>
            </div>

            <div id="checkinCodeResult" class="checkin-code-result" hidden>
                <h3>Registered candidate</h3>
                <div class="checkin-code-details">
                    <div><span>Name</span><strong data-candidate-field="name"></strong></div>
                    <div><span>Designation</span><strong data-candidate-field="designation"></strong></div>
                    <div><span>Institution</span><strong data-candidate-field="institution_name"></strong></div>
                    <div><span>Mobile</span><strong data-candidate-field="mobile"></strong></div>
                    <div><span>Email</span><strong data-candidate-field="official_email"></strong></div>
                    <div><span>Registration ID</span><strong data-candidate-field="registration_id"></strong></div>
                </div>
                <form id="checkinCodeConfirmForm" method="post">
                    <input type="hidden" name="action" value="mark_checkin_code">
                    <input type="hidden" name="event_id" value="<?php echo (int) $selectedEventId; ?>">
                    <input type="hidden" id="checkinCodeRegistrationId" name="registration_id" value="">
                    <button type="submit">Check in candidate</button>
                </form>
            </div>
        </div>
    </div>

    <div class="checkin-tab-panel active" id="qr-checkin-panel" role="tabpanel" aria-labelledby="qr-tab">
        <div class="panel">
            <div class="checkin-camera-heading">
                <h2>Scan registration QR code</h2>
                <div class="actions">
                    <button type="button" id="startCameraBtn">Start camera</button>
                    <button type="button" id="stopCameraBtn">Stop camera</button>
                </div>
            </div>
            <video id="video" class="video-frame" width="360" height="203" autoplay playsinline muted></video>
            <canvas id="canvas" hidden></canvas>
            <form id="qrForm" method="post">
                <input type="hidden" name="action" value="mark_qr">
                <input type="hidden" name="event_id" value="<?php echo (int) $selectedEventId; ?>">
                <input type="hidden" id="qr_payload" name="qr_payload" value="">
            </form>
        </div>
    </div>

    <div class="checkin-tab-panel" id="manual-checkin-panel" role="tabpanel" aria-labelledby="manual-tab" hidden>
        <div class="panel">
            <div class="manual-checkin-heading">
                <div>
                    <h2>Approved registrations</h2>
                    <p class="muted">Search the list and check in an approved participant.</p>
                </div>
                <label class="manual-checkin-search" for="manualCheckinSearch">
                    <span>Search registrations</span>
                    <input id="manualCheckinSearch" type="search" placeholder="Type a name, institution, mobile, or email">
                </label>
            </div>

            <div class="table-responsive">
                <table class="manual-checkin-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Designation</th>
                            <th>Institution</th>
                            <th>Mobile</th>
                            <th>Email</th>
                            <th>Status / Action</th>
                        </tr>
                    </thead>
                    <tbody id="manualCheckinRows">
                        <?php foreach ($approvedRegistrations as $candidate): ?>
                            <?php
                            $isCheckedIn = !empty($candidate['checked_in_at']);
                            $searchText = strtolower(implode(' ', [
                                (string) ($candidate['name'] ?? ''),
                                (string) ($candidate['designation'] ?? ''),
                                (string) ($candidate['institution_name'] ?? ''),
                                (string) ($candidate['mobile'] ?? ''),
                                (string) ($candidate['official_email'] ?? ''),
                            ]));
                            ?>
                            <tr data-registration-id="<?php echo (int) $candidate['registration_id']; ?>" data-search="<?php echo htmlspecialchars($searchText, ENT_QUOTES, 'UTF-8'); ?>">
                                <td><?php echo htmlspecialchars((string) ($candidate['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars((string) ($candidate['designation'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars((string) ($candidate['institution_name'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars((string) ($candidate['mobile'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars((string) ($candidate['official_email'] ?: '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="manual-checkin-action">
                                    <?php if ($isCheckedIn): ?>
                                        <?php $savedMode = (string) ($candidate['checkin_mode'] ?? 'manual'); ?>
                                        <span class="checkin-complete">Checked in via <?php echo $savedMode === 'qr' ? 'QR' : ($savedMode === 'Check in Code' ? 'Check-in Code' : 'Manual'); ?></span>
                                    <?php else: ?>
                                        <form method="post" class="manual-checkin-form">
                                    <input type="hidden" name="action" value="mark_manual">
                                    <input type="hidden" name="event_id" value="<?php echo (int) $selectedEventId; ?>">
                                    <input type="hidden" name="registration_id" value="<?php echo (int) $candidate['registration_id']; ?>">
                                            <button type="submit">Check in</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if (empty($approvedRegistrations)): ?>
                    <p class="muted">No approved registrations are available for this event.</p>
                <?php endif; ?>
                <p id="manualCheckinEmpty" class="muted" hidden>No registrations match your search.</p>
            </div>
        </div>
    </div>

    <div class="panel checkin-status-panel">
        <h2>Check-in status</h2>
        <div id="statusBox" class="result info" role="status" aria-live="polite" aria-atomic="true">
            <span class="status-icon" aria-hidden="true">●</span>
            <span class="status-message">Waiting for a QR scan, manual check-in, or check-in code.</span>
        </div>
    </div>

    <div class="panel" style="margin-top: 1rem;">
        <h2>Recent check-ins</h2>
            <table id="recentCheckinsTable" <?php echo empty($recentAttendance) ? 'hidden' : ''; ?>>
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Mode</th>
                        <th>Checked in</th>
                        <th>WhatsApp</th>
                    </tr>
                </thead>
                <tbody id="recentCheckinsBody">
                    <?php foreach ($recentAttendance as $attendance): ?>
                        <tr data-attendance-id="<?php echo (int) ($attendance['attendance_id'] ?? 0); ?>">
                            <td><?php echo htmlspecialchars((string) ($attendance['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) ($attendance['mode'] ?? 'qr'), ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo htmlspecialchars((string) ($attendance['checked_in_at'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo (int) ($attendance['whatsapp_sent'] ?? 0) === 1 ? 'Sent' : 'Not sent'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p id="recentCheckinsEmpty" class="muted" <?php echo !empty($recentAttendance) ? 'hidden' : ''; ?>>No check-ins yet for this event.</p>
    </div>
</div>
<audio id="checkinBackgroundAudio" preload="auto" aria-hidden="true"></audio>
<script src="<?php echo htmlspecialchars(buildUrl('assets/js/jsQR.min.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
<script>
    if (typeof jsQR !== 'function') {
        document.write('<script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.min.js"><\/script>');
    }
</script>
<script>
    const playbackConfig = <?php echo json_encode($playbackConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES); ?>;
    const video = document.getElementById('video');
    const canvas = document.getElementById('canvas');
    const ctx = canvas.getContext('2d');
    const qrPayloadInput = document.getElementById('qr_payload');
    const qrForm = document.getElementById('qrForm');
    const statusBox = document.getElementById('statusBox');
    const startCameraBtn = document.getElementById('startCameraBtn');
    const stopCameraBtn = document.getElementById('stopCameraBtn');
    const checkinTabs = document.querySelectorAll('[data-checkin-tab]');
    const checkinPanels = document.querySelectorAll('.checkin-tab-panel');
    const manualSearch = document.getElementById('manualCheckinSearch');
    const manualRows = document.querySelectorAll('#manualCheckinRows tr');
    const manualEmpty = document.getElementById('manualCheckinEmpty');
    const checkinCodeInput = document.getElementById('checkinCodeInput');
    const checkinCodeLookupForm = document.getElementById('checkinCodeLookupForm');
    const checkinCodeConfirmForm = document.getElementById('checkinCodeConfirmForm');
    const checkinCodeResult = document.getElementById('checkinCodeResult');
    const checkinCodeRegistrationId = document.getElementById('checkinCodeRegistrationId');
    const checkinMain = document.getElementById('checkinMain');
    const detailsScreen = document.getElementById('checkinDetailsScreen');
    const detailsForm = document.getElementById('checkinDetailsForm');
    const detailsHeading = document.getElementById('checkinDetailsHeading');
    const detailsError = document.getElementById('checkinDetailsError');
    const cancelDetailsBtn = document.getElementById('cancelCheckinDetails');
    const announcementEnabled = document.querySelector('[name="announcement_enabled"]');
    const announcementLanguage = document.getElementById('announcementLanguage');
    const announcementGender = document.getElementById('announcementGender');
    const announcementRate = document.getElementById('announcementRate');
    const announcementPitch = document.getElementById('announcementPitch');
    const previewAnnouncementBtn = document.getElementById('previewAnnouncementBtn');
    const recentCheckinsTable = document.getElementById('recentCheckinsTable');
    const recentCheckinsBody = document.getElementById('recentCheckinsBody');
    const recentCheckinsEmpty = document.getElementById('recentCheckinsEmpty');
    const backgroundAudio = document.getElementById('checkinBackgroundAudio');
    const startPlaybackBtn = document.getElementById('startPlaybackBtn');
    const stopPlaybackBtn = document.getElementById('stopPlaybackBtn');
    let stream = null;
    let scanning = false;
    let scanFrame = null;
    let lastScanAt = 0;
    let statusTypingTimer = null;
    let playbackIndex = 0;
    let playbackFadeTimer = null;
    let announcementSequence = 0;
    let playbackPausedForAnnouncement = false;
    let pendingCheckin = null;
    let preparingCheckin = false;
    let resumeCamera = false;
    let qrRequestInFlight = false;

    function playbackTracks() {
        const tracks = Array.isArray(playbackConfig.tracks) ? [...playbackConfig.tracks] : [];
        if (playbackConfig.shuffle) {
            for (let index = tracks.length - 1; index > 0; index--) {
                const swapIndex = Math.floor(Math.random() * (index + 1));
                [tracks[index], tracks[swapIndex]] = [tracks[swapIndex], tracks[index]];
            }
        }
        return tracks;
    }

    const activePlaybackTracks = playbackTracks();

    function fadePlaybackTo(targetVolume) {
        window.clearInterval(playbackFadeTimer);
        const target = Math.max(0, Math.min(1, targetVolume));
        const seconds = Math.max(0, Number(playbackConfig.fadeSeconds || 0));
        if (!seconds) {
            backgroundAudio.volume = target;
            return;
        }
        const start = backgroundAudio.volume;
        const steps = Math.max(1, Math.round(seconds * 20));
        let step = 0;
        playbackFadeTimer = window.setInterval(() => {
            step++;
            backgroundAudio.volume = start + ((target - start) * step / steps);
            if (step >= steps) window.clearInterval(playbackFadeTimer);
        }, 50);
    }

    async function startBackgroundPlayback() {
        if (!playbackConfig.enabled || !activePlaybackTracks.length || playbackPausedForAnnouncement) return;
        if (!backgroundAudio.src) {
            backgroundAudio.src = activePlaybackTracks[playbackIndex].url;
            backgroundAudio.load();
        }
        backgroundAudio.volume = 0;
        try {
            await backgroundAudio.play();
            fadePlaybackTo(Number(playbackConfig.volume ?? 0.35));
            if (startPlaybackBtn) startPlaybackBtn.disabled = true;
            if (stopPlaybackBtn) stopPlaybackBtn.disabled = false;
        } catch (error) {
            const message = error && error.message ? error.message : 'The browser could not start this audio file.';
            setStatus('Background music could not start: ' + message, 'error');
        }
    }

    function stopBackgroundPlayback() {
        window.clearInterval(playbackFadeTimer);
        backgroundAudio.pause();
        backgroundAudio.currentTime = 0;
        if (startPlaybackBtn) startPlaybackBtn.disabled = false;
        if (stopPlaybackBtn) stopPlaybackBtn.disabled = true;
    }

    backgroundAudio.addEventListener('ended', () => {
        if (!activePlaybackTracks.length) return;
        playbackIndex++;
        if (playbackIndex >= activePlaybackTracks.length) {
            if (!playbackConfig.repeat) return;
            playbackIndex = 0;
        }
        backgroundAudio.src = activePlaybackTracks[playbackIndex].url;
        startBackgroundPlayback();
    });

    backgroundAudio.addEventListener('error', () => {
        const mediaError = backgroundAudio.error;
        const reason = mediaError ? {
            1: 'the request was aborted',
            2: 'a network error occurred',
            3: 'the audio file could not be decoded',
            4: 'this audio format is not supported',
        }[mediaError.code] : 'an unknown media error occurred';
        setStatus('Background music failed: ' + reason + '.', 'error');
        if (startPlaybackBtn) startPlaybackBtn.disabled = false;
        if (stopPlaybackBtn) stopPlaybackBtn.disabled = true;
    });

    function pausePlaybackForAnnouncement() {
        window.clearInterval(playbackFadeTimer);
        playbackPausedForAnnouncement = playbackPausedForAnnouncement || !backgroundAudio.paused;
        backgroundAudio.pause();
    }

    function resumePlaybackAfterAnnouncement(sequence) {
        if (sequence !== announcementSequence) return;
        if (playbackPausedForAnnouncement) {
            playbackPausedForAnnouncement = false;
            startBackgroundPlayback();
        }
    }

    function setStatus(message, type = 'info') {
        window.clearInterval(statusTypingTimer);
        const normalizedType = type === 'error' || type === 'success' ? type : 'info';
        const icon = statusBox.querySelector('.status-icon');
        const messageElement = statusBox.querySelector('.status-message');
        statusBox.classList.remove('info', 'error', 'success', 'status-pop');
        statusBox.classList.add(normalizedType);
        icon.textContent = normalizedType === 'success' ? '✓' : (normalizedType === 'error' ? '!' : '●');
        messageElement.textContent = '';
        statusBox.classList.add('typing');
        void statusBox.offsetWidth;
        statusBox.classList.add('status-pop');

        const text = String(message || '');
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            messageElement.textContent = text;
            statusBox.classList.remove('typing');
            return;
        }
        let position = 0;
        const chunkSize = text.length > 140 ? 4 : (text.length > 70 ? 2 : 1);
        statusTypingTimer = window.setInterval(() => {
            position = Math.min(text.length, position + chunkSize);
            messageElement.textContent = text.slice(0, position);
            if (position >= text.length) {
                window.clearInterval(statusTypingTimer);
                statusBox.classList.remove('typing');
            }
        }, 18);
    }

    function markRegistrationCheckedIn(registrationId, mode) {
        const row = document.querySelector('#manualCheckinRows tr[data-registration-id="' + registrationId + '"]');
        const actionCell = row?.querySelector('.manual-checkin-action');
        if (actionCell) {
            const displayMode = mode === 'qr' ? 'QR' : (mode === 'Check in Code' ? 'Check-in Code' : 'Manual');
            actionCell.innerHTML = '<span class="checkin-complete">Checked in via ' + displayMode + '</span>';
        }
    }

    function addRecentCheckin(data) {
        const attendance = data.attendance;
        if (!attendance || !recentCheckinsBody) return;
        const attendanceId = String(attendance.attendance_id || '');
        if (attendanceId && recentCheckinsBody.querySelector('[data-attendance-id="' + attendanceId + '"]')) return;

        const row = document.createElement('tr');
        row.dataset.attendanceId = attendanceId;
        [
            data.name || '—',
            attendance.mode || data.mode || '—',
            attendance.checked_in_at || 'Just now',
            Number(attendance.whatsapp_sent || 0) === 1 ? 'Sent' : 'Not sent'
        ].forEach(value => {
            const cell = document.createElement('td');
            cell.textContent = value;
            row.appendChild(cell);
        });
        recentCheckinsBody.prepend(row);
        while (recentCheckinsBody.rows.length > 20) {
            recentCheckinsBody.deleteRow(-1);
        }
        if (recentCheckinsTable) recentCheckinsTable.hidden = false;
        if (recentCheckinsEmpty) recentCheckinsEmpty.hidden = true;
    }

    function selectAnnouncementVoice(language, gender) {
        const voices = window.speechSynthesis?.getVoices() || [];
        if (!voices.length) return null;
        const languagePrefix = language.toLowerCase().split('-')[0];
        const genderHints = gender === 'female'
            ? ['female', 'woman', 'neerja', 'heera', 'kalpana', 'veena']
            : ['male', 'man', 'prabhat', 'ravi', 'madhur'];
        const exactLanguage = voices.filter(voice => voice.lang.toLowerCase() === language.toLowerCase());
        const relatedLanguage = voices.filter(voice => voice.lang.toLowerCase().startsWith(languagePrefix));
        const candidates = exactLanguage.length ? exactLanguage : (relatedLanguage.length ? relatedLanguage : voices);
        if (gender !== 'any') {
            const genderMatch = candidates.find(voice =>
                genderHints.some(hint => voice.name.toLowerCase().includes(hint))
            );
            if (genderMatch) return genderMatch;
        }
        return candidates[0] || null;
    }

    function speakAnnouncement(message, force = false) {
        if (!message || !('speechSynthesis' in window) || (!force && !announcementEnabled?.checked)) return;
        const sequence = ++announcementSequence;
        pausePlaybackForAnnouncement();
        const language = announcementLanguage?.value || 'en-IN';
        const utterance = new SpeechSynthesisUtterance(message);
        utterance.lang = language;
        utterance.rate = Math.max(0.5, Math.min(2, Number(announcementRate?.value || 0.9)));
        utterance.pitch = Math.max(0, Math.min(2, Number(announcementPitch?.value || 1)));
        const voice = selectAnnouncementVoice(language, announcementGender?.value || 'female');
        if (voice) utterance.voice = voice;
        utterance.onend = () => resumePlaybackAfterAnnouncement(sequence);
        utterance.onerror = () => resumePlaybackAfterAnnouncement(sequence);
        window.speechSynthesis.cancel();
        window.speechSynthesis.speak(utterance);
    }

    previewAnnouncementBtn?.addEventListener('click', () => {
        speakAnnouncement('Welcome! Your attendance has been confirmed. We are delighted to have you with us.', true);
    });

    startPlaybackBtn?.addEventListener('click', startBackgroundPlayback);
    stopPlaybackBtn?.addEventListener('click', stopBackgroundPlayback);

    ['pointerdown', 'keydown', 'touchstart'].forEach(eventName => {
        document.addEventListener(eventName, startBackgroundPlayback, { once: true, passive: true });
    });
    startBackgroundPlayback();

    async function startCamera() {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            setStatus('Camera access is not available in this browser.');
            return;
        }

        if (stream) {
            stream.getTracks().forEach(track => track.stop());
        }

        try {
            stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: { ideal: 'environment' },
                    width: { ideal: 1280 },
                    height: { ideal: 720 }
                }
            });
        } catch (error) {
            try {
                stream = await navigator.mediaDevices.getUserMedia({
                    video: {
                        width: { ideal: 1280 },
                        height: { ideal: 720 }
                    }
                });
            } catch (fallbackError) {
                const message = fallbackError && fallbackError.message ? fallbackError.message : 'Camera access was denied or unavailable.';
                const secureMessage = window.isSecureContext ? '' : ' Note: Camera access requires HTTPS or localhost in many browsers.';
                setStatus('Camera failed to start: ' + message + secureMessage);
                return;
            }
        }

        try {
            video.srcObject = stream;
            video.setAttribute('playsinline', 'true');
            await video.play();
            scanning = true;
            setStatus('Camera is ready. Point it at a QR code.');
            if (typeof jsQR !== 'function') {
                scanning = false;
                setStatus('QR decode library is not loaded.');
                return;
            }
            scanLoop();
        } catch (error) {
            const message = error && error.message ? error.message : 'Camera playback failed.';
            setStatus('Camera playback failed: ' + message);
        }
    }

    function stopCamera() {
        scanning = false;
        if (scanFrame !== null) {
            cancelAnimationFrame(scanFrame);
            scanFrame = null;
        }
        if (stream) {
            stream.getTracks().forEach(track => track.stop());
            stream = null;
        }
        if (video.srcObject) {
            video.srcObject = null;
        }
        setStatus('Camera stopped.');
    }

    function scanLoop() {
        if (!scanning) {
            return;
        }

        if (video.readyState >= video.HAVE_ENOUGH_DATA && video.videoWidth > 0 && video.videoHeight > 0) {
            const maxWidth = 640;
            const maxHeight = 480;
            const ratio = Math.min(maxWidth / video.videoWidth, maxHeight / video.videoHeight, 1);
            const scanWidth = Math.floor(video.videoWidth * ratio);
            const scanHeight = Math.floor(video.videoHeight * ratio);
            canvas.width = scanWidth;
            canvas.height = scanHeight;
            ctx.drawImage(video, 0, 0, scanWidth, scanHeight);
            const imageData = ctx.getImageData(0, 0, scanWidth, scanHeight);
            const code = jsQR(imageData.data, imageData.width, imageData.height);
            if (code && !qrRequestInFlight && Date.now() - lastScanAt > 1500) {
                lastScanAt = Date.now();
                qrPayloadInput.value = code.data;
                setStatus('QR scanned. Finding registration...');
                submitQrForm();
            }
        }

        scanFrame = requestAnimationFrame(scanLoop);
    }

    async function sendCheckinRequest(params) {
        const response = await fetch(window.location.href, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: params
        });
        let data;
        try {
            data = await response.json();
        } catch (error) {
            throw new Error('The server returned an invalid response. Check recent check-ins before retrying.');
        }
        if (!response.ok || !data.success) {
            throw new Error(data.message || 'Unable to complete check-in.');
        }
        return data;
    }

    async function prepareCheckin(form) {
        if (preparingCheckin || pendingCheckin) {
            throw new Error('A check-in is already in progress.');
        }
        preparingCheckin = true;
        try {
            const params = new URLSearchParams(new FormData(form));
            const data = await sendCheckinRequest(params);
            if (!data.details_candidate) {
                throw new Error('The server did not return the registration details.');
            }
            pendingCheckin = params;
            Object.entries(data.details_candidate).forEach(([field, value]) => {
                const target = detailsScreen.querySelector('[data-details-field="' + field + '"]');
                if (target) target.textContent = value || '—';
            });
            detailsForm.reset();
            detailsError.hidden = true;
            resumeCamera = scanning;
            if (resumeCamera) stopCamera();
            checkinMain.hidden = true;
            detailsScreen.hidden = false;
            detailsHeading.focus();
            window.scrollTo(0, 0);
        } finally {
            preparingCheckin = false;
        }
    }

    async function returnToCheckin(message, type) {
        pendingCheckin = null;
        detailsScreen.hidden = true;
        checkinMain.hidden = false;
        const restartCamera = resumeCamera;
        resumeCamera = false;
        if (restartCamera) {
            await startCamera();
            if (!scanning) return;
        }
        setStatus(message, type);
    }

    detailsForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (!pendingCheckin) return;
        const button = detailsForm.querySelector('button[type="submit"]');
        button.disabled = true;
        button.textContent = 'Saving...';
        cancelDetailsBtn.disabled = true;
        detailsError.hidden = true;
        const params = new URLSearchParams(pendingCheckin);
        params.set('details_confirmed', '1');
        new FormData(detailsForm).forEach((value, key) => params.set(key, value));
        try {
            const data = await sendCheckinRequest(params);
            if (Number(data.attendance?.event_id) === Number(<?php echo (int) $selectedEventId; ?>)) {
                markRegistrationCheckedIn(data.registration_id, data.mode);
                addRecentCheckin(data);
            }
            checkinCodeResult.hidden = true;
            checkinCodeLookupForm.reset();
            speakAnnouncement(data.announcement);
            await returnToCheckin(data.message + ' ' + (data.announcement || ''), 'success');
        } catch (error) {
            detailsError.textContent = (error.message || 'Unable to complete check-in.')
                + ' If the connection was interrupted, check recent check-ins before retrying.';
            detailsError.hidden = false;
        } finally {
            button.disabled = false;
            button.textContent = 'Save and complete check-in';
            cancelDetailsBtn.disabled = false;
        }
    });

    cancelDetailsBtn.addEventListener('click', () => {
        returnToCheckin('Check-in cancelled.', 'info');
    });

    async function submitQrForm() {
        qrRequestInFlight = true;
        try {
            await prepareCheckin(qrForm);
        } catch (error) {
            setStatus(error.message || 'Unable to find registration.', 'error');
        } finally {
            qrRequestInFlight = false;
        }
    }

    checkinTabs.forEach(tab => {
        tab.addEventListener('click', () => {
            checkinTabs.forEach(item => {
                const active = item === tab;
                item.classList.toggle('active', active);
                item.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            checkinPanels.forEach(panel => {
                const active = panel.id === tab.dataset.checkinTab;
                panel.classList.toggle('active', active);
                panel.hidden = !active;
            });
            if (tab.dataset.checkinTab === 'manual-checkin-panel') {
                stopCamera();
                manualSearch?.focus();
            } else if (tab.dataset.checkinTab === 'code-checkin-panel') {
                stopCamera();
                checkinCodeInput?.focus();
            }
        });
    });

    manualSearch?.addEventListener('input', () => {
        const term = manualSearch.value.toLowerCase().trim();
        let visibleCount = 0;
        manualRows.forEach(row => {
            const visible = !term || (row.dataset.search || '').includes(term);
            row.hidden = !visible;
            if (visible) visibleCount++;
        });
        if (manualEmpty) manualEmpty.hidden = visibleCount !== 0;
    });

    document.querySelectorAll('.manual-checkin-form').forEach(form => {
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const button = form.querySelector('button[type="submit"]');
            if (button) {
                button.disabled = true;
                button.textContent = 'Loading...';
            }

            try {
                await prepareCheckin(form);
            } catch (error) {
                setStatus(error.message || 'Unable to find registration.', 'error');
            } finally {
                if (button) {
                    button.disabled = false;
                    button.textContent = 'Check in';
                }
            }
        });
    });

    checkinCodeLookupForm?.addEventListener('submit', async event => {
        event.preventDefault();
        const button = checkinCodeLookupForm.querySelector('button[type="submit"]');
        if (button) {
            button.disabled = true;
            button.textContent = 'Finding...';
        }
        checkinCodeResult.hidden = true;

        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: new URLSearchParams(new FormData(checkinCodeLookupForm))
            });
            const data = await response.json();
            if (!response.ok || !data.success || !data.candidate) {
                throw new Error(data.message || 'No registered candidate was found.');
            }

            Object.entries(data.candidate).forEach(([field, value]) => {
                const target = checkinCodeResult.querySelector('[data-candidate-field="' + field + '"]');
                if (target) target.textContent = value || '—';
            });
            checkinCodeRegistrationId.value = data.candidate.registration_id;
            checkinCodeResult.hidden = false;
            setStatus(data.message, 'success');
        } catch (error) {
            setStatus(error.message || 'Unable to look up the check-in code.', 'error');
        } finally {
            if (button) {
                button.disabled = false;
                button.textContent = 'Find candidate';
            }
        }
    });

    checkinCodeConfirmForm?.addEventListener('submit', async event => {
        event.preventDefault();
        const button = checkinCodeConfirmForm.querySelector('button[type="submit"]');
        if (button) {
            button.disabled = true;
            button.textContent = 'Loading...';
        }

        try {
            await prepareCheckin(checkinCodeConfirmForm);
        } catch (error) {
            setStatus(error.message || 'Unable to find registration.', 'error');
        } finally {
            if (button) {
                button.disabled = false;
                button.textContent = 'Check in candidate';
            }
        }
    });

    startCameraBtn.addEventListener('click', startCamera);
    stopCameraBtn.addEventListener('click', stopCamera);
</script>
<?php
$content = ob_get_clean();

renderAdminLayout('Event Check-in', $content, [
    'current_path' => 'event_checkin',
    'page_heading' => 'Event Check-in',
    'body_class' => 'event-checkin-page',
]);
