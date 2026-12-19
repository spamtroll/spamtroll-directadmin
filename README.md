# Spamtroll Anti-Spam for DirectAdmin

AI-powered spam detection plugin for [DirectAdmin](https://www.directadmin.com/) hosting panel. Integrates with [Spamtroll](https://spamtroll.io) to scan incoming emails in real-time using machine learning (RETVec + GPT).

## Scan limits

See [Limits and quotas](https://spamtroll.io/faq#limits) for current scan allowances, reset times and
request limits.

## Features

- **Real-time email scanning** via Exim ACL integration
- **AI-powered detection** using RETVec and GPT models
- **Admin panel** with Dashboard, Settings, Account Whitelists, and Logs tabs
- **Reseller and user whitelist panels** with per-account sender whitelists
- **Panel translations** following the logged-in DirectAdmin account language
- **24h statistics** with a breakdown by sender domain for mail marked as spam
- **Fail-open design** -- if the API is unreachable, Exim continues its normal checks without a Spamtroll verdict
- **CSRF and XSS protection** in the admin interface
- **Automatic log rotation** via logrotate
- **Auto-updates** via DirectAdmin Plugin Manager

## Requirements

- DirectAdmin >= 1.689.0
- Exim with Easy Spam Fighter and its `custom.post` hook
- DirectAdmin administrator access (root if installing from the command line)
- `curl`, `jq` (auto-installed if missing)
- A DirectAdmin platform API key from the [Spamtroll setup wizard](https://spamtroll.io/dashboard/setup)

## Installation

### DirectAdmin Plugin Manager (Recommended)

1. Download the latest [DirectAdmin plugin archive](https://spamtroll.io/download/spamtroll-directadmin.tar.gz)
2. At the **Admin Level**, open **Plugin Manager**.
3. Click **Upload Plugin** and select the file
4. The installer will set up the plugin and Exim hooks.

For an existing installation, use **Update** in Plugin Manager. DirectAdmin
may ask you to confirm your password. The updater keeps your saved plugin configuration.

### SSH / Command Line

Run the installer as root on the DirectAdmin host.

```bash
(
set -eu
archive=$(mktemp /tmp/spamtroll-directadmin.XXXXXX)
trap 'rm -f "$archive"' EXIT
mkdir -p /usr/local/directadmin/plugins/spamtroll
cd /usr/local/directadmin/plugins/spamtroll
curl -fL https://spamtroll.io/download/spamtroll-directadmin.tar.gz -o "$archive"
tar -xzf "$archive"
./scripts/install.sh
)
```

### Panel language

The admin, reseller and user panels follow the language selected for the
logged-in DirectAdmin account. DirectAdmin passes it to plugin scripts in the
`LANGUAGE` environment variable, and the plugin ships message catalogs for all
languages offered by DirectAdmin Evolution: čeština (cs), dansk (da), Deutsch
(de), español (es), فارسی (fa), français (fr), हिंदी (hi), magyar (hu), italiano
(it), 日本語 (ja), 한국어 (ko), lietuvių (lt), Nederlands (nl), polski (pl),
português (Brasil) (pt_BR), slovenčina (sk), slovenščina (sl), svenska (sv),
ไทย (th), Türkçe (tr), українська (uk) and 中文（繁體中文） (zh_Hant). English is
the default and the fallback for unknown languages or missing entries. Persian
uses a right-to-left layout.

## Configuration

### Admin Panel

1. Go to **DirectAdmin > Spamtroll Anti-Spam**
2. Navigate to the **Settings** tab
3. Enter your API key and enable spam filtering
4. Click **Save Configuration**, then use **Test Connection** to check the saved key.

### Manual (config file)

Edit `/usr/local/directadmin/plugins/spamtroll/data/spamtroll.conf`:

| Parameter | Default | Description |
|-----------|---------|-------------|
| `ENABLED` | `false` | Enable/disable spam filtering |
| `API_KEY` | _(empty)_ | Your DirectAdmin platform key in double quotes, e.g. `API_KEY="your_api_key_here"` |
| `LOG_LEVEL` | `info` | Logging verbosity: `debug`, `info`, or `error` |
| `TIMEOUT` | `5` | API request timeout in seconds |
| `DISABLE_RBL` | `false` | Skip Spamtroll IP/RBL and StopForumSpam checks for this plugin |
| `DISABLE_AI` | `false` | Skip the optional AI check for this plugin |

The plugin uses the fixed API base URL `https://api.spamtroll.io/api/v1`. It
adds `/scan/check` for scans and `/scan/status` for the connection test. The
scanner reads the file on each scan. Saving through the panel resets
`LOG_LEVEL` and `TIMEOUT` to their defaults.

If you changed the Exim hooks themselves, rebuild the Exim configuration:

```bash
cd /usr/local/directadmin && ./directadmin build exim_conf
```

## How It Works

```
Incoming Email
     |
     v
Exim pre-hook (acl_check_message.pre.conf)
     |
     v
/usr/local/bin/spamtroll-check   (headers from the ACL, body from the spool)
     |
     v
SpamAssassin/rspamd stage   (wipes X-Spam-*, writes its own verdict)
     |
     v
ESF custom.post hook (check_message.conf.custom.post, native X-Spam-Status)
     |
     v
ClamAV stage   (terminal accept; nothing after it runs)
     |
     v
Spamtroll API (RETVec + GPT analysis)
     |
     +---> blocked     ---> ACCEPT + X-Spamtroll-Status: spam, X-Spam-Status: Yes (native)
     +---> suspicious  ---> ACCEPT + X-Spamtroll-Status: suspicious (Sieve-optional)
     +---> safe        ---> ACCEPT + X-Spamtroll-Status: clean
     +---> no verdict  ---> ACCEPT, no header at all
```

**The plugin never rejects or defers a message.** Mark-only is the
permanent architecture: there is no blocking mode and none is planned.
Instead a `blocked` verdict is translated into the native
`X-Spam-Status: Yes` header, exactly like SpamAssassin/rspamd do, so
DirectAdmin handles it with its own machinery — the per-domain filter
files it into the user's Spam folder, autoresponders skip it. No user
configuration is needed; it works next to SpamAssassin/rspamd, and an
SA/rspamd `Yes` is never downgraded.

Two hooks make this work. The pre-scan hook
(`exim/acl_check_message.pre.conf`) runs first and publishes the
`X-Spamtroll-*` info headers. The SpamAssassin/rspamd stage in the
middle wipes every `X-Spam-*` header, so the post-scan hook
(`exim/check_message.conf.custom.post`, installed into the Easy Spam
Fighter `*.custom.post` slot) runs after it and adds the native
`X-Spam-Status: Yes` only when Spamtroll said spam and nobody else
flagged the message yet. The slot sits before the ClamAV stage, whose
stock file ends the DATA ACL with a bare `accept` — that is why the
hook cannot live in DirectAdmin's own `acl_check_message.post.conf`
slot, which never executes (verified live).

Anything that is not a verdict — API outage, exhausted quota, HTTP
error, missing script — leaves the message with no `X-Spamtroll-*`
header at all, rather than claiming it is clean. Losing correspondence
to a filter outage is worse than letting spam through.

A `suspicious` verdict is deliberately not mapped to anything native;
it stays visible as `X-Spamtroll-Status: suspicious` for optional
user-side Sieve rules:

```sieve
require ["fileinto"];

if header :is "X-Spamtroll-Status" "suspicious" {
    fileinto "Spam";
}
```

Authenticated SMTP submissions and mail injected over loopback
(Roundcube, `sendmail`, cron) are not sent to Spamtroll. They still go
through everything else DirectAdmin puts in the DATA ACL — ClamAV,
SpamAssassin, outbound limits.

## Panels and per-account whitelists

The plugin appears as a single entry in DirectAdmin's standard **Plugins** menu
for admins, resellers and users.

### Admin

The admin panel is accessible at **DirectAdmin > Spamtroll Anti-Spam**.

- **Dashboard** -- 24h email statistics, recent activity, top sender domains for mail marked as spam, and a Global Whitelist form to add one email address or domain from the home page. The **Blocked** label counts messages marked as spam. DirectAdmin applies your existing mail rules to those messages.
- **Settings** -- Enable or disable filtering, save the API key, set the global whitelist or blacklist, optionally disable RBL or AI checks, and run a connection or content test. Blacklist matches are marked as spam. The API URL, log level and timeout have no fields in the panel.
- **Account Whitelists** -- View all DirectAdmin accounts and edit the per-account whitelist for any user, reseller or admin account.
- **Logs** -- Real-time log viewer with color-coded entries (blocked, safe, error)

### Reseller and user

A reseller sees their own whitelist and the whitelists of users created under
their reseller account. A regular user sees only their own whitelist. These
panels do not show the API key, global settings, logs or the server-wide
whitelist. All three panels run as `root` through DirectAdmin's `*_run_as`
plugin settings so they can read DirectAdmin account metadata owned by
`diradmin`; DirectAdmin 1.689 or newer is required for reseller and user
root run-as support.

Per-account whitelists are stored in
`/usr/local/directadmin/plugins/spamtroll/data/whitelists/<username>.conf`.
The scanner checks the server-wide admin whitelist first, then the server-wide
admin blacklist, then the per-account whitelist for the owner of each recipient
domain. The per-account list applies only when all resolved recipient owners
allow the sender. Unknown or mixed owners fail safe to scanning.

## Verify the first scan

Send a benign email from a controlled external sender to a mailbox on the
server. Check the plugin’s **Logs** tab and the first scan in the Spamtroll
dashboard. Accepted mail with a scan verdict includes an
`X-Spamtroll-Status` header. Use the inbound SMTP path for this check.

## Testing

```bash
./tests/run-tests.sh          # exit-code contract, fail-open on every error path,
                              # argv hygiene, payload shape (needs bash 4+, jq)
php tests/api-error-shapes.php  # the four API error-body shapes
php tests/config-checks.php     # disable-check defaults and persistence
php tests/whitelists.php        # per-account storage and role authorization
php tests/i18n.php              # locale detection, fallbacks and catalog completeness
```

`tests/run-tests.sh` stubs `curl`, so it never touches the network and
never touches an installed plugin. It needs bash 4+; on macOS run it
under a container.

### CI gates

Every push and pull request to `main` runs `.github/workflows/qa.yml`.
The plugin installs as root and sits in Exim's DATA path. The frontend image
fetches an explicitly versioned GitHub release and verifies its SHA-256;
its deployed image serves the archive and matching version file under
`/download/`. Publishing source to `main` alone does not update that channel.
The public version is listed in the [update channel version file](https://spamtroll.io/download/spamtroll-directadmin.version).
Publishing an update requires changing the frontend’s release and checksum pins and deploying the verified image.

The gates live in `tests/ci/` rather than in `run:` blocks, so each one can be
reproduced locally with a single command:

```bash
./tests/ci/assert-suite.sh    # run-tests.sh, but a skipped test is a failure
./tests/ci/version-gate.sh    # plugin.conf == CHANGELOG == admin panel
sudo ./tests/ci/acl-gate.sh   # exim -bV, fail-open grep, 8 x exim -bh
```

`acl-gate.sh` needs Exim and uses a temporary scanner stub, configuration and
spool path. It never overwrites the installed scanner. Some DirectAdmin Exim
builds restrict alternative configuration paths; use a disposable container
for this gate rather than changing production Exim security settings:

```bash
docker run --rm -v "$PWD:/src:ro" ubuntu:24.04 bash -c '
  apt-get update -qq && apt-get install -y -qq exim4-daemon-light
  cp -r /src /work && cd /work && ./tests/ci/acl-gate.sh'
```

The remaining gates — ShellCheck `-S style`, `php -l` on 8.1 and 8.4, PHPStan
level 5 (`phpstan.neon`), the AlmaLinux 8 run of the suite, and the tarball
shape assertions — are defined inline in the workflow.

`sudo bash tests/log-permissions.sh` tests the installer, updater and real
logrotate against a temporary filesystem fixture. It requires Linux,
`python3`, `logrotate`, and the `admin` user and `mail` group. DirectAdmin's
rebuild command is stubbed; no mail service is restarted by the fixture.

Production audit and verified native update: [nawia, 2026-10-11](PRODUCTION-AUDIT-2026-10-11.md#deployment-addendum--2026-10-11-t-071).

## Updating

### Automatic

DirectAdmin periodically checks `version_url` from `plugin.conf` and shows
available updates in Plugin Manager. The native update action downloads
`update_url`, extracts it directly into the installed plugin directory and
runs `scripts/update.sh`. Version 1.1.3 was deployed through this native
mechanism on `nawia`; detection and the update action were verified. This
verification did not add an unattended update schedule.

### Manual

```bash
(
set -eu
archive=$(mktemp /tmp/spamtroll-directadmin.XXXXXX)
trap 'rm -f "$archive"' EXIT
cd /usr/local/directadmin/plugins/spamtroll
curl -fL https://spamtroll.io/download/spamtroll-directadmin.tar.gz -o "$archive"
tar -xzf "$archive"
./scripts/update.sh
)
```

The update script preserves your configuration and creates a backup of the Exim ACL before overwriting.
Back up the complete plugin and integration before updating. The archive has
`plugin.conf` at its root and excludes `data/`, preserving configuration and
directory permissions during native DirectAdmin extraction.

## Uninstallation

Via DirectAdmin Plugin Manager, or manually:

```bash
cd /usr/local/directadmin/plugins/spamtroll
./scripts/uninstall.sh
```

**Removed:**
- `/usr/local/bin/spamtroll-check`
- `/etc/exim.acl_check_message.pre.conf`
- `/etc/exim.easy_spam_fighter/check_message.conf.custom.post`

**Preserved (for potential reinstall):**
- Configuration file (`data/spamtroll.conf`)
- Log file (`/var/log/spamtroll.log`)

## Log Files

| File | Description |
|------|-------------|
| `/var/log/spamtroll.log` | Main log -- scan results, errors |
| `/var/log/spamtroll/quota_skipped.log` | Messages left unscanned after HTTP 402 |

Log format:
```
2026-02-04 12:34:56 [info] from=sender@example.com ip=1.2.3.4 status=blocked score=0.95
```

Both logs rotate weekly, keeping 12 rotations, with delayed compression.
New files are owned by `admin:mail` with mode `0660`, allowing the panel and
Exim to append after rotation. Version 1.1.3 repairs older log permissions
during installation or update without removing existing entries.

## Troubleshooting

**Plugin shows as disabled in DirectAdmin**
- Verify `active=yes` in `plugin.conf`
- Check DirectAdmin Plugin Manager for errors

**Emails are not being checked**
- Ensure `ENABLED=true` and `API_KEY` is set in the config file
- Verify both Exim ACL files exist: `ls -la /etc/exim.acl_check_message.pre.conf /etc/exim.easy_spam_fighter/check_message.conf.custom.post`
- Check that `spamtroll-check` is installed: `which spamtroll-check`
- Rebuild Exim config: `cd /usr/local/directadmin && ./directadmin build exim_conf`

**API connection fails**
- Use the panel's connection test, which calls the authenticated `/scan/status` endpoint
- Verify your API key at [spamtroll.io/dashboard](https://spamtroll.io/dashboard)
- Check that the server can reach `https://api.spamtroll.io`. The panel connection test uses its own timeout.

**Permission errors in admin panel**
- Configuration directory should be owned by `admin:mail` with mode `750`; the configuration file must be readable by `mail` and writable by `admin` (`640`, or `660` after a panel save)
- Per-account whitelist directory should be owned by `admin:mail` with mode `2750`; whitelist files are `admin:mail` with mode `640`
- Main and quota-skipped logs should be owned by `admin:mail` with mode `660`

## File Structure

```
/usr/local/directadmin/plugins/spamtroll/
|-- plugin.conf              # Plugin metadata
|-- admin/
|   `-- index.html           # Admin panel (PHP/CGI)
|-- reseller/
|   `-- index.html           # Reseller whitelist panel
|-- user/
|   `-- index.html           # User whitelist panel
|-- assets/
|   `-- spamtroll-logo.svg   # Logo
|-- data/
|   |-- spamtroll.conf       # Runtime configuration
|   |-- whitelists/          # Per-account whitelists (<username>.conf)
|   `-- cache/               # Stats cache
|-- exim/
|   |-- acl_check_message.pre.conf   # Pre-scan hook (X-Spamtroll-* headers)
|   |-- check_message.conf.custom.post  # Post-scan hook (native X-Spam-Status)
|   |-- spamtroll-check      # Email check script
|   `-- spamtroll-logrotate  # Logrotate config
|-- hooks/
|   |-- admin_txt.html       # DA hook for admin menu
|   |-- reseller_txt.html    # DA hook for reseller menu
|   `-- user_txt.html        # DA hook for user menu
|-- images/
|   |-- admin_icon.svg       # Admin menu icon
|   |-- reseller_icon.svg    # Reseller menu icon
|   `-- user_icon.svg        # User menu icon
|-- lang/
|   |-- en.json              # English source catalog
|   `-- <locale>.json        # DirectAdmin language catalogs
|-- lib/
|   |-- api.php              # API client library
|   |-- config.php           # Configuration manager
|   |-- i18n.php             # Locale detection and translation helper
|   |-- stats.php            # Statistics collector
|   |-- whitelists.php       # Per-account whitelist store and accounts
|   `-- whitelist-panel.php  # Reseller/user whitelist panel
`-- scripts/
    |-- install.sh           # Installation script
    |-- uninstall.sh         # Uninstallation script
    `-- update.sh            # Update script
```

Development-only files — `tests/`, `.github/`, `phpstan.neon` — are not copied
into the tarball, and the Package gate asserts that they never appear in it.

## Support

- Website: [spamtroll.io](https://spamtroll.io)
- Email: [support@spamtroll.io](mailto:support@spamtroll.io)
- Issues: [GitHub Issues](https://github.com/spamtroll/directadmin-plugin/issues)

## License

[MIT](LICENSE)
