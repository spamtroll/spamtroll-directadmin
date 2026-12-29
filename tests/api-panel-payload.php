<?php
/**
 * Checks the panel test scan request body carries no author IP address.
 *
 * A test scan is sample text typed by the administrator, not a visitor's
 * message. Sending REMOTE_ADDR as ip_address attributed the admin's browser
 * address (or 127.0.0.1 behind the CGI wrapper) to that sample content.
 *
 *   php tests/api-panel-payload.php
 */

require_once __DIR__ . '/../lib/api.php';

// Keep the test independent of the developer's LANGUAGE setting.
putenv('LANGUAGE=en');
putenv('REMOTE_ADDR=198.51.100.20');

$api = new SpamtrollAPI('test_api_key_12345678901234567890', 'https://api.example.invalid');
$build = (new ReflectionClass('SpamtrollAPI'))->getMethod('buildCheckPayload');
$build->setAccessible(true);

$pass = 0;
$fail = 0;

function check(string $label, bool $condition, string $detail = ''): void
{
    global $pass, $fail;
    if ($condition) {
        $pass++;
        printf("  ok   %s\n", $label);
        return;
    }
    $fail++;
    printf("  FAIL %s%s\n", $label, $detail !== '' ? " ($detail)" : '');
}

$payload = $build->invoke($api, 'sample content', 'email');
check('content preserved', ($payload['content'] ?? null) === 'sample content');
check('source preserved', ($payload['source'] ?? null) === 'email');
check('ip_address omitted', !array_key_exists('ip_address', $payload), var_export($payload, true));
check('admin REMOTE_ADDR not leaked', strpos((string)json_encode($payload), '198.51.100.20') === false);

$checksProp = (new ReflectionClass('SpamtrollAPI'))->getProperty('disabledChecks');
$checksProp->setAccessible(true);
$checksProp->setValue($api, ['rbl', 'ai']);
$payload = $build->invoke($api, 'sample content', 'email');
check('disabled checks preserved', ($payload['disabled_checks'] ?? null) === ['rbl', 'ai']);
check('ip_address still omitted with checks', !array_key_exists('ip_address', $payload));

printf("\npassed: %d  failed: %d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
