<?php
/**
 * Reseller and user level whitelist pages.
 *
 * These panels expose only the whitelist for the authenticated account
 * (or, for resellers, accounts created under them). API key, global
 * settings, logs and server-wide whitelist stay admin-only.
 */

require_once __DIR__ . '/whitelists.php';

/**
 * Parse DirectAdmin CGI request data the same way admin/index.html does.
 *
 * @return array{0:array<string,mixed>,1:array<string,mixed>,2:string}
 */
function spamtroll_whitelist_request(): array
{
    $get = [];
    parse_str(getenv('QUERY_STRING') ?: '', $get);

    $post = [];
    $method = strtoupper(getenv('REQUEST_METHOD') ?: 'GET');
    if ($method === 'POST') {
        $body = getenv('POST');
        if ($body === false || $body === '') {
            $body = (string)file_get_contents('php://input');
        }
        parse_str((string)$body, $post);
    }
    return [$get, $post, $method];
}

/**
 * Handle account-whitelist POST actions shared by all panels.
 *
 * @param array<string,mixed> $post
 * @return array{message:string,messageType:string}
 */
function spamtroll_whitelist_handle_post(
    SpamtrollAccounts $accounts,
    SpamtrollWhitelists $store,
    string $level,
    string $actor,
    string $target,
    string $action,
    array $post
): array {
    if (!in_array($action, ['account_whitelist_save', 'account_whitelist_add'], true)) {
        return ['message' => '', 'messageType' => ''];
    }
    if (!$accounts->canEdit($level, $actor, $target)) {
        return [
            'message' => 'You do not have access to edit that account whitelist.',
            'messageType' => 'error',
        ];
    }

    if ($action === 'account_whitelist_save') {
        $list = trim((string)($post['whitelist'] ?? ''));
        if (!SpamtrollConfig::validateList($list)) {
            return [
                'message' => 'Invalid whitelist format. Use comma-separated emails or domains.',
                'messageType' => 'error',
            ];
        }
        if ($store->save($target, $list)) {
            return [
                'message' => 'Whitelist saved for ' . $target . '.',
                'messageType' => 'success',
            ];
        }
        return [
            'message' => 'Failed to save whitelist. Check data directory permissions.',
            'messageType' => 'error',
        ];
    }

    $result = $store->addEntry($target, (string)($post['whitelist_entry'] ?? ''));
    if ($result['success']) {
        return [
            'message' => $result['message'],
            'messageType' => $result['already'] ? 'warning' : 'success',
        ];
    }
    return [
        'message' => (string)($result['error'] ?? 'Failed to add whitelist entry.'),
        'messageType' => 'error',
    ];
}

/**
 * HTML escape helper for the standalone panels.
 */
