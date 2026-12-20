<?php

function getEventRegistrationFieldDefinitions(): array
{
    return [
        'salutation' => ['label' => 'Salutation', 'group' => 'basic', 'type' => 'select', 'option_group' => 'salutation'],
        'name' => ['label' => 'Name', 'group' => 'basic', 'type' => 'text', 'required_default' => true],
        'mobile' => ['label' => 'Phone', 'group' => 'basic', 'type' => 'phone', 'required_default' => true],
        'whatsapp_number' => ['label' => 'WhatsApp', 'group' => 'basic', 'type' => 'phone'],
        'official_email' => ['label' => 'Email', 'group' => 'basic', 'type' => 'email', 'required_default' => true],
        'designation' => ['label' => 'Designation', 'group' => 'additional', 'type' => 'select', 'option_group' => 'designation'],
        'teacher_post' => ['label' => 'Post (if teacher)', 'group' => 'additional', 'type' => 'select', 'option_group' => 'teacher_post'],
        'role' => ['label' => 'Role', 'group' => 'additional', 'type' => 'select', 'option_group' => 'role'],
        'experience' => ['label' => 'Experience', 'group' => 'additional', 'type' => 'number'],
        'photograph' => ['label' => 'Photograph', 'group' => 'additional', 'type' => 'photograph'],
        'institution_name' => ['label' => 'Institution Name', 'group' => 'additional', 'type' => 'text'],
        'affiliation_number' => ['label' => 'Institution Affiliation Number', 'group' => 'additional', 'type' => 'text'],
        'institution_level' => ['label' => 'Institution Level', 'group' => 'additional', 'type' => 'select', 'option_group' => 'institution_level'],
        'institution_address' => ['label' => 'Address of Institution', 'group' => 'additional', 'type' => 'textarea'],
        'city' => ['label' => 'City', 'group' => 'additional', 'type' => 'text'],
        'district' => ['label' => 'District', 'group' => 'additional', 'type' => 'text'],
        'state' => ['label' => 'State', 'group' => 'additional', 'type' => 'select', 'option_group' => 'state'],
        'country' => ['label' => 'Country', 'group' => 'additional', 'type' => 'select', 'option_group' => 'country'],
    ];
}

function getDefaultEventRegistrationFieldSettings(): array
{
    $settings = [];
    foreach (getEventRegistrationFieldDefinitions() as $field => $definition) {
        $settings[$field] = [
            'is_enabled' => 1,
            'is_required' => !empty($definition['required_default']) ? 1 : 0,
        ];
    }
    return $settings;
}

function ensureEventRegistrationFieldSettingsTable(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS event_registration_field_settings (
            event_id INT NOT NULL,
            field_name VARCHAR(50) NOT NULL,
            is_enabled TINYINT(1) NOT NULL DEFAULT 1,
            is_required TINYINT(1) NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (event_id, field_name)
        )
SQL);
}

function getEventRegistrationFieldSettings(PDO $pdo, int $eventId): array
{
    $settings = getDefaultEventRegistrationFieldSettings();
    if ($eventId <= 0) {
        return $settings;
    }

    $statement = $pdo->prepare(
        'SELECT field_name, is_enabled, is_required FROM event_registration_field_settings WHERE event_id = :event_id'
    );
    $statement->execute([':event_id' => $eventId]);
    foreach ($statement->fetchAll() ?: [] as $row) {
        $field = (string) ($row['field_name'] ?? '');
        if (!array_key_exists($field, $settings)) {
            continue;
        }
        $settings[$field] = [
            'is_enabled' => !empty($row['is_enabled']) ? 1 : 0,
            'is_required' => !empty($row['is_enabled']) && !empty($row['is_required']) ? 1 : 0,
        ];
    }
    return $settings;
}

function normalizeEventRegistrationFieldSettings($enabledFields, $requiredFields): array
{
    if (!is_array($enabledFields) || !is_array($requiredFields)) {
        throw new InvalidArgumentException('Registration field settings are invalid.');
    }

    $settings = [];
    foreach (getEventRegistrationFieldDefinitions() as $field => $definition) {
        $enabledValue = $enabledFields[$field] ?? '';
        $requiredValue = $requiredFields[$field] ?? '';
        foreach ([$enabledValue, $requiredValue] as $value) {
            if (!is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException('Registration field settings are invalid.');
            }
            if ($value !== null && $value !== '' && !in_array((string) $value, ['0', '1', 'on'], true)) {
                throw new InvalidArgumentException('Registration field settings are invalid.');
            }
        }
        $enabled = !empty($enabledValue) ? 1 : 0;
        $required = $enabled && !empty($requiredValue) ? 1 : 0;
        $settings[$field] = [
            'is_enabled' => $enabled,
            'is_required' => $required,
        ];
    }
    return $settings;
}

