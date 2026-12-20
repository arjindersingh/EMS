<?php

require_once __DIR__ . '/settings_funcs.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/layout.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!($_SESSION['admin_authenticated'] ?? false)) {
    header('Location: ' . buildUrl('admin'));
    exit;
}

$sharedSettingGroups = [
    'WhatsApp' => [
        ['whatsapp_api_url', 'API endpoint', 'text', false, 'WhatsApp provider API URL.'],
        ['whatsapp_username', 'API username', 'text', false, 'Username used to authenticate with the WhatsApp provider.'],
        ['whatsapp_password', 'API password', 'text', true, 'Password used to authenticate with the WhatsApp provider.'],
        ['whatsapp_sender', 'Sender ID', 'text', false, 'Provider sender ID.'],
        ['whatsapp_priority', 'Priority', 'text', false, 'WhatsApp message priority parameter.'],
        ['whatsapp_stype', 'Message type', 'text', false, 'WhatsApp message type parameter.'],
        ['whatsapp_htype', 'Media type', 'text', false, 'WhatsApp media type parameter.'],
        ['whatsapp_image_url', 'Image URL', 'text', false, 'Image URL to include with WhatsApp messages.'],
    ],
    'Email' => [
        ['mail_from', 'From address', 'text', false, 'Sender email address.'],
        ['mail_host', 'SMTP host', 'text', false, 'SMTP server host name.'],
        ['mail_username', 'SMTP username', 'text', false, 'Username used to authenticate with the SMTP server.'],
        ['mail_password', 'SMTP password', 'text', true, 'Password or app password used for SMTP.'],
        ['mail_port', 'SMTP port', 'number', false, 'SMTP server port.'],
        ['mail_encryption', 'Encryption', 'text', false, 'SMTP encryption method, such as tls or ssl.'],
    ],
    'Application' => [
        ['portal_base_url', 'Portal base URL', 'text', false, 'Public HTTPS base URL for attendee links and media.'],
    ],
];

$settingDefinitions = [];
foreach ($sharedSettingGroups as $groupSettings) {
    foreach ($groupSettings as [$name, $label, $type, $secret, $description]) {
        $settingDefinitions[$name] = [
            'label' => $label,
            'type' => $type,
            'secret' => $secret,
            'description' => $description,
        ];
    }
}

$pdo = null;
$settingsByName = [];
$adminError = '';
$adminSuccess = $_SESSION['admin_success'] ?? '';
unset($_SESSION['admin_success']);

try {
    $pdo = createDbConnection();
    ensureSettingsTable($pdo);
    foreach (getAllSettings($pdo) as $setting) {
        $name = (string) ($setting['setting_name'] ?? '');
        if (isset($settingDefinitions[$name])) {
            $settingsByName[$name] = $setting;
        }
    }
} catch (PDOException $exception) {
    $adminError = 'Database connection failed: ' . $exception->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_shared_settings') {
    if (!$pdo instanceof PDO) {
        $adminError = $adminError !== '' ? $adminError : 'Database connection is unavailable. Please try again shortly.';
    } else {
        try {
            $submittedSettings = $_POST['settings'] ?? [];
            if (!is_array($submittedSettings)) {
                throw new InvalidArgumentException('Invalid settings form submission.');
            }

            $pdo->beginTransaction();
            foreach ($settingDefinitions as $name => $definition) {
                $currentSetting = $settingsByName[$name] ?? null;
                $value = $submittedSettings[$name] ?? '';
                if (!is_string($value)) {
                    throw new InvalidArgumentException('Invalid value supplied for ' . $definition['label'] . '.');
                }
                $value = trim($value);

                if ($definition['secret'] && $value === '') {
                    continue;
                }
                if ($definition['type'] === 'number' && ($value === '' || !ctype_digit($value))) {
                    throw new InvalidArgumentException($definition['label'] . ' must be a whole number.');
                }

                saveSetting($pdo, [
                    'setting_id' => (int) ($currentSetting['setting_id'] ?? 0),
                    'setting_name' => $name,
                    'setting_type' => $definition['type'],
                    'setting_value' => $value,
                    'setting_description' => $definition['description'],
                ]);
            }
            $pdo->commit();

            $_SESSION['admin_success'] = 'Project settings saved successfully.';
            header('Location: ' . buildUrl('admin/settings.php'));
            exit;
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $adminError = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $adminError = 'Unable to save project settings: ' . $exception->getMessage();
        }
    }
}

ob_start();
?>
    <div class="project-settings-intro">
        <p>Manage shared WhatsApp, email, and application connection settings. Page-specific options are available from that page's settings panel.</p>
    </div>

    <?php if ($adminError !== ''): ?>
        <div class="alert error"><?php echo htmlspecialchars($adminError, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>
    <?php if ($adminSuccess !== ''): ?>
        <div class="alert success"><?php echo htmlspecialchars((string) $adminSuccess, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <form method="post" class="project-common-settings">
        <input type="hidden" name="action" value="save_shared_settings">
        <?php foreach ($sharedSettingGroups as $groupName => $groupSettings): ?>
            <section class="project-settings-group">
                <h2><?php echo htmlspecialchars($groupName, ENT_QUOTES, 'UTF-8'); ?></h2>
                <div class="project-settings-fields">
                    <?php foreach ($groupSettings as [$name, $label, $type, $secret, $description]): ?>
                        <?php
                        $savedSetting = $settingsByName[$name] ?? null;
                        $value = (string) ($savedSetting['setting_value'] ?? '');
                        $fieldId = 'project-setting-' . $name;
                        ?>
                        <div class="form-field">
                            <label for="<?php echo htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></label>
                            <input
                                id="<?php echo htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8'); ?>"
                                name="settings[<?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?>]"
                                type="<?php echo $secret ? 'password' : ($type === 'number' ? 'number' : 'text'); ?>"
                                <?php echo $type === 'number' ? 'min="1" step="1"' : ''; ?>
                                value="<?php echo $secret ? '' : htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); ?>"
                                <?php echo $secret ? 'autocomplete="new-password" placeholder="' . ($savedSetting ? 'Saved (leave blank to keep current)' : 'Enter password') . '"' : ''; ?>
                                <?php echo !$secret && $type !== 'number' ? 'placeholder="' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '"' : ''; ?>
                            >
                            <?php if ($secret): ?>
                                <small><?php echo $savedSetting ? 'A password is saved. Leave this blank to keep it unchanged.' : 'No password has been saved yet.'; ?></small>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
        <div class="actions project-settings-actions">
            <button type="submit" class="button-primary">Save shared settings</button>
        </div>
    </form>
<?php
$content = ob_get_clean();

renderAdminLayout('Project Settings', $content, ['current_path' => 'settings', 'page_heading' => 'Project Settings']);