function spamtroll_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function spamtroll_render_whitelist_panel(string $level, string $actor): void
{
    [$get, $post, $method] = spamtroll_whitelist_request();
    $accounts = new SpamtrollAccounts();
    $store = new SpamtrollWhitelists();

    $actor = trim($actor);
    $action = (string)($get['action'] ?? '');
    $target = $level === 'user'
        ? $actor
        : trim((string)($post['account'] ?? $get['account'] ?? $actor));

    $message = '';
    $messageType = '';
    $actorAuthorized = SpamtrollAccounts::validUsername($actor)
        && $accounts->canEdit($level, $actor, $actor);

    if ($actorAuthorized && $method === 'POST') {
        $handled = spamtroll_whitelist_handle_post($accounts, $store, $level, $actor, $target, $action, $post);
        $message = $handled['message'];
        $messageType = $handled['messageType'];
    }

    if (!$actorAuthorized) {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Spamtroll Anti-Spam</title></head><body style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif;padding:24px;"><h1>Spamtroll Anti-Spam</h1><p>You do not have access to this whitelist panel.</p></body></html>';
        return;
    }

    $editable = $accounts->editableBy($level, $actor);
    if (!$accounts->canEdit($level, $actor, $target)) {
        $message = 'You do not have access to that account whitelist.';
        $messageType = 'error';
        $target = $actor;
    }

    $targetInfo = $accounts->get($target);
    $currentWhitelist = $store->load($target);
    $targetDomains = $targetInfo['domains'] ?? [];
    $managed = $level === 'reseller' ? $accounts->managedByReseller($actor) : [];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Spamtroll Anti-Spam - Whitelist</title>
    <style>
        :root {
            --primary: #2563eb;
            --primary-dark: #1d4ed8;
            --success: #16a34a;
            --danger: #dc2626;
            --warning: #ca8a04;
            --gray-50: #f9fafb;
            --gray-100: #f3f4f6;
            --gray-200: #e5e7eb;
            --gray-300: #d1d5db;
            --gray-600: #4b5563;
            --gray-700: #374151;
            --gray-800: #1f2937;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: var(--gray-100);
            color: var(--gray-800);
            line-height: 1.5;
        }
        .container { width: 100%; max-width: 100%; margin: 0 auto; padding: 20px; }
        .header {
            display: flex; flex-wrap: wrap; gap: 12px; align-items: center;
            justify-content: space-between; margin-bottom: 24px; padding-bottom: 16px;
            border-bottom: 1px solid var(--gray-200);
        }
        .header h1 { font-size: 24px; font-weight: 600; display: flex; align-items: center; gap: 12px; }
        .header .logo { width: 32px; height: 32px; }
        .card {
            background: white; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            padding: 20px; margin-bottom: 20px; max-width: 100%; min-width: 0; overflow-x: auto;
        }
        .card h2 { font-size: 18px; font-weight: 600; margin-bottom: 12px; color: var(--gray-700); }
        .muted { color: var(--gray-600); font-size: 14px; }
        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-weight: 500; margin-bottom: 6px; color: var(--gray-700); }
        .form-group input[type="text"], .form-group textarea {
            width: 100%; padding: 10px 12px; border: 1px solid var(--gray-300);
            border-radius: 6px; font-size: 14px; font-family: inherit;
        }
        .form-group textarea { resize: vertical; }
        .form-group input:focus, .form-group textarea:focus {
            outline: none; border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
        }
        .form-group .help { font-size: 12px; color: var(--gray-600); margin-top: 4px; }
        .quick-form { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 12px; }
        .quick-form .form-group { flex: 1 1 260px; min-width: 0; margin-bottom: 0; }
        .btn {
            display: inline-flex; align-items: center; gap: 8px; padding: 10px 20px;
            border-radius: 6px; font-weight: 500; font-size: 14px; cursor: pointer;
            border: none; transition: all 0.2s;
        }
        .btn-primary { background: var(--primary); color: white; }
        .btn-primary:hover { background: var(--primary-dark); }
        .btn-secondary { background: var(--gray-200); color: var(--gray-700); }
        .btn-secondary:hover { background: var(--gray-300); }
        .alert { padding: 12px 16px; border-radius: 6px; margin-bottom: 16px; }
        .alert-success { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        .alert-warning { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 10px 12px; text-align: left; border-bottom: 1px solid var(--gray-200); }
        th { font-weight: 600; color: var(--gray-600); font-size: 12px; text-transform: uppercase; }
        .account-link { color: var(--primary); text-decoration: none; }
        .account-link:hover { text-decoration: underline; }
        .badge {
            display: inline-block; padding: 2px 8px; border-radius: 4px;
            font-size: 12px; font-weight: 600; background: var(--gray-200); color: var(--gray-700);
        }
        @media (max-width: 768px) { .header h1 { font-size: 20px; } }
        @media (prefers-color-scheme: dark) {
            :root {
                --primary: #3b82f6; --primary-dark: #2563eb;
                --gray-50: #0d1117; --gray-100: #161b22; --gray-200: #30363d;
                --gray-300: #484f58; --gray-600: #8b949e; --gray-700: #c9d1d9; --gray-800: #f0f6fc;
            }
            body { background: #0d1117; color: var(--gray-800); }
            .card { background: #21262d !important; border: 1px solid var(--gray-200); box-shadow: none; }
            input[type="text"], textarea { background: #21262d !important; color: var(--gray-800); border-color: var(--gray-200); }
            .btn-secondary { background: var(--gray-200); color: var(--gray-700); }
            th, td { border-bottom-color: var(--gray-200) !important; }
            a { color: var(--primary); }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>
            <svg class="logo" viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg">
                <circle cx="16" cy="16" r="15" fill="#2563eb"/>
                <path d="M10 16l4 4 8-8" stroke="white" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            Spamtroll Anti-Spam
        </h1>
        <span class="badge"><?= spamtroll_h($level === 'reseller' ? 'Reseller whitelist' : 'Account whitelist') ?></span>
    </div>

    <?php if ($message !== ''): ?>
    <div class="alert alert-<?= spamtroll_h(in_array($messageType, ['success', 'warning'], true) ? $messageType : 'error') ?>">
        <?= spamtroll_h($message) ?>
    </div>
    <?php endif; ?>

    <?php if ($level === 'reseller'): ?>
    <div class="card">
        <h2>Managed accounts</h2>
        <p class="muted" style="margin-bottom: 12px;">Choose your account or a user created under your reseller account.</p>
        <table>
            <thead>
                <tr><th>Account</th><th>Type</th><th>Domains</th><th></th></tr>
            </thead>
            <tbody>
                <tr>
                    <td><?= spamtroll_h($actor) ?></td>
                    <td>Reseller (your account)</td>
                    <td><?= spamtroll_h(implode(', ', $accounts->get($actor)['domains'] ?? [])) ?></td>
                    <td><a class="account-link" href="?account=<?= rawurlencode($actor) ?>">Edit whitelist</a></td>
                </tr>
                <?php foreach ($managed as $info): ?>
                <tr>
                    <td><?= spamtroll_h($info['username']) ?></td>
                    <td>User</td>
                    <td><?= spamtroll_h(implode(', ', $info['domains'])) ?></td>
                    <td><a class="account-link" href="?account=<?= rawurlencode($info['username']) ?>">Edit whitelist</a></td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($managed)): ?>
                <tr><td colspan="4" class="muted" style="text-align:center;">No users under this reseller account.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <div class="card">
        <h2>Whitelist for <?= spamtroll_h($target) ?></h2>
        <p class="muted" style="margin-bottom: 16px;">
            Messages from addresses or domains on this list skip Spamtroll scanning for mail delivered to this account's domains.
            <?php if (!empty($targetDomains)): ?>
                Domains: <?= spamtroll_h(implode(', ', $targetDomains)) ?>.
            <?php else: ?>
                This account has no domains assigned; the list will apply if domains are added later.
            <?php endif; ?>
            The server-wide admin whitelist and blacklist still take precedence.
        </p>

        <form method="post" action="?action=account_whitelist_save">
            <input type="hidden" name="account" value="<?= spamtroll_h($target) ?>">
            <div class="form-group">
                <label for="whitelist">Whitelisted emails or domains</label>
                <textarea id="whitelist" name="whitelist" rows="4" placeholder="trusted@example.com, example.org"><?= spamtroll_h($currentWhitelist) ?></textarea>
                <p class="help">Separate entries with commas. Use an email address, domain (example.org) or @domain (@example.org).</p>
            </div>
            <button type="submit" class="btn btn-primary">Save Whitelist</button>
        </form>
    </div>

    <div class="card">
        <h2>Quick add</h2>
        <form method="post" action="?action=account_whitelist_add" class="quick-form">
            <input type="hidden" name="account" value="<?= spamtroll_h($target) ?>">
            <div class="form-group">
                <label for="whitelist_entry">Add email or domain to whitelist</label>
                <input type="text" id="whitelist_entry" name="whitelist_entry" placeholder="trusted@example.com or example.org">
            </div>
            <button type="submit" class="btn btn-primary">Add to Whitelist</button>
        </form>
    </div>

    <div class="muted" style="text-align: center; margin-top: 24px; font-size: 12px;">
        Spamtroll Anti-Spam &middot; <a href="https://spamtroll.io" target="_blank" rel="noopener">spamtroll.io</a>
    </div>
</div>
</body>
</html>
    <?php
}
