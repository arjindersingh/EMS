<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../admin/settings_funcs.php';
require_once __DIR__ . '/../admin/event_schedule_fee_funcs.php';
require_once __DIR__ . '/../admin/registration_delivery_funcs.php';
require_once __DIR__ . '/../admin/event_accompanist_funcs.php';
require_once __DIR__ . '/../admin/registration_field_funcs.php';
require_once __DIR__ . '/../admin/event_payment_funcs.php';
require_once __DIR__ . '/../admin/registration_approval_funcs.php';
require_once __DIR__ . '/../admin/rbac_funcs.php';

function getServerConnection(): PDO
{
    $config = getDbConfig();
    $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config['host'], $config['port']);
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];

    return new PDO($dsn, $config['username'], $config['password'], $options);
}

function tableExists(PDO $pdo, string $tableName): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table_name');
    $statement->execute([':table_name' => $tableName]);
    return (int) $statement->fetchColumn() > 0;
}

function columnExists(PDO $pdo, string $tableName, string $columnName): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table_name AND column_name = :column_name');
    $statement->execute([':table_name' => $tableName, ':column_name' => $columnName]);
    return (int) $statement->fetchColumn() > 0;
}

function indexExists(PDO $pdo, string $tableName, string $indexName): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = :table_name AND index_name = :index_name');
    $statement->execute([':table_name' => $tableName, ':index_name' => $indexName]);
    return (int) $statement->fetchColumn() > 0;
}

function addColumnIfMissing(PDO $pdo, string $tableName, string $columnName, string $definition): void
{
    if (columnExists($pdo, $tableName, $columnName)) {
        return;
    }

    $pdo->exec(sprintf('ALTER TABLE %s ADD COLUMN %s %s', $tableName, $columnName, $definition));
}

function addIndexIfMissing(PDO $pdo, string $tableName, string $indexName, string $definition): void
{
    if (indexExists($pdo, $tableName, $indexName)) {
        return;
    }

    $pdo->exec(sprintf('ALTER TABLE %s ADD INDEX %s %s', $tableName, $indexName, $definition));
}

function flushSchemaProgress(): void
{
    if (ob_get_level() > 0) {
        ob_flush();
    }
    flush();
}

