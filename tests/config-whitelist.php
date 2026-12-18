<?php
/**
 * Checks SpamtrollConfig::addWhitelistEntry() validation and persistence.
 *
 *   php tests/config-whitelist.php
 */

require_once __DIR__ . '/../lib/config.php';

$tmpDir = sys_get_temp_dir() . '/spamtroll-config-test-' . bin2hex(random_bytes(6));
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

$initial = [
    'enabled' => true,
    'api_key' => 'test_api_key_12345678901234567890',
    'api_url' => SpamtrollConfig::defaultApiUrl(),
    'log_level' => 'info',
    'timeout' => 5,
    'whitelist' => 'existing@example.com, example.org',
    'blacklist' => 'spam@evil.example',
];
check('seed config saved', SpamtrollConfig::save($initial));

$result = SpamtrollConfig::addWhitelistEntry(' New@Example.com ');
check('valid entry succeeds', $result['success'] === true && $result['already'] === false, var_export($result, true));
$saved = SpamtrollConfig::load();
check('entry appended to existing whitelist', $saved['whitelist'] === 'existing@example.com, example.org, New@Example.com', (string)$saved['whitelist']);
check('other settings preserved', $saved['enabled'] === true
    && $saved['api_key'] === $initial['api_key']
    && $saved['blacklist'] === $initial['blacklist']);

$result = SpamtrollConfig::addWhitelistEntry('new@example.com');
check('duplicate is case-insensitively detected', $result['success'] === true && $result['already'] === true, var_export($result, true));
$afterDuplicate = SpamtrollConfig::load();
check('duplicate does not change whitelist', $afterDuplicate['whitelist'] === $saved['whitelist'], (string)$afterDuplicate['whitelist']);

$beforeInvalid = (string)file_get_contents($tmpFile);
foreach ([
    'empty' => '   ',
    'invalid format' => 'not a valid address',
    'comma-separated batch' => 'one@example.com, two@example.com',
] as $label => $value) {
    $result = SpamtrollConfig::addWhitelistEntry($value);
    check($label . ' rejected', $result['success'] === false, var_export($result, true));
}
$afterInvalid = (string)file_get_contents($tmpFile);
check('rejected entries leave config unchanged', $beforeInvalid === $afterInvalid);

$result = SpamtrollConfig::addWhitelistEntry('@trusted.example');
check('@domain entry accepted', $result['success'] === true && $result['already'] === false, var_export($result, true));

$prop->setValue(null, $originalConfigFile);

printf("\npassed: %d  failed: %d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
