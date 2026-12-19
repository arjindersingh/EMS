<?php

function ensureEventAccompanistSettings(PDO $pdo): void
{
    $columns = [
        'accompanists_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'accompanists_max_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'accompanists_fee_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'accompanists_fee' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'accompanists_details_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ];
    $check = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
    );
    foreach ($columns as $column => $definition) {
        $check->execute([':table_name' => 'events', ':column_name' => $column]);
        if ((int) $check->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE events ADD COLUMN ' . $column . ' ' . $definition);
        }
    }
}

function ensureEventAccompanistStorage(PDO $pdo): void
{
    ensureEventAccompanistSettings($pdo);
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS event_registration_accompanists (
            accompanist_id INT AUTO_INCREMENT PRIMARY KEY,
            registration_id INT NOT NULL,
            salutation VARCHAR(20) NULL,
            name VARCHAR(255) NULL,
            mobile VARCHAR(20) NULL,
            whatsapp_number VARCHAR(20) NULL,
            email VARCHAR(255) NULL,
            fee_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_registration_accompanists_registration (registration_id)
        )
SQL);
}

function validateEventAccompanists(array $event, array $input): array
{
    $enabled = !empty($event['accompanists_enabled']);
    $maxCount = (int) ($event['accompanists_max_count'] ?? 0);
    $countValue = $input['accompanist_count'] ?? 0;
    if (!is_scalar($countValue) || filter_var($countValue, FILTER_VALIDATE_INT) === false) {
        throw new InvalidArgumentException('Choose a valid number of accompanists.');
    }
    $count = (int) $countValue;

    if ($maxCount < 0 || $maxCount > 50) {
        throw new RuntimeException('The event accompanist limit is invalid. Please contact the event organizer.');
    }
    if ($count < 0 || $count > 50 || (!$enabled && $count !== 0) || ($enabled && $count > $maxCount)) {
        throw new InvalidArgumentException('Choose a number of accompanists within the event limit.');
    }

    $detailsEnabled = $enabled && !empty($event['accompanists_details_enabled']);
    $submittedRows = $input['accompanists'] ?? [];
    if (!is_array($submittedRows)) {
        throw new InvalidArgumentException('The accompanist details are invalid.');
    }

    $rows = [];
    for ($index = 0; $index < $count; $index++) {
        $submitted = $submittedRows[$index] ?? [];
        if (!is_array($submitted)) {
            throw new InvalidArgumentException('The accompanist details are invalid.');
        }

        $row = ['salutation' => null, 'name' => null, 'mobile' => null, 'whatsapp_number' => null, 'email' => null];
        if ($detailsEnabled) {
            foreach (array_keys($row) as $field) {
                $value = $submitted[$field] ?? '';
                if (!is_scalar($value)) {
                    throw new InvalidArgumentException('The accompanist details are invalid.');
                }
                $row[$field] = trim((string) $value);
            }
            if ($row['name'] === '') {
                throw new InvalidArgumentException('Enter the name for each accompanist.');
            }
            if (strlen($row['salutation'] ?? '') > 20 || strlen($row['name']) > 255
                || strlen($row['mobile'] ?? '') > 20 || strlen($row['whatsapp_number'] ?? '') > 20
                || strlen($row['email'] ?? '') > 255) {
                throw new InvalidArgumentException('One or more accompanist details exceed the allowed length.');
            }
            foreach (['mobile' => 'Mobile number', 'whatsapp_number' => 'WhatsApp number'] as $field => $label) {
                if ($row[$field] === '') {
                    continue;
                }
                $normalized = preg_replace('/[\s\-()]/', '', $row[$field]);
                if (!preg_match('/^\+?[0-9]{7,15}$/', (string) $normalized)) {
                    throw new InvalidArgumentException($label . ' for each accompanist must contain 7 to 15 digits and may begin with +.');
                }
            }
            if ($row['email'] !== '' && !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Enter a valid email address for each accompanist.');
            }
            foreach ($row as $field => $value) {
                $row[$field] = $value === '' ? null : $value;
            }
        }
        $rows[] = $row;
    }

    return ['count' => $count, 'rows' => $rows];
}

function eventAccompanistFee(array $event): string
{
    if (empty($event['accompanists_fee_enabled'])) {
        return '0.00';
    }
    $fee = trim((string) ($event['accompanists_fee'] ?? '0.00'));
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $fee)) {
        throw new RuntimeException('The event accompanist fee is invalid. Please contact the event organizer.');
    }
    return number_format((float) $fee, 2, '.', '');
}

function calculateRegistrationFeeWithAccompanists(string $registrationFee, array $event, int $count): string
{
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $registrationFee)) {
        throw new InvalidArgumentException('The registration schedule fee is invalid.');
    }
    $total = (float) $registrationFee + ((float) eventAccompanistFee($event) * $count);
    if ($total > 99999999.99) {
        throw new InvalidArgumentException('The registration total exceeds the supported fee limit.');
    }
    return number_format($total, 2, '.', '');
}