function startSchemaProgress(): void
{
    if (PHP_SAPI === 'cli') {
        echo "Database schema setup\n";
        return;
    }

    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('X-Accel-Buffering: no');
    }
    ini_set('output_buffering', 'off');
    ini_set('zlib.output_compression', '0');
    ob_implicit_flush(true);
    echo <<<'HTML'
        <!doctype html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Database schema setup</title>
        <style>
        body{font:16px system-ui,sans-serif;background:#f4f7fb;color:#172033;margin:0;padding:2rem}
        main{max-width:760px;margin:auto;background:#fff;padding:1.5rem 2rem;border-radius:12px;box-shadow:0 8px 30px #17203312}
        h1{font-size:1.4rem;margin-top:0}.statuses{list-style:none;padding:0;margin:1.5rem 0}
        .status{display:flex;gap:.7rem;align-items:center;padding:.7rem 0;border-bottom:1px solid #e8edf4}
        .name{flex:1;font-family:ui-monospace,monospace}.state{font-weight:600}
        .creating .state,.updating .state{color:#946200}.created .state{color:#087443}.error .state{color:#b42318}
        .indicator{width:.8rem;height:.8rem;border-radius:50%;background:#cbd5e1}
        .creating .indicator,.updating .indicator{border:2px solid #d5dce7;border-top-color:#2563eb;background:transparent;animation:spin .8s linear infinite}
        .created .indicator{background:#12a76a}.error .indicator{background:#d92d20}
        .error-detail{color:#b42318;font-size:.9rem;overflow-wrap:anywhere}
        .result{padding:.8rem 1rem;border-radius:8px}.success{background:#ecfdf3;color:#087443}.failure{background:#fef3f2;color:#b42318}
        @keyframes spin{to{transform:rotate(360deg)}}
        </style>
        </head>
        <body><main><h1>Database schema setup</h1><ul class="statuses" id="statuses"></ul>
        <script>
        function setSchemaStatus(table,status,error){
          let row=document.getElementById('status-'+table);
          if(!row){row=document.createElement('li');row.id='status-'+table;row.className='status';document.getElementById('statuses').appendChild(row);}
          row.className='status '+status.toLowerCase();
          row.replaceChildren();
          const indicator=document.createElement('span');indicator.className='indicator';
          const name=document.createElement('span');name.className='name';name.textContent=table;
          const state=document.createElement('span');state.className='state';state.textContent=status;
          row.append(indicator,name,state);
          if(error){const detail=document.createElement('div');detail.className='error-detail';detail.textContent=error;row.appendChild(detail);}
        }
        </script>
        HTML;
    flushSchemaProgress();
}

function setSchemaStatus(string $tableName, string $status, string $error = ''): void
{
    if (PHP_SAPI === 'cli') {
        echo $status . ': ' . $tableName . ($error !== '' ? ' - ' . $error : '') . PHP_EOL;
        flush();
        return;
    }

    $script = 'setSchemaStatus('
        . json_encode($tableName, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)
        . ', '
        . json_encode($status, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)
        . ', '
        . json_encode($error, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)
        . ');';
    echo '<script>', $script, '</script>';
    flushSchemaProgress();
}

function runTableProgress(PDO $pdo, string $tableName, callable $setup): void
{
    setSchemaStatus($tableName, tableExists($pdo, $tableName) ? 'Updating' : 'Creating');
    try {
        $setup();
        if (!tableExists($pdo, $tableName)) {
            throw new RuntimeException('The table was not found after schema setup.');
        }
        setSchemaStatus($tableName, 'Created');
    } catch (Throwable $error) {
        setSchemaStatus($tableName, 'Error', $error->getMessage());
        throw $error;
    }
}

function createTableWithProgress(PDO $pdo, string $tableName, string $sql): void
{
    runTableProgress($pdo, $tableName, static function () use ($pdo, $sql): void {
        $pdo->exec($sql);
    });
}

function finishSchemaProgress(string $message, bool $success): void
{
    if (PHP_SAPI === 'cli') {
        echo $message . PHP_EOL;
        return;
    }

    $class = $success ? 'success' : 'failure';
    echo '<p class="result ', $class, '">', htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), '</p></main></body></html>';
    flushSchemaProgress();
}

function ensureAppSchema(PDO $pdo): void
{
    createTableWithProgress($pdo, 'admin_users', <<<'SQL'
        CREATE TABLE IF NOT EXISTS admin_users (
            admin_user_id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            username VARCHAR(100) NOT NULL UNIQUE,
            email VARCHAR(191) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(50) NOT NULL DEFAULT 'admin',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_admin_users_email (email),
            INDEX idx_admin_users_username (username)
        )
SQL
    );
    createTableWithProgress($pdo, 'settings', <<<'SQL'
        CREATE TABLE IF NOT EXISTS settings (
            setting_id INT AUTO_INCREMENT PRIMARY KEY,
            setting_name VARCHAR(100) NOT NULL UNIQUE,
            setting_type VARCHAR(20) NOT NULL DEFAULT 'text',
            setting_value TEXT,
            setting_description TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )
SQL
    );
    createTableWithProgress($pdo, 'events', <<<'SQL'
        CREATE TABLE IF NOT EXISTS events (
            event_id INT AUTO_INCREMENT PRIMARY KEY,
            event_title VARCHAR(255) NOT NULL,
            event_code VARCHAR(50) UNIQUE,
            event_tagline VARCHAR(255),
            event_theme VARCHAR(255),
            event_type ENUM('Academic','Cultural','Sports','Seminar','Workshop','Conference','Meeting','Celebration','Competition','Other') DEFAULT 'Other',
            event_status ENUM('Open','Suspended','Delayed','Postponed','Closed') NOT NULL DEFAULT 'Open',
            event_description TEXT,
            start_date DATE NOT NULL,
            end_date DATE,
            start_time TIME,
            end_time TIME,
            venue_name VARCHAR(255),
            venue_address TEXT,
            city VARCHAR(20),
            state VARCHAR(20),
            country VARCHAR(20),
            registration_required TINYINT(1) DEFAULT 0,
            registration_start_date DATE,
            registration_end_date DATE,
            registration_duration_fee_enabled TINYINT(1) NOT NULL DEFAULT 0,
            registration_duration_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            payment_upi_enabled TINYINT(1) NOT NULL DEFAULT 0,
            payment_cash_on_event_day_enabled TINYINT(1) NOT NULL DEFAULT 0,
            payment_upi_id VARCHAR(255) NULL,
            payment_qr_path VARCHAR(500) NULL,
            payment_qr_name VARCHAR(255) NULL,
            registration_fee DECIMAL(10,2) DEFAULT 0.00,
            registration_whatsapp_enabled TINYINT(1) NOT NULL DEFAULT 0,
            registration_whatsapp_template TEXT,
            registration_link_whatsapp_template VARCHAR(255),
            registration_link_email_template TEXT,
            registration_file_enabled TINYINT(1) NOT NULL DEFAULT 0,
            registration_file_path VARCHAR(500),
            registration_file_name VARCHAR(255),
            created_by INT,
            updated_by INT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )
SQL
    );
    runTableProgress($pdo, 'events', static function () use ($pdo): void {
        ensureEventRegistrationDurationFeeColumns($pdo);
        ensureEventPaymentMethodSettings($pdo);
        ensureEventAccompanistSettings($pdo);
        ensureEventRegistrationDeliverySettings($pdo);
    });
    runTableProgress($pdo, 'event_registration_field_settings', static function () use ($pdo): void {
        ensureEventRegistrationFieldSettingsTable($pdo);
    });
    runTableProgress($pdo, 'roles', static function () use ($pdo): void {
        ensureRolesTable($pdo);
    });
    runTableProgress($pdo, 'menu_items', static function () use ($pdo): void {
        ensureMenuItemsTable($pdo);
    });
    runTableProgress($pdo, 'role_menu_permissions', static function () use ($pdo): void {
        ensureRoleMenuPermissionsTable($pdo);
    });
    runTableProgress($pdo, 'admin_users', static function () use ($pdo): void {
        ensureAdminUsersRoleColumn($pdo);
        ensureAdminUsersEventColumn($pdo);
    });

    createTableWithProgress($pdo, 'event_schedules', <<<'SQL'
        CREATE TABLE IF NOT EXISTS event_schedules (
            schedule_id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            schedule_start_date DATE NOT NULL,
            schedule_end_date DATE,
            schedule_description TEXT,
            registration_fee_enabled TINYINT(1) NOT NULL DEFAULT 0,
            registration_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_event_schedules_event FOREIGN KEY (event_id) REFERENCES events(event_id)
                ON DELETE CASCADE
                ON UPDATE CASCADE
        )
SQL
    );
    runTableProgress($pdo, 'event_schedules', static function () use ($pdo): void {
        ensureEventScheduleFeeColumns($pdo);
    });

    createTableWithProgress($pdo, 'event_itineraries', <<<'SQL'
        CREATE TABLE IF NOT EXISTS event_itineraries (
            itinerary_id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            itinerary_date DATE NOT NULL,
            start_time TIME NOT NULL,
            end_time TIME,
            activity VARCHAR(255) NOT NULL,
            resource_person VARCHAR(255),
            itinerary_description TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_itinerary_event_date (event_id, itinerary_date),
            CONSTRAINT fk_event_itineraries_event FOREIGN KEY (event_id) REFERENCES events(event_id)
                ON DELETE CASCADE
                ON UPDATE CASCADE
        )
SQL
    );

    createTableWithProgress($pdo, 'registration_form_options', <<<'SQL'
        CREATE TABLE IF NOT EXISTS registration_form_options (
            option_id INT AUTO_INCREMENT PRIMARY KEY,
            option_group VARCHAR(50) NOT NULL,
            option_value VARCHAR(150) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY uq_registration_option (option_group, option_value)
        )
SQL
    );

    createTableWithProgress($pdo, 'special_registration_invitations', <<<'SQL'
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
SQL
    );

    createTableWithProgress($pdo, 'event_registrations', <<<'SQL'
        CREATE TABLE IF NOT EXISTS event_registrations (
            registration_id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            schedule_id INT NULL,
            registration_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            salutation VARCHAR(20) NOT NULL,
            name VARCHAR(255) NOT NULL,
            designation VARCHAR(100),
            teacher_post VARCHAR(100),
            role VARCHAR(100),
            photograph_name VARCHAR(255),
            photograph_path VARCHAR(500),
            institution_name VARCHAR(255),
            affiliation_number VARCHAR(100),
            institution_level VARCHAR(100),
            experience VARCHAR(100),
            mobile VARCHAR(20),
            whatsapp_number VARCHAR(20),
            official_email VARCHAR(255),
            institution_address TEXT,
            city VARCHAR(100),
            district VARCHAR(100),
            state VARCHAR(100),
            country VARCHAR(100),
            declaration_accepted TINYINT(1) DEFAULT 0,
            qr_code_path VARCHAR(500),
            pass_code CHAR(5) NULL,
            approval_status ENUM('pending', 'approved', 'denied') NOT NULL DEFAULT 'pending',
            reviewed_at DATETIME NULL,
            reviewed_by VARCHAR(255) NULL,
            reviewed_by_user_id INT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_event_id (event_id),
            INDEX idx_event_approval (event_id, approval_status)
        )
SQL
    );
    runTableProgress($pdo, 'event_registrations', static function () use ($pdo): void {
        ensureEventRegistrationScheduleFeeColumns($pdo);
        ensureRegistrationApprovalStorage($pdo);
        addColumnIfMissing($pdo, 'event_registrations', 'reviewed_by_user_id', 'INT NULL AFTER reviewed_by');
        addColumnIfMissing($pdo, 'event_registrations', 'qr_code_path', 'VARCHAR(500)');
        addColumnIfMissing($pdo, 'event_registrations', 'country', 'VARCHAR(100) AFTER state');
        addColumnIfMissing($pdo, 'event_registrations', 'pass_code', 'CHAR(5) NULL AFTER qr_code_path');
        addColumnIfMissing($pdo, 'event_registrations', 'approval_status', "ENUM('pending', 'approved', 'denied') NOT NULL DEFAULT 'pending' AFTER qr_code_path");
        addColumnIfMissing($pdo, 'event_registrations', 'reviewed_at', 'DATETIME NULL AFTER approval_status');
        addColumnIfMissing($pdo, 'event_registrations', 'reviewed_by', 'VARCHAR(255) NULL AFTER reviewed_at');
        addIndexIfMissing($pdo, 'event_registrations', 'idx_event_approval', '(event_id, approval_status)');
        addIndexIfMissing($pdo, 'event_registrations', 'uq_event_pass_code', '(event_id, pass_code)');
    });
    runTableProgress($pdo, 'event_registration_accompanists', static function () use ($pdo): void {
        ensureEventAccompanistStorage($pdo);
    });

    createTableWithProgress($pdo, 'event_attendance', <<<'SQL'
        CREATE TABLE IF NOT EXISTS event_attendance (
            attendance_id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            registration_id INT NOT NULL,
            checked_in_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            checked_in_by VARCHAR(100) NULL,
            checked_in_by_user_id INT NULL,
            mode VARCHAR(20) NOT NULL DEFAULT 'qr',
            accompanist_count INT UNSIGNED NULL,
            welcome_message TEXT NULL,
            whatsapp_sent TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_event_attendance_event (event_id),
            INDEX idx_event_attendance_registration (registration_id),
            UNIQUE KEY uq_event_attendance_registration (event_id, registration_id)
        )
SQL
    );

    createTableWithProgress($pdo, 'api_tokens', <<<'SQL'
        CREATE TABLE IF NOT EXISTS api_tokens (
            token_id INT AUTO_INCREMENT PRIMARY KEY,
            admin_user_id INT NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            device_label VARCHAR(255) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NULL,
            revoked_at DATETIME NULL,
            INDEX idx_api_tokens_admin_user (admin_user_id)
        )
SQL
    );

    createTableWithProgress($pdo, 'event_pass_history', <<<'SQL'
        CREATE TABLE IF NOT EXISTS event_pass_history (
            event_pass_history_id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            registration_id INT NOT NULL,
            channel ENUM('email','whatsapp') NOT NULL,
            recipient VARCHAR(255) NOT NULL,
            status ENUM('sent','failed') NOT NULL,
            details TEXT NULL,
            message TEXT NULL,
            qr_path VARCHAR(500) NULL,
            pass_code CHAR(5) NULL,
            sent_by_user_id INT NULL,
            sent_by_username VARCHAR(255) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_event_pass_history_event (event_id),
            INDEX idx_event_pass_history_registration (registration_id),
            INDEX idx_event_pass_history_channel (channel)
        )
SQL
    );

    createTableWithProgress($pdo, 'feedback_types', <<<'SQL'
        CREATE TABLE IF NOT EXISTS feedback_types (
            feedback_type_id INT AUTO_INCREMENT PRIMARY KEY,
            type_name VARCHAR(100) NOT NULL UNIQUE,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
SQL
    );

    createTableWithProgress($pdo, 'feedback_items', <<<'SQL'
        CREATE TABLE IF NOT EXISTS feedback_items (
            feedback_item_id INT AUTO_INCREMENT PRIMARY KEY,
            feedback_type_id INT NOT NULL,
            item_text VARCHAR(500) NOT NULL,
            response_type ENUM('rating','text') NOT NULL DEFAULT 'rating',
            rating_display ENUM('words','emojis','stars') NOT NULL DEFAULT 'words',
            sort_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_feedback_items_type (feedback_type_id)
        )
SQL
    );

    createTableWithProgress($pdo, 'feedback_invitations', <<<'SQL'
        CREATE TABLE IF NOT EXISTS feedback_invitations (
            feedback_id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            registration_id INT NOT NULL,
            feedback_type_id INT NOT NULL,
            access_token CHAR(64) NOT NULL UNIQUE,
            status ENUM('created','sent','submitted') NOT NULL DEFAULT 'created',
            sent_at DATETIME NULL,
            submitted_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_feedback_invitation (event_id, registration_id, feedback_type_id),
            INDEX idx_feedback_event (event_id)
        )
SQL
    );

    createTableWithProgress($pdo, 'feedback_responses', <<<'SQL'
        CREATE TABLE IF NOT EXISTS feedback_responses (
            feedback_response_id INT AUTO_INCREMENT PRIMARY KEY,
            feedback_id INT NOT NULL,
            feedback_item_id INT NOT NULL,
            rating TINYINT NULL,
            response_text TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_feedback_response (feedback_id, feedback_item_id)
        )
SQL
    );

    createTableWithProgress($pdo, 'feedback_delivery_history', <<<'SQL'
        CREATE TABLE IF NOT EXISTS feedback_delivery_history (
            feedback_delivery_id INT AUTO_INCREMENT PRIMARY KEY,
            feedback_id INT NOT NULL,
            channel ENUM('email','whatsapp','copy') NOT NULL,
            recipient VARCHAR(255) NOT NULL,
            status ENUM('sent','failed') NOT NULL,
            details TEXT NULL,
            sent_by_username VARCHAR(100) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_feedback_delivery (feedback_id)
        )
SQL
    );

    createTableWithProgress($pdo, 'feedback_qualitative_responses', <<<'SQL'
        CREATE TABLE IF NOT EXISTS feedback_qualitative_responses (
            feedback_qualitative_response_id INT AUTO_INCREMENT PRIMARY KEY,
            feedback_id INT NOT NULL UNIQUE,
            subject_summary TEXT NOT NULL,
            impact_summary TEXT NOT NULL,
            suggestions TEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_feedback_qualitative_feedback (feedback_id)
        )
SQL
    );

    createTableWithProgress($pdo, 'broadcast_messages', <<<'SQL'
        CREATE TABLE IF NOT EXISTS broadcast_messages (
            broadcast_id INT AUTO_INCREMENT PRIMARY KEY,
            channel VARCHAR(20) NOT NULL DEFAULT 'email',
            subject VARCHAR(255) NULL,
            message_body TEXT NOT NULL,
            recipient_count INT NOT NULL DEFAULT 0,
            sent_count INT NOT NULL DEFAULT 0,
            failed_count INT NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'queued',
            created_by VARCHAR(100) NULL,
            created_by_user_id INT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )
SQL
    );

    createTableWithProgress($pdo, 'broadcast_logs', <<<'SQL'
        CREATE TABLE IF NOT EXISTS broadcast_logs (
            log_id INT AUTO_INCREMENT PRIMARY KEY,
            broadcast_id INT NOT NULL,
            registration_id INT NULL,
            recipient_name VARCHAR(255) NULL,
            recipient_address VARCHAR(255) NULL,
            channel VARCHAR(20) NOT NULL DEFAULT 'email',
            status VARCHAR(20) NOT NULL DEFAULT 'queued',
            error_message TEXT NULL,
            sent_at DATETIME NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_broadcast_id (broadcast_id),
            INDEX idx_registration_id (registration_id),
            CONSTRAINT fk_broadcast_logs_broadcast FOREIGN KEY (broadcast_id) REFERENCES broadcast_messages (broadcast_id)
                ON DELETE CASCADE
        )
SQL
    );
}

startSchemaProgress();
try {
    $config = getDbConfig();
    $serverPdo = getServerConnection();
    $serverPdo->exec(sprintf('CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $config['database']));

    $pdo = getServerConnection();
    $pdo->exec(sprintf('USE `%s`', $config['database']));
    ensureAppSchema($pdo);
    runTableProgress($pdo, 'settings', static function () use ($pdo): void {
        seedDefaultSettings($pdo);
    });

    $createdTables = [];
    foreach (['admin_users','roles','menu_items','role_menu_permissions','settings','events','event_schedules','event_itineraries','registration_form_options','special_registration_invitations','event_registrations','event_registration_field_settings','event_registration_accompanists','event_attendance','api_tokens','event_pass_history','feedback_types','feedback_items','feedback_invitations','feedback_responses','feedback_delivery_history','feedback_qualitative_responses','broadcast_messages','broadcast_logs'] as $table) {
        if (tableExists($pdo, $table)) {
            $createdTables[] = $table;
        }
    }

    finishSchemaProgress('Database schema initialized successfully. Tables created/confirmed: ' . implode(', ', $createdTables), true);
} catch (Throwable $error) {
    setSchemaStatus('database-setup', 'Error', $error->getMessage());
    finishSchemaProgress('Database schema setup failed.', false);
    exit(1);
}
