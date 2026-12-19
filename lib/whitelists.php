<?php
/**
 * Per-account whitelist storage and DirectAdmin account lookup.
 *
 * Admin keeps the server-wide whitelist in data/spamtroll.conf. Every
 * DirectAdmin account (user, reseller, admin) can additionally have a
 * per-account whitelist in data/whitelists/<username>.conf, which the
 * Exim scanner applies to mail delivered to domains owned by that
 * account. The admin panel can view and edit every account list, a
 * reseller can edit their own list and lists of users they created, and
 * a regular user can edit only their own list.
 */

require_once __DIR__ . '/config.php';

class SpamtrollAccounts
{
    private string $usersDir;
    private string $adminListFile;

    public function __construct(?string $usersDir = null, ?string $adminListFile = null)
    {
        $this->usersDir = rtrim($usersDir ?? '/usr/local/directadmin/data/users', '/');
        $this->adminListFile = $adminListFile ?? '/usr/local/directadmin/data/admin/admin.list';
    }

    /**
     * DirectAdmin usernames are short Unix-style names. Reject anything
     * that could escape the users or whitelists directory.
     */
    public static function validUsername(string $username): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $username) === 1;
    }

    public function exists(string $username): bool
    {
        if (!self::validUsername($username)) {
            return false;
        }
        $dir = $this->usersDir . '/' . $username;
        return is_dir($dir) && is_file($dir . '/user.conf');
    }

    /**
     * @return array{username:string,type:string,creator:string,domains:list<string>}|null
     */
    public function get(string $username): ?array
    {
        if (!$this->exists($username)) {
            return null;
        }

        $dir = $this->usersDir . '/' . $username;
        $conf = @file_get_contents($dir . '/user.conf');
        if ($conf === false) {
            return null;
        }

        $fields = [];
        foreach (preg_split('/\r?\n/', $conf) ?: [] as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos !== false) {
                $fields[substr($line, 0, $pos)] = substr($line, $pos + 1);
            }
        }

        $type = strtolower(trim($fields['usertype'] ?? ''));
        if ($type === '') {
            $type = trim($fields['creator'] ?? '') === 'root' ? 'admin' : 'user';
        }
        if (!in_array($type, ['admin', 'reseller', 'user'], true)) {
            $type = 'user';
        }
        if ($this->isInAdminList($username)) {
            $type = 'admin';
        }

        return [
            'username' => $username,
            'type' => $type,
            'creator' => trim($fields['creator'] ?? ''),
            'domains' => $this->readDomains($username),
        ];
    }

    private function isInAdminList(string $username): bool
    {
        if (!is_readable($this->adminListFile)) {
            return false;
        }
        $lines = @file($this->adminListFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return false;
        }
        foreach ($lines as $line) {
            if (trim($line) === $username) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return list<string>
     */
    private function readDomains(string $username): array
    {
        $lines = @file($this->usersDir . '/' . $username . '/domains.list', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $domains = [];
        foreach ($lines as $line) {
            $domain = trim($line);
            if ($domain !== '') {
                $domains[] = $domain;
            }
        }
        return array_values(array_unique($domains));
    }

    /**
     * @return array<string, array{username:string,type:string,creator:string,domains:list<string>}>
     */
    public function all(): array
    {
        $entries = @scandir($this->usersDir);
        if (!is_array($entries)) {
            return [];
        }
        $accounts = [];
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..' || !self::validUsername($name)) {
                continue;
            }
            $info = $this->get($name);
            if ($info !== null) {
                $accounts[$name] = $info;
            }
        }
        ksort($accounts);
        return $accounts;
    }

    /**
     * Regular users created directly under a reseller account.
     *
     * @return list<array{username:string,type:string,creator:string,domains:list<string>}>
     */
    public function managedByReseller(string $reseller): array
    {
        if (!self::validUsername($reseller)) {
            return [];
        }
        $managed = [];
        foreach ($this->all() as $name => $info) {
            if ($name === $reseller) {
                continue;
            }
            if ($info['creator'] === $reseller && !in_array($info['type'], ['admin', 'reseller'], true)) {
                $managed[] = $info;
            }
        }
        return $managed;
    }

    /**
     * Server-side authorization for editing a per-account whitelist.
     * The level comes from the DirectAdmin plugin entry path, never from
     * request input, and the actor is the authenticated DirectAdmin
     * account from the CGI environment.
     */
    public function canEdit(string $level, string $actor, string $target): bool
    {
        if (!self::validUsername($actor) || !self::validUsername($target)) {
            return false;
        }
        $actorInfo = $this->get($actor);
        if ($actorInfo === null) {
            return false;
        }
        $targetInfo = $this->get($target);
        if ($targetInfo === null) {
            return false;
        }

        if ($level === 'admin') {
            return $actorInfo['type'] === 'admin';
        }
        if ($level === 'user') {
            return $actorInfo['type'] === 'user' && $target === $actor;
        }
        if ($level === 'reseller') {
            if ($actorInfo['type'] !== 'reseller') {
                return false;
            }
            if ($target === $actor) {
                return true;
            }
            return $targetInfo['creator'] === $actor
                && !in_array($targetInfo['type'], ['admin', 'reseller'], true);
        }
        return false;
    }

    /**
     * Accounts this actor may open in its panel.
     *
     * @return list<array{username:string,type:string,creator:string,domains:list<string>}>
     */
    public function editableBy(string $level, string $actor): array
    {
        $actorInfo = $this->get($actor);
        if ($actorInfo === null) {
            return [];
        }
        if ($level === 'admin' && $actorInfo['type'] === 'admin') {
            return array_values($this->all());
        }
        if ($level === 'user' && $actorInfo['type'] === 'user') {
            return [$actorInfo];
        }
        if ($level === 'reseller' && $actorInfo['type'] === 'reseller') {
            return array_merge([$actorInfo], $this->managedByReseller($actor));
        }
        return [];
    }
}

