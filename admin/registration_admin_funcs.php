<?php

require_once __DIR__ . '/registration_field_funcs.php';

function ensureAdminRegistrationTables(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS registration_form_options (
            option_id INT AUTO_INCREMENT PRIMARY KEY,
            option_group VARCHAR(50) NOT NULL,
            option_value VARCHAR(150) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY uq_registration_option (option_group, option_value)
        )
SQL);
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS special_registration_invitations (
            invitation_id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            candidate_name VARCHAR(255) NULL,
            email VARCHAR(255) NULL,
            whatsapp_number VARCHAR(30) NULL,
            access_token CHAR(64) NOT NULL UNIQUE,
            status ENUM('created','sent','completed','expired') NOT NULL DEFAULT 'created',
            expires_at DATETIME NULL,
            registration_id INT NULL,
            sent_at DATETIME NULL,
            completed_at DATETIME NULL,
            created_by VARCHAR(100) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_special_registration_event (event_id)
        )
SQL);
    $defaults = [
        'salutation' => ['Mr.', 'Ms.', 'Mrs.', 'Dr.', 'Prof.'],
        'designation' => ['Principal', 'Teacher', 'Administrator', 'Coordinator', 'Manager', 'Staff'],
        'teacher_post' => ['PGT', 'TGT', 'PRT', 'HOD', 'Vice Principal', 'Principal'],
        'role' => ['Delegate', 'Speaker', 'Panelist', 'Moderator', 'Volunteer', 'Organizer'],
        'institution_level' => ['Primary', 'Secondary', 'Senior Secondary', 'College', 'University', 'Other'],
        'state' => ['Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chhattisgarh', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jharkhand', 'Karnataka', 'Kerala', 'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha', 'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura', 'Uttar Pradesh', 'Uttarakhand', 'West Bengal', 'Delhi', 'Chandigarh'],
        'country' => ['India'],
    ];
    $insert = $pdo->prepare('INSERT IGNORE INTO registration_form_options (option_group, option_value, sort_order) VALUES (:group_name, :value, :sort_order)');
    foreach ($defaults as $group => $values) foreach ($values as $sort => $value) $insert->execute([':group_name' => $group, ':value' => $value, ':sort_order' => $sort + 1]);
}

function getRegistrationOptions(PDO $pdo, bool $activeOnly = true): array
{
    $rows = $pdo->query('SELECT * FROM registration_form_options' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY option_group, sort_order, option_value')->fetchAll() ?: [];
    $options = [];
    foreach ($rows as $row) $options[$row['option_group']][] = $row;
    return $options;
}

function saveAdministrativeRegistration(PDO $pdo, array $data, array $fieldSettings = [], array $files = []): int
{
    $fieldSettings = $fieldSettings ?: getDefaultEventRegistrationFieldSettings();
    $data = validateEventRegistrationFieldInput($data, $files, $fieldSettings);
    if ((int) ($data['event_id'] ?? 0) <= 0) {
        throw new InvalidArgumentException('Select a valid event.');
    }
    $fields = ['event_id','salutation','name','designation','teacher_post','role','institution_name','affiliation_number','institution_level','experience','mobile','whatsapp_number','official_email','institution_address','city','district','state','country','declaration_accepted'];
    $declarationAccepted = administrativeRegistrationDeclarationValue($data['declaration_accepted'] ?? 1);
    $columns = implode(', ', $fields);
    $placeholders = implode(', ', array_map(static fn($field) => ':' . $field, $fields));
    $statement = $pdo->prepare("INSERT INTO event_registrations ({$columns}) VALUES ({$placeholders})");
    $params = [];
    foreach ($fields as $field) $params[':' . $field] = $field === 'event_id' ? (int) $data[$field] : ($field === 'declaration_accepted' ? $declarationAccepted : trim((string) ($data[$field] ?? '')));
    $statement->execute($params);
    return (int) $pdo->lastInsertId();
}

function administrativeRegistrationDeclarationValue(mixed $value): int
{
    if (is_bool($value)) return $value ? 1 : 0;
    $normalized = strtolower(trim((string) $value));
    if ($normalized === '' || in_array($normalized, ['1', 'true', 'yes', 'y', 'accepted', 'on'], true)) return 1;
    if (in_array($normalized, ['0', 'false', 'no', 'n', 'not accepted', 'off'], true)) return 0;
    throw new InvalidArgumentException('Declaration accepted must be Yes/No or 1/0.');
}

function saveAdministrativePhotograph(PDO $pdo, array $file, int $eventId, int $registrationId, string $name): void
{
    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return;
    if ((int) ($file['error'] ?? -1) !== UPLOAD_ERR_OK || (int) ($file['size'] ?? 0) > 5 * 1024 * 1024) throw new InvalidArgumentException('The photograph upload failed or exceeds 5 MB.');
    $temporary = (string) ($file['tmp_name'] ?? '');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporary);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime]) || !is_uploaded_file($temporary) || getimagesize($temporary) === false) throw new InvalidArgumentException('Upload a valid JPG, PNG, or WebP photograph.');
    $directory = __DIR__ . '/../assets/images/Registrations';
    if (!is_dir($directory)) mkdir($directory, 0755, true);
    $safeName = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-') ?: 'Participant';
    $fileName = $eventId . '-' . $registrationId . '-' . $safeName . '.' . $extensions[$mime];
    if (!move_uploaded_file($temporary, $directory . '/' . $fileName)) throw new RuntimeException('Could not save the photograph.');
    $pdo->prepare('UPDATE event_registrations SET photograph_name = :name, photograph_path = :path WHERE registration_id = :id')->execute([':name' => $fileName, ':path' => 'assets/images/Registrations/' . $fileName, ':id' => $registrationId]);
}