function saveEventRegistrationFieldSettings(PDO $pdo, int $eventId, array $settings): void
{
    if ($eventId <= 0) {
        throw new InvalidArgumentException('Save the event before configuring registration fields.');
    }
    ensureEventRegistrationFieldSettingsTable($pdo);
    $statement = $pdo->prepare(
        'INSERT INTO event_registration_field_settings (event_id, field_name, is_enabled, is_required)
         VALUES (:event_id, :field_name, :is_enabled, :is_required)
         ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled), is_required = VALUES(is_required)'
    );
    foreach (getEventRegistrationFieldDefinitions() as $field => $_definition) {
        $fieldSettings = $settings[$field] ?? ['is_enabled' => 0, 'is_required' => 0];
        $enabled = !empty($fieldSettings['is_enabled']) ? 1 : 0;
        $statement->execute([
            ':event_id' => $eventId,
            ':field_name' => $field,
            ':is_enabled' => $enabled,
            ':is_required' => $enabled && !empty($fieldSettings['is_required']) ? 1 : 0,
        ]);
    }
}

function isEventRegistrationFieldEnabled(array $settings, string $field): bool
{
    return !empty($settings[$field]['is_enabled']);
}

function isEventRegistrationFieldRequired(array $settings, string $field): bool
{
    return isEventRegistrationFieldEnabled($settings, $field) && !empty($settings[$field]['is_required']);
}

function validateEventRegistrationFieldInput(array $data, array $files, array $settings): array
{
    foreach (getEventRegistrationFieldDefinitions() as $field => $definition) {
        if (!isEventRegistrationFieldEnabled($settings, $field)) {
            if ($field !== 'photograph') {
                $data[$field] = '';
            }
            continue;
        }

        if ($field === 'photograph') {
            if (isEventRegistrationFieldRequired($settings, $field)
                && (int) ($files['photograph']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new InvalidArgumentException('Please upload a photograph.');
            }
            continue;
        }

        $value = $data[$field] ?? '';
        if (!is_scalar($value)) {
            throw new InvalidArgumentException('Enter a valid value for ' . strtolower($definition['label']) . '.');
        }
        $value = trim((string) $value);
        $data[$field] = $value;
        if (isEventRegistrationFieldRequired($settings, $field) && $value === '') {
            throw new InvalidArgumentException($definition['label'] . ' is required.');
        }

        if ($field === 'mobile' || $field === 'whatsapp_number') {
            if ($value !== '') {
                $normalized = preg_replace('/[\s\-()]/', '', $value);
                if (!preg_match('/^\+?[0-9]{7,15}$/', (string) $normalized)) {
                    throw new InvalidArgumentException($definition['label'] . ' must contain 7 to 15 digits and may begin with +.');
                }
            }
        } elseif ($field === 'official_email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid email address.');
        } elseif ($field === 'experience' && $value !== '' && (!ctype_digit($value) || (int) $value > 60)) {
            throw new InvalidArgumentException('Experience must be a whole number between 0 and 60.');
        }
    }
    return $data;
}