class SpamtrollWhitelists
{
    public const DEFAULT_DIR = '/usr/local/directadmin/plugins/spamtroll/data/whitelists';

    private string $dir;

    public function __construct(?string $dir = null)
    {
        $this->dir = rtrim($dir ?? self::DEFAULT_DIR, '/');
    }

    public function directory(): string
    {
        return $this->dir;
    }

    public function fileFor(string $username): ?string
    {
        if (!SpamtrollAccounts::validUsername($username)) {
            return null;
        }
        return $this->dir . '/' . $username . '.conf';
    }

    public function load(string $username): string
    {
        $file = $this->fileFor($username);
        if ($file === null || !is_file($file)) {
            return '';
        }
        $content = @file_get_contents($file);
        if ($content === false) {
            return '';
        }
        if (preg_match('/^WHITELIST="([^"]*)"\s*$/m', $content, $matches) === 1) {
            return trim($matches[1]);
        }
        return '';
    }

    public function save(string $username, string $whitelist): bool
    {
        $file = $this->fileFor($username);
        if ($file === null) {
            return false;
        }
        $whitelist = trim($whitelist);
        if (!SpamtrollConfig::validateList($whitelist)) {
            return false;
        }
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 02750, true);
            @chmod($this->dir, 02750);
        }
        if (!is_dir($this->dir) || !is_writable($this->dir)) {
            return false;
        }

        $content = "# Spamtroll per-account whitelist\n";
        $content .= "# Generated by DirectAdmin plugin\n";
        $content .= 'WHITELIST="' . $whitelist . "\"\n";

        $tmp = $file . '.tmp.' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0640);
        @chown($tmp, 'admin');
        @chgrp($tmp, 'mail');
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        @chmod($file, 0640);
        @chown($file, 'admin');
        @chgrp($file, 'mail');
        return true;
    }

    /**
     * Add one email address or domain to an account whitelist.
     *
     * @return array{success:bool,already:bool,message:string,error?:string}
     */
    public function addEntry(string $username, string $entry): array
    {
        $entry = trim($entry);
        if ($entry === '') {
            return [
                'success' => false,
                'already' => false,
                'message' => '',
                'error' => spamtroll_t('err.enter_email_or_domain'),
            ];
        }
        if (strpos($entry, ',') !== false) {
            return [
                'success' => false,
                'already' => false,
                'message' => '',
                'error' => spamtroll_t('err.one_at_a_time'),
            ];
        }
        if (!SpamtrollConfig::validateList($entry)) {
            return [
                'success' => false,
                'already' => false,
                'message' => '',
                'error' => spamtroll_t('err.invalid_email_or_domain'),
            ];
        }

        $entries = array_values(array_filter(
            array_map('trim', explode(',', $this->load($username))),
            static function (string $value): bool {
                return $value !== '';
            }
        ));
        foreach ($entries as $existing) {
            if (strcasecmp($existing, $entry) === 0) {
                return [
                    'success' => true,
                    'already' => true,
                    'message' => spamtroll_t('msg.already_in_whitelist', ['entry' => $entry]),
                ];
            }
        }
        $entries[] = $entry;
        if (!$this->save($username, implode(', ', $entries))) {
            return [
                'success' => false,
                'already' => false,
                'message' => '',
                'error' => spamtroll_t('err.save_whitelist_data_permissions'),
            ];
        }
        return [
            'success' => true,
            'already' => false,
            'message' => spamtroll_t('msg.added_to_account_whitelist', ['entry' => $entry, 'account' => $username]),
        ];
    }
}