function createSpecialRegistrationInvitation(PDO $pdo, int $eventId, string $name, string $email, string $whatsapp): array
{
    if ($eventId <= 0) throw new InvalidArgumentException('Select an event.');
    if ($email === '' && $whatsapp === '') throw new InvalidArgumentException('Enter an email or WhatsApp number.');
    $token = bin2hex(random_bytes(32));
    $statement = $pdo->prepare("INSERT INTO special_registration_invitations (event_id, candidate_name, email, whatsapp_number, access_token, expires_at, created_by) VALUES (:event_id, :name, :email, :whatsapp, :token, DATE_ADD(NOW(), INTERVAL 7 DAY), :username)");
    $statement->execute([':event_id' => $eventId, ':name' => $name, ':email' => $email, ':whatsapp' => $whatsapp, ':token' => $token, ':username' => $_SESSION['admin_username'] ?? null]);
    return ['invitation_id' => (int) $pdo->lastInsertId(), 'event_id' => $eventId, 'access_token' => $token];
}

function buildSpecialRegistrationLink(array $invitation): string
{
    return buildUrl('special_register.php') . '?' . http_build_query(['event_id' => (int) $invitation['event_id'], 'invitation_id' => (int) $invitation['invitation_id'], 'token' => (string) $invitation['access_token']]);
}

function buildAbsoluteSpecialRegistrationLink(PDO $pdo, array $invitation): string
{
    $registrationPath = buildSpecialRegistrationLink($invitation);
    $portalBaseUrl = trim((string) getSettingValue($pdo, 'portal_base_url', getenv('APP_BASE_URL') ?: ''));

    if ($portalBaseUrl === '') {
        $forwardedProto = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]);
        $scheme = $forwardedProto !== '' ? $forwardedProto : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http');
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
        $portalBaseUrl = $host !== '' ? $scheme . '://' . $host : '';
    }

    if ($portalBaseUrl === '') return $registrationPath;

    $parts = parse_url($portalBaseUrl);
    if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $configuredPath = rtrim((string) ($parts['path'] ?? ''), '/');
        if ($configuredPath !== '' && str_starts_with($registrationPath . '/', $configuredPath . '/')) {
            return $origin . $registrationPath;
        }
    }

    return rtrim($portalBaseUrl, '/') . '/' . ltrim($registrationPath, '/');
}

function renderAdministrativeRegistrationFields(array $options, array $values = [], array $fieldSettings = [], bool $allowCamera = true): void
{
    renderEventRegistrationFields(
        $options,
        $fieldSettings ?: getDefaultEventRegistrationFieldSettings(),
        $values,
        $allowCamera
    );
}