function renderEventRegistrationFields(array $options, array $settings, array $values = [], bool $allowCamera = true, bool $showAdditionalFieldsExpanded = false): void
{
    $definitions = getEventRegistrationFieldDefinitions();
    $basicFields = [];
    $additionalFields = [];
    $requiredAdditionalFields = false;
    foreach ($definitions as $field => $definition) {
        if (!isEventRegistrationFieldEnabled($settings, $field)) {
            continue;
        }
        if ($definition['group'] === 'basic') {
            $basicFields[] = $field;
        } else {
            $additionalFields[] = $field;
            $requiredAdditionalFields = $requiredAdditionalFields || isEventRegistrationFieldRequired($settings, $field);
        }
    }

    $renderField = static function (string $field) use ($definitions, $options, $settings, $values, $allowCamera): void {
        $definition = $definitions[$field];
        $label = $definition['label'];
        $required = isEventRegistrationFieldRequired($settings, $field);
        $id = $field;
        $value = $values[$field] ?? '';
        $value = is_scalar($value) ? (string) $value : '';
        ?>
        <div class="registration-user-field<?php echo $field === 'photograph' || $field === 'institution_address' ? ' full-width' : ''; ?>">
            <label for="<?php echo htmlspecialchars($id, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?><?php echo $required ? ' *' : ''; ?></label>
            <?php if ($definition['type'] === 'select'): ?>
                <select id="<?php echo htmlspecialchars($id, ENT_QUOTES, 'UTF-8'); ?>" name="<?php echo htmlspecialchars($field, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $required ? 'required' : ''; ?>>
                    <option value="">Select <?php echo htmlspecialchars(strtolower($label), ENT_QUOTES, 'UTF-8'); ?></option>
                    <?php foreach ($options[$definition['option_group']] ?? [] as $option): ?>
                        <?php $optionValue = (string) $option['option_value']; ?>
                        <option value="<?php echo htmlspecialchars($optionValue, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $value === $optionValue ? 'selected' : ''; ?>><?php echo htmlspecialchars($optionValue, ENT_QUOTES, 'UTF-8'); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php elseif ($definition['type'] === 'textarea'): ?>
                <textarea id="<?php echo htmlspecialchars($id, ENT_QUOTES, 'UTF-8'); ?>" name="<?php echo htmlspecialchars($field, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $required ? 'required' : ''; ?>><?php echo htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); ?></textarea>
            <?php elseif ($definition['type'] === 'photograph'): ?>
                <div class="photograph-input-row">
                    <input id="<?php echo htmlspecialchars($id, ENT_QUOTES, 'UTF-8'); ?>" name="photograph" type="file" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" <?php echo $required ? 'required' : ''; ?>>
                    <?php if ($allowCamera): ?>
                        <button type="button" id="open_photo_camera" class="photo-camera-button">Take Photo</button>
                    <?php endif; ?>
                </div>
                <img id="photograph_preview" class="photograph-preview" alt="Selected photograph preview" hidden>
                <span class="small">JPG, PNG, or WebP; maximum file size 5 MB.</span>
            <?php elseif ($definition['type'] === 'phone'): ?>
                <input id="<?php echo htmlspecialchars($id, ENT_QUOTES, 'UTF-8'); ?>" name="<?php echo htmlspecialchars($field, ENT_QUOTES, 'UTF-8'); ?>" type="tel" inputmode="tel" minlength="7" maxlength="20" pattern="\+?[0-9\s()\-]{7,20}" title="Enter 7 to 15 digits; spaces, brackets, hyphens, and a leading + are allowed." value="<?php echo htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $required ? 'required' : ''; ?>>
            <?php elseif ($definition['type'] === 'email'): ?>
                <input id="<?php echo htmlspecialchars($id, ENT_QUOTES, 'UTF-8'); ?>" name="<?php echo htmlspecialchars($field, ENT_QUOTES, 'UTF-8'); ?>" type="email" maxlength="255" autocomplete="email" value="<?php echo htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $required ? 'required' : ''; ?>>
            <?php elseif ($definition['type'] === 'number'): ?>
                <input id="<?php echo htmlspecialchars($id, ENT_QUOTES, 'UTF-8'); ?>" name="<?php echo htmlspecialchars($field, ENT_QUOTES, 'UTF-8'); ?>" type="number" min="0" max="60" step="1" inputmode="numeric" placeholder="Years" value="<?php echo htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $required ? 'required' : ''; ?>>
            <?php else: ?>
                <input id="<?php echo htmlspecialchars($id, ENT_QUOTES, 'UTF-8'); ?>" name="<?php echo htmlspecialchars($field, ENT_QUOTES, 'UTF-8'); ?>" type="text" value="<?php echo htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $required ? 'required' : ''; ?>>
            <?php endif; ?>
        </div>
        <?php
    };
    ?>
    <?php if ($basicFields): ?>
        <section class="registration-user-section">
            <h2>Basic Registration Details</h2>
            <div class="registration-user-fields-grid">
                <?php foreach ($basicFields as $field): ?>
                    <?php $renderField($field); ?>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
    <?php if ($additionalFields): ?>
        <?php if ($showAdditionalFieldsExpanded): ?>
            <section class="registration-user-section registration-additional-section">
                <h2>Additional Information <span><?php echo $requiredAdditionalFields ? '(required fields inside)' : '(optional)'; ?></span></h2>
        <?php else: ?>
            <details class="registration-additional-details"<?php echo $requiredAdditionalFields ? ' open' : ''; ?>>
                <summary>Additional Information<?php echo $requiredAdditionalFields ? ' (required fields inside)' : ' (optional)'; ?></summary>
        <?php endif; ?>
            <div class="registration-user-fields-grid">
                <?php foreach ($additionalFields as $field): ?>
                    <?php $renderField($field); ?>
                <?php endforeach; ?>
            </div>
        <?php if ($showAdditionalFieldsExpanded): ?>
            </section>
        <?php else: ?>
            </details>
        <?php endif; ?>
    <?php endif; ?>
    <?php
}