function saveEventRegistrationAccompanists(PDO $pdo, int $registrationId, array $submission, array $event, bool $applyFee = true): void
{
    if ($registrationId <= 0) {
        throw new InvalidArgumentException('A valid registration is required to save accompanist details.');
    }
    if (empty($submission['rows'])) {
        return;
    }

    $fee = $applyFee ? eventAccompanistFee($event) : '0.00';
    $statement = $pdo->prepare(
        'INSERT INTO event_registration_accompanists (registration_id, salutation, name, mobile, whatsapp_number, email, fee_amount)
         VALUES (:registration_id, :salutation, :name, :mobile, :whatsapp_number, :email, :fee_amount)'
    );
    foreach ($submission['rows'] as $row) {
        $statement->execute([
            ':registration_id' => $registrationId,
            ':salutation' => $row['salutation'],
            ':name' => $row['name'],
            ':mobile' => $row['mobile'],
            ':whatsapp_number' => $row['whatsapp_number'],
            ':email' => $row['email'],
            ':fee_amount' => $fee,
        ]);
    }
}

function renderEventAccompanistFields(array $event, array $options, array $values = [], string $registrationFee = '0.00', bool $includeFees = true): void
{
    if (empty($event['accompanists_enabled']) || (int) ($event['accompanists_max_count'] ?? 0) <= 0) {
        return;
    }

    $maxCount = min(50, (int) $event['accompanists_max_count']);
    $selectedCount = isset($values['accompanist_count']) && is_scalar($values['accompanist_count'])
        ? max(0, min($maxCount, (int) $values['accompanist_count']))
        : 0;
    $submittedRows = is_array($values['accompanists'] ?? null) ? $values['accompanists'] : [];
    $fee = $includeFees ? eventAccompanistFee($event) : '0.00';
    ?>
    <section class="event-accompanist-fields" data-accompanist-fields data-details-enabled="<?php echo !empty($event['accompanists_details_enabled']) ? '1' : '0'; ?>" data-fee="<?php echo htmlspecialchars($fee, ENT_QUOTES, 'UTF-8'); ?>" data-registration-fee="<?php echo htmlspecialchars($registrationFee, ENT_QUOTES, 'UTF-8'); ?>">
        <h3>Accompanists</h3>
        <label for="accompanist_count">Number of accompanists (up to <?php echo $maxCount; ?>)
            <select id="accompanist_count" name="accompanist_count">
                <?php for ($count = 0; $count <= $maxCount; $count++): ?>
                    <option value="<?php echo $count; ?>" <?php echo $selectedCount === $count ? 'selected' : ''; ?>><?php echo $count; ?></option>
                <?php endfor; ?>
            </select>
        </label>
        <?php if ((float) $fee > 0): ?>
            <p class="small">Each accompanist adds ₹<?php echo htmlspecialchars(number_format((float) $fee, 2), ENT_QUOTES, 'UTF-8'); ?> to the registration fee.</p>
        <?php else: ?>
            <p class="small">There is no additional fee for accompanists.</p>
        <?php endif; ?>
        <p class="small" data-accompanist-total></p>
        <?php if (!empty($event['accompanists_details_enabled'])): ?>
            <div class="accompanist-detail-list">
                <?php for ($index = 0; $index < $maxCount; $index++): ?>
                    <?php $row = $submittedRows[$index] ?? []; ?>
                    <?php $row = is_array($row) ? $row : []; ?>
                    <fieldset data-accompanist-detail data-accompanist-index="<?php echo $index; ?>" <?php echo $index >= $selectedCount ? 'hidden disabled' : ''; ?>>
                        <legend>Accompanist <?php echo $index + 1; ?></legend>
                        <label>Salutation
                            <select name="accompanists[<?php echo $index; ?>][salutation]">
                                <option value="">Select salutation</option>
                                <?php foreach ($options['salutation'] ?? [] as $option): ?>
                                    <?php $salutation = (string) $option['option_value']; ?>
                                    <option value="<?php echo htmlspecialchars($salutation, ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($row['salutation'] ?? '') === $salutation ? 'selected' : ''; ?>><?php echo htmlspecialchars($salutation, ENT_QUOTES, 'UTF-8'); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Name
                            <input name="accompanists[<?php echo $index; ?>][name]" maxlength="255" value="<?php echo htmlspecialchars((string) ($row['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required>
                        </label>
                        <label>Mobile
                            <input name="accompanists[<?php echo $index; ?>][mobile]" type="tel" maxlength="20" inputmode="tel" pattern="\+?[0-9\s()\-]{7,20}" title="Enter 7 to 15 digits; spaces, brackets, hyphens, and a leading + are allowed." value="<?php echo htmlspecialchars((string) ($row['mobile'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                        </label>
                        <label>WhatsApp
                            <input name="accompanists[<?php echo $index; ?>][whatsapp_number]" type="tel" maxlength="20" inputmode="tel" pattern="\+?[0-9\s()\-]{7,20}" title="Enter 7 to 15 digits; spaces, brackets, hyphens, and a leading + are allowed." value="<?php echo htmlspecialchars((string) ($row['whatsapp_number'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                        </label>
                        <label>Email
                            <input name="accompanists[<?php echo $index; ?>][email]" type="email" maxlength="255" value="<?php echo htmlspecialchars((string) ($row['email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                        </label>
                    </fieldset>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </section>
    <?php
}
