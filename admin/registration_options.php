<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/registration_admin_funcs.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['admin_authenticated'])) {
    header('Location: ' . buildUrl('admin'));
    exit;
}

if (empty($_SESSION['admin_registration_options_csrf'])) {
    $_SESSION['admin_registration_options_csrf'] = bin2hex(random_bytes(24));
}

$optionGroups = [
    'salutation' => 'Salutation',
    'designation' => 'Designation',
    'teacher_post' => 'Post',
    'role' => 'Role',
    'institution_level' => 'Institution Level',
    'state' => 'State',
    'country' => 'Country',
];

$pdo = null;
$options = [];
$error = (string) ($_SESSION['admin_error'] ?? '');
$success = (string) ($_SESSION['admin_success'] ?? '');
unset($_SESSION['admin_error'], $_SESSION['admin_success']);

try {
    $pdo = createDbConnection();
    ensureAdminRegistrationTables($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['admin_registration_options_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
            http_response_code(403);
            exit('Invalid request token.');
        }

        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'add_option') {
                $group = (string) ($_POST['option_group'] ?? '');
                $value = trim((string) ($_POST['option_value'] ?? ''));
                if (!array_key_exists($group, $optionGroups) || $value === '') {
                    throw new InvalidArgumentException('Choose a valid dropdown and enter a value.');
                }

                $statement = $pdo->prepare(
                    'INSERT INTO registration_form_options (option_group, option_value, sort_order) VALUES (:group_name, :value, :sort_order)'
                );
                $statement->execute([
                    ':group_name' => $group,
                    ':value' => $value,
                    ':sort_order' => (int) ($_POST['sort_order'] ?? 0),
                ]);
                $_SESSION['admin_success'] = 'Dropdown option added.';
            } elseif ($action === 'toggle_option') {
                $optionId = (int) ($_POST['option_id'] ?? 0);
                if ($optionId <= 0) {
                    throw new InvalidArgumentException('Choose a valid dropdown option.');
                }

                $statement = $pdo->prepare(
                    'UPDATE registration_form_options SET is_active = 1 - is_active WHERE option_id = :id'
                );
                $statement->execute([':id' => $optionId]);
                if ($statement->rowCount() === 0) {
                    throw new InvalidArgumentException('The dropdown option could not be found.');
                }
                $_SESSION['admin_success'] = 'Dropdown option updated.';
            } else {
                throw new InvalidArgumentException('Unknown dropdown option action.');
            }
        } catch (Throwable $exception) {
            $_SESSION['admin_error'] = $exception->getMessage();
        }

        header('Location: ' . buildUrl('admin/registration_options.php'));
        exit;
    }

    $options = getRegistrationOptions($pdo, false);
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}

$csrf = htmlspecialchars((string) $_SESSION['admin_registration_options_csrf'], ENT_QUOTES, 'UTF-8');
$groupDescriptions = [
    'salutation' => "Titles that appear before a registrant's name.",
    'designation' => 'Professional titles such as teacher or principal.',
    'teacher_post' => 'Teaching posts used on registration forms.',
    'role' => 'Participant roles available during registration.',
    'institution_level' => "The level or type of the participant's institution.",
    'state' => 'States and territories available for selection.',
    'country' => 'Countries available for selection.',
];
$totalOptionCount = 0;
$activeOptionCount = 0;
foreach ($options as $groupOptions) {
    foreach ($groupOptions as $option) {
        $totalOptionCount++;
        $activeOptionCount += !empty($option['is_active']) ? 1 : 0;
    }
}

ob_start();
?>
<div class="admin-registration-page registration-options-page">
    <section class="registration-options-hero">
        <div>
            <span class="registration-options-eyebrow">Registration form settings</span>
            <h2>Dropdown choices</h2>
            <p>Manage the choices people can select when registering. Disabled choices stay saved here but are hidden from new registrations.</p>
        </div>
        <div class="registration-options-stats" aria-label="Dropdown option summary">
            <div><strong><?php echo $totalOptionCount; ?></strong><span>Total choices</span></div>
            <div><strong><?php echo $activeOptionCount; ?></strong><span>Currently shown</span></div>
        </div>
    </section>

    <?php if ($success !== ''): ?>
        <div class="alert success admin-registration-message"><?php echo htmlspecialchars($success, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="alert error admin-registration-message"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <section class="registration-option-create">
        <div class="registration-options-section-heading">
            <div>
                <span class="registration-options-eyebrow">Add a choice</span>
                <h2>Add a dropdown option</h2>
                <p>Choose which list to update, enter the new choice, and set its display order.</p>
            </div>
            <span class="registration-options-step">01</span>
        </div>
        <form method="post" class="registration-option-form">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="action" value="add_option">

            <label>
                Dropdown group
                <select name="option_group" required>
                    <?php foreach ($optionGroups as $group => $label): ?>
                        <option value="<?php echo htmlspecialchars($group, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                New value
                <input name="option_value" maxlength="150" required>
            </label>
            <label>
                Display order
                <input type="number" name="sort_order" min="0" step="1" value="0">
            </label>
            <button class="registration-option-add-button" type="submit">Add option</button>
        </form>
        <p class="registration-options-hint">Lower numbers appear first. Existing choices are not changed when you add a new one.</p>
    </section>

    <section class="registration-option-groups" aria-label="Dropdown groups">
        <?php foreach ($optionGroups as $group => $label): ?>
            <?php
            $values = $options[$group] ?? [];
            $groupActiveCount = count(array_filter($values, static fn (array $option): bool => !empty($option['is_active'])));
            ?>
            <article class="registration-option-group-card registration-option-group-<?php echo htmlspecialchars($group, ENT_QUOTES, 'UTF-8'); ?>">
                <header class="registration-option-group-heading">
                    <span class="registration-option-group-icon" aria-hidden="true"><?php echo htmlspecialchars(strtoupper(substr($label, 0, 1)), ENT_QUOTES, 'UTF-8'); ?></span>
                    <div>
                        <h3><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></h3>
                        <p><?php echo htmlspecialchars($groupDescriptions[$group] ?? 'Choices used on registration forms.', ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                    <span class="registration-option-count"><?php echo count($values); ?></span>
                </header>
                <div class="registration-option-group-summary">
                    <span><?php echo $groupActiveCount; ?> shown</span>
                    <span><?php echo count($values) - $groupActiveCount; ?> disabled</span>
                </div>
                <div class="registration-option-list">
                <?php foreach ($values as $option): ?>
                    <?php $isActive = !empty($option['is_active']); ?>
                    <form method="post" class="registration-option-row <?php echo $isActive ? 'is-active' : 'is-disabled'; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="action" value="toggle_option">
                        <input type="hidden" name="option_id" value="<?php echo (int) $option['option_id']; ?>">
                        <span class="registration-option-value"><?php echo htmlspecialchars((string) $option['option_value'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <span class="registration-option-state"><?php echo $isActive ? 'Shown' : 'Hidden'; ?></span>
                        <button class="registration-option-toggle <?php echo $isActive ? 'disable' : 'enable'; ?>" type="submit"><?php echo $isActive ? 'Disable' : 'Enable'; ?></button>
                    </form>
                <?php endforeach; ?>
                    <?php if ($values === []): ?>
                        <p class="registration-option-empty">No choices in this group yet. Add one above.</p>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </section>
</div>
<?php
$content = (string) ob_get_clean();

renderAdminLayout('Registration Dropdown Options', $content, [
    'current_path' => 'registration_options',
    'page_heading' => 'Registration Dropdown Options',
]);
