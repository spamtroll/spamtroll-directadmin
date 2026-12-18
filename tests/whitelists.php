<?php
/**
 * Checks per-account whitelist storage and role authorization.
 *
 *   php tests/whitelists.php
 */

require_once __DIR__ . '/../lib/whitelists.php';

$tmpDir = sys_get_temp_dir() . '/spamtroll-whitelists-test-' . bin2hex(random_bytes(6));
$usersDir = $tmpDir . '/users';
$wlDir = $tmpDir . '/whitelists';
$adminList = $tmpDir . '/admin.list';
if (!mkdir($usersDir, 0700, true) || !mkdir($wlDir, 0700, true)) {
    fwrite(STDERR, "cannot create temp directories\n");
    exit(1);
}
file_put_contents($adminList, "admin\n");

function seedUser(string $usersDir, string $username, string $type, string $creator, array $domains): void
{
    $dir = $usersDir . '/' . $username;
    mkdir($dir, 0700, true);
    file_put_contents($dir . '/user.conf', "usertype={$type}\ncreator={$creator}\ndomain=" . ($domains[0] ?? '') . "\n");
    file_put_contents($dir . '/domains.list', implode("\n", $domains) . ($domains ? "\n" : ''));
}

seedUser($usersDir, 'admin', 'admin', 'root', ['server.example']);
seedUser($usersDir, 'reseller1', 'reseller', 'admin', ['reseller.example']);
seedUser($usersDir, 'alice', 'user', 'reseller1', ['alice.example', 'alice2.example']);
seedUser($usersDir, 'bob', 'user', 'admin', ['bob.example']);

register_shutdown_function(static function () use ($tmpDir): void {
    if (!is_dir($tmpDir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($tmpDir);
});

$pass = 0;
$fail = 0;

function check(string $label, bool $condition): void
{
    global $pass, $fail;
    if ($condition) {
        $pass++;
        printf("  ok   %s\n", $label);
        return;
    }
    $fail++;
    printf("  FAIL %s\n", $label);
}

$accounts = new SpamtrollAccounts($usersDir, $adminList);
$store = new SpamtrollWhitelists($wlDir);

check('valid username accepted', SpamtrollAccounts::validUsername('alice_1.example'));
check('empty username rejected', !SpamtrollAccounts::validUsername(''));
check('path traversal username rejected', !SpamtrollAccounts::validUsername('../alice'));
check('slash username rejected', !SpamtrollAccounts::validUsername('a/b'));
check('dot prefix rejected', !SpamtrollAccounts::validUsername('.alice'));

$adminInfo = $accounts->get('admin');
check('admin account parsed from admin.list', $adminInfo !== null && $adminInfo['type'] === 'admin');
$resellerInfo = $accounts->get('reseller1');
check('reseller account parsed', $resellerInfo !== null && $resellerInfo['type'] === 'reseller');
$aliceInfo = $accounts->get('alice');
check('user account parsed with domains', $aliceInfo !== null && $aliceInfo['type'] === 'user'
    && $aliceInfo['creator'] === 'reseller1' && $aliceInfo['domains'] === ['alice.example', 'alice2.example']);

check('admin can edit own account', $accounts->canEdit('admin', 'admin', 'admin'));
check('admin can edit any user', $accounts->canEdit('admin', 'admin', 'bob'));
check('admin role check requires actual admin account', !$accounts->canEdit('admin', 'alice', 'bob'));
check('reseller can edit own account', $accounts->canEdit('reseller', 'reseller1', 'reseller1'));
check('reseller can edit user created under them', $accounts->canEdit('reseller', 'reseller1', 'alice'));
check('reseller cannot edit admin-created user', !$accounts->canEdit('reseller', 'reseller1', 'bob'));
check('reseller cannot edit admin', !$accounts->canEdit('reseller', 'reseller1', 'admin'));
check('user can edit own account', $accounts->canEdit('user', 'alice', 'alice'));
check('user cannot edit another user', !$accounts->canEdit('user', 'alice', 'bob'));
check('user cannot use reseller panel for another user', !$accounts->canEdit('reseller', 'alice', 'alice'));
check('invalid target rejected', !$accounts->canEdit('admin', 'admin', '../bob'));
check('nonexistent target rejected', !$accounts->canEdit('admin', 'admin', 'ghost'));

check('reseller managed list includes only created users',
    array_map(static function (array $info): string { return $info['username']; }, $accounts->managedByReseller('reseller1')) === ['alice']);
check('admin editable list includes all accounts', count($accounts->editableBy('admin', 'admin')) === 4);
check('reseller editable list includes self and managed user',
    array_map(static function (array $info): string { return $info['username']; }, $accounts->editableBy('reseller', 'reseller1')) === ['reseller1', 'alice']);

check('empty whitelist loads as empty', $store->load('alice') === '');
check('valid whitelist saves', $store->save('alice', 'trusted@example.com, example.org'));
check('saved whitelist loads', $store->load('alice') === 'trusted@example.com, example.org');
$savedFile = $wlDir . '/alice.conf';
$savedContent = (string)file_get_contents($savedFile);
check('saved file ends with a newline', substr($savedContent, -1) === "\n");
check('saved file uses admin/exim-readable mode', (fileperms($savedFile) & 0777) === 0640);
check('empty whitelist clears existing list', $store->save('alice', '') && $store->load('alice') === '');
check('other accounts stay independent', $store->save('bob', 'bob@example.net')
    && $store->load('alice') === '' && $store->load('bob') === 'bob@example.net');

$result = $store->addEntry('alice', ' Trusted@Example.com ');
check('quick add succeeds', $result['success'] === true && $result['already'] === false);
check('quick add persists trimmed entry', $store->load('alice') === 'Trusted@Example.com');
$result = $store->addEntry('alice', 'trusted@example.com');
check('duplicate quick add detected case-insensitively', $result['success'] === true && $result['already'] === true);
check('duplicate does not duplicate list', $store->load('alice') === 'Trusted@Example.com');
$before = $store->load('alice');
foreach (['   ', 'not a valid address', 'one@example.com, two@example.com'] as $invalid) {
    $result = $store->addEntry('alice', $invalid);
    check('invalid quick add rejected: ' . $invalid, $result['success'] === false);
}
check('invalid quick adds leave list unchanged', $store->load('alice') === $before);
check('invalid list save rejected', !$store->save('alice', 'bad address'));
check('path traversal save rejected', !$store->save('../alice', 'example.org'));
check('whitelist file for traversal user is null', $store->fileFor('../alice') === null);

printf("\npassed: %d  failed: %d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
