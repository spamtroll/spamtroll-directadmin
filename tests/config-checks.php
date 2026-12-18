<?php
/**
 * Checks SpamtrollConfig disable-check defaults and persistence.
 *
 *   php tests/config-checks.php
 */

require_once __DIR__ . '/../lib/config.php';
require_once __DIR__ . '/../lib/api.php';

$tmpDir = sys_get_temp_dir() . '/spamtroll-checks-test-' . bin2hex(random_bytes(6));
if (!mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
    fwrite(STDERR, "cannot create temp directory\n");
    exit(1);
}
$tmpFile = $tmpDir . '/spamtroll.conf';

$prop = (new ReflectionClass('SpamtrollConfig'))->getProperty('configFile');
$prop->setAccessible(true);
$originalConfigFile = $prop->getValue();
$prop->setValue(null, $tmpFile);

register_shutdown_function(static function () use ($tmpDir, $tmpFile): void {
    @unlink($tmpFile);
    @rmdir($tmpDir);
});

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

$defaults = SpamtrollConfig::load();
check('missing config defaults disable_rbl false', $defaults['disable_rbl'] === false);
check('missing config defaults disable_ai false', $defaults['disable_ai'] === false);

$config = [
    'enabled' => true,
    'api_key' => 'test_api_key_12345678901234567890',
    'api_url' => SpamtrollConfig::defaultApiUrl(),
    'log_level' => 'info',
    'timeout' => 5,
    'whitelist' => 'trusted@example.com',
    'blacklist' => 'spam@evil.example',
    'disable_rbl' => true,
    'disable_ai' => true,
];
check('config with both checks disabled saved', SpamtrollConfig::save($config));
$saved = SpamtrollConfig::load();
check('disable_rbl loaded as true', $saved['disable_rbl'] === true);
check('disable_ai loaded as true', $saved['disable_ai'] === true);
check('other settings preserved', $saved['whitelist'] === 'trusted@example.com' && $saved['blacklist'] === 'spam@evil.example');

$content = (string)file_get_contents($tmpFile);
check('file writes DISABLE_RBL=true', strpos($content, "DISABLE_RBL=true\n") !== false);
check('file writes DISABLE_AI=true', strpos($content, "DISABLE_AI=true") !== false);
check('config file ends with a newline', substr($content, -1) === "\n");

$api = new SpamtrollAPI('test_api_key_12345678901234567890', 'https://api.example.invalid');
$checksProp = (new ReflectionClass('SpamtrollAPI'))->getProperty('disabledChecks');
$checksProp->setAccessible(true);
check('API client carries both disabled checks', $checksProp->getValue($api) === ['rbl', 'ai']);

$config['disable_rbl'] = false;
$config['disable_ai'] = false;
check('config with checks enabled saved', SpamtrollConfig::save($config));
$saved = SpamtrollConfig::load();
check('disable_rbl loaded as false after toggle', $saved['disable_rbl'] === false);
check('disable_ai loaded as false after toggle', $saved['disable_ai'] === false);
$apiOff = new SpamtrollAPI('test_api_key_12345678901234567890', 'https://api.example.invalid');
check('API client sends no disabled checks when off', $checksProp->getValue($apiOff) === []);

// Older config files do not have the new lines.
file_put_contents($tmpFile, "ENABLED=true\nAPI_KEY=\"test_api_key_12345678901234567890\"\n");
$old = SpamtrollConfig::load();
check('old config defaults both checks enabled', $old['disable_rbl'] === false && $old['disable_ai'] === false);

$prop->setValue(null, $originalConfigFile);

printf("\npassed: %d  failed: %d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
