<?php

require_once __DIR__ . '/../../admin/registration_field_funcs.php';

function expectRegistrationFieldException(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException($message);
}

$defaults = getDefaultEventRegistrationFieldSettings();
if (count($defaults) !== count(getEventRegistrationFieldDefinitions())
    || !isEventRegistrationFieldRequired($defaults, 'name')
    || !isEventRegistrationFieldRequired($defaults, 'mobile')
    || !isEventRegistrationFieldRequired($defaults, 'official_email')
    || isEventRegistrationFieldRequired($defaults, 'designation')) {
    throw new RuntimeException('Default registration field settings changed existing required-field behavior.');
}

$settings = normalizeEventRegistrationFieldSettings(
    ['name' => '1', 'designation' => '1', 'mobile' => '1'],
    ['designation' => '1']
);
if (!isEventRegistrationFieldRequired($settings, 'designation')
    || isEventRegistrationFieldEnabled($settings, 'official_email')) {
    throw new RuntimeException('Per-event field visibility and required settings were not normalized.');
}

$filtered = validateEventRegistrationFieldInput(
    ['name' => 'Participant', 'designation' => 'Teacher', 'official_email' => 'ignored@example.com'],
    [],
    $settings
);
if ($filtered['designation'] !== 'Teacher' || $filtered['official_email'] !== '') {
    throw new RuntimeException('Disabled registration fields were not removed from submitted data.');
}

expectRegistrationFieldException(
    static fn() => validateEventRegistrationFieldInput(['name' => 'Participant'], [], $settings),
    'A missing required designation was accepted.'
);

$settings = normalizeEventRegistrationFieldSettings(
    ['name' => '1', 'photograph' => '1'],
    ['photograph' => '1']
);
expectRegistrationFieldException(
    static fn() => validateEventRegistrationFieldInput(['name' => 'Participant'], [], $settings),
    'A missing required photograph was accepted.'
);

echo "Registration field settings tests passed.\n";
