# Changelog

All notable changes to the DirectAdmin Plugin will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.3.1] - 2026-12-30

### Fixed
- The admin panel's test-email scan no longer sends the administrator's `REMOTE_ADDR` (or `127.0.0.1` behind DirectAdmin's CGI wrapper) as `ip_address` of the sample content. The field is omitted; the API makes it optional and the panel UI only reads status and score.

## [1.3.0] - 2026-12-18

### Added
- Add per-account sender whitelists. DirectAdmin users can open Spamtroll and manage the whitelist for mail sent to their domains. Resellers can manage their own whitelist and the whitelists of users created under their account. Admins can still manage the server-wide global whitelist and can view and edit every account whitelist from the new Account Whitelists tab.
- Add reseller and user plugin pages and menu hooks, so the plugin link appears in all three DirectAdmin roles. Plugin access is now `access=user`. All role panels run as `root` through DirectAdmin run-as support so they can read DirectAdmin account metadata and write whitelist files; the minimum DirectAdmin version is now 1.689.
- Add translations for the admin, reseller and user panels in all DirectAdmin Evolution languages (cs, da, de, es, fa, fr, hi, hu, it, ja, ko, lt, nl, pl, pt_BR, sk, sl, sv, th, tr, uk and zh_Hant). The plugin follows the DirectAdmin account language passed in `LANGUAGE` and falls back to English; Persian uses a right-to-left layout.

### Fixed
- Fix the standard DirectAdmin menu hooks. The previous `hooks/admin_txt.html` used an invalid token format and DirectAdmin did not render a menu link. Admin, reseller and user hooks now use standard HTML links.
- Make the scanner read envelope recipients from the Exim ACL, resolve the DirectAdmin owner of each recipient domain from `/etc/virtual/domainowners`, and skip scanning only when the sender is whitelisted for all resolved recipient owners. Unknown or mixed owners fail safe to scanning. The server-wide admin whitelist still has priority, and the server-wide admin blacklist still wins over a per-account whitelist.

### Changed
- Install and update create or repair the per-account whitelist directory with owner `admin:mail` and mode `2750` so panels can save lists and Exim can read them.
- Add regression tests for per-account whitelist storage, reseller/user/admin authorization, scanner matching and role panel packaging.

## [1.2.3] - 2026-12-18

### Added
- Add "Disable RBL checks" and "Disable AI check" settings to the admin panel. The scanner sends them as `disabled_checks` in scan requests, so the backend skips the IP/RBL stage or the AI stage for this plugin. Both remain off by default and old configurations keep all checks enabled.

## [1.2.2] - 2026-12-18

### Added
- Add a Quick Whitelist form to the dashboard home page so an admin can add one email address or domain without opening Settings. Existing whitelist entries and the rest of the configuration are preserved; invalid entries and duplicates are rejected.

### Fixed
- Fix horizontal scrolling in the two-column admin panel layout. The container uses the full available width, flex columns can shrink, cards can scroll wide tables internally, and narrow screens stack cleanly.
- Remove the separate Spamtroll admin menu section from the Evolution skin. The plugin now appears as a single entry in the standard Plugins menu.

## [1.2.1] - 2026-12-01

- Refer to the [Spamtroll limits and quotas FAQ](https://spamtroll.io/faq#limits) for current scan allowances and reset times.

## [Unreleased]

## [1.2.0] - 2026-11-19

### Added
- Spamtroll spam verdicts add `X-Spam-Status: Yes` so enabled DirectAdmin spam filters can route flagged messages using their existing policy. Existing SpamAssassin and rspamd spam verdicts are preserved. Suspicious verdicts remain available in `X-Spamtroll-Status`.

### Changed
- Spamtroll marks messages with verdict headers without rejecting or deferring mail.
- Install and update place the native marking hook in the Easy Spam Fighter post-scan slot, after SpamAssassin or rspamd and before ClamAV can finish the DATA ACL. Installation and updates verify that this slot is available.

## [1.1.3] - 2026-10-11

### Fixed
- Package `plugin.conf` and lifecycle scripts at archive root. Native DirectAdmin updates previously reported success while extracting a nested `spamtroll/` copy and leaving the active version unchanged. Exclude `data/` and normalize archive ownership to root to preserve existing settings and permissions.
- Keep scanner and dashboard logs writable after rotation (`admin:mail`, mode `0660`). Updates repair the permissions left by older versions while preserving existing logs and configuration.
- Provision and rotate the quota-skipped log so Exim can record HTTP 402 responses without write access to `/var/log`.

### Added
- Lifecycle regression covering upgrade permission repair, repeated updates, fresh installation and real log rotation.
- Run the Exim ACL gate with a temporary scanner stub and verify that subsequent DATA ACL rules still execute, including loopback submissions.

## [1.1.2] - 2026-10-04

### Fixed

- Publish checksums with portable filenames so downloaded assets verify in their own directory.
- Exclude macOS resource metadata when building the archive locally.
- Include the MIT license, installation guide and changelog in the distribution archive; the package CI gate requires all three files.
- Point installation instructions at the existing download endpoint and describe the Exim integration accurately: it adds verdict headers and never rejects or defers messages.

### Added

- Marketplace submission draft with supported features, installation requirements, verified delivery URLs and outstanding catalogue-access requirements.

## [1.1.1] - 2026-08-24

### Added

- **Continuous integration.** `.github/workflows/qa.yml` runs eleven gates on every
  push and pull request to `main`: `bash -n` and ShellCheck (`-S style`, no
  suppressions, no `.shellcheckrc`) over every script discovered by shebang; the
  regression suite on both bash 5.2 and bash 4.4 (AlmaLinux 8, the oldest bash
  DirectAdmin realistically runs); `php -l` and the API error-shape assertions on
  PHP 8.1 and 8.4; PHPStan level 5 with no baseline; three-part validation of the
  Exim ACL; and a build of `plugin.tar.gz` with assertions on its contents,
  permission bits and absence of dev files. `main` is the release channel — the
  frontend image clones it at build time — so until now nothing stood between a
  merge and a customer's Plugin Manager.
- **`.github/workflows/release.yml`** builds the artefact under the names
  `plugin.conf` promises (`spamtroll-directadmin.tar.gz` plus a plain-text
  `spamtroll-directadmin.version`), checks the tag against `plugin.conf`, publishes
  SHA256SUMS and attaches everything to the GitHub release. It is a review and
  audit point, not a delivery mechanism: DirectAdmin still fetches from
  `update_url`, which the frontend image serves.
- **`tests/ci/acl-gate.sh`** validates `exim/acl_check_message.pre.conf` three ways —
  `exim -bV -C` parses it inside a scaffold config, a grep over the
  comment-stripped file rejects every verb that can stop a message
  (`deny`/`defer`/`drop`/`discard`/`require`), and `exim -bh` replays eight real
  SMTP sessions against a stub check script, one per exit code plus both loopback
  addresses. The fail-open contract is now measured on a real MTA rather than
  asserted by reading the file.
- **`tests/ci/assert-suite.sh`** wraps `tests/run-tests.sh` and fails on a skipped
  test. The suite exits 0 when it skips the MIME assertions for a missing `python3`,
  so a runner image change could have deleted that coverage in silence.
- **`tests/ci/version-gate.sh`** requires `plugin.conf`, the newest `CHANGELOG.md`
  release and the admin panel to name the same version.
- **`phpstan.neon`** with `fileExtensions: [php, html]`, so `admin/index.html` — 1200
  lines of forms and output escaping that PHPStan would otherwise skip over its
  extension — is analysed.
- **`.github/dependabot.yml`** for the `github-actions` ecosystem. The workflows pin
  every action to a commit SHA because this repository's artefact runs as root on
  customer machines; without Dependabot those pins would simply freeze.

### Fixed

- **Mail injected over IPv6 loopback was scanned instead of skipped.** The ACL's
  exclusion read `!hosts = 127.0.0.1 : ::1`, but Exim splits host lists on colons
  and treats `::` as the escape for a literal colon, so `::1` parsed as the element
  `:1` — "malformed IPv6 address or address mask" — and matched nothing. Roundcube,
  `sendmail` and cron submissions over IPv6 therefore got `X-Spamtroll-Status`
  headers on the customer's own outbound mail, consumed scan quota, and could be
  marked spam in the sender's own mailbox. The list separator is now set explicitly
  (`<; 127.0.0.1 ; ::1`). Found by `tests/ci/acl-gate.sh`, which reproduces it as a
  failing case; the IPv4 half of the exclusion always worked.
- **The admin panel advertised the wrong version.** `admin/index.html` hardcoded
  `v1.0.0` in its footer, so the whole of the 1.1.0 release showed the previous
  version to every admin who opened the panel. The footer now reads `version=` out of
  `plugin.conf`, and `tests/ci/version-gate.sh` rejects any version literal in the
  file.

## [1.1.0] - 2026-08-24

> **Note on 1.0.0.** `plugin.conf` shipped `version=1.0.0` while this file jumped
> straight from `[0.1.0]` to `[Unreleased]` — 1.0.0 was released without a changelog
> entry. The gap is left visible on purpose rather than backfilled with a guess; the
> CI gate proposed in `spamtroll/docs/plans/PLUGIN_DIRECTADMIN_CI.md` makes that
> class of drift impossible to repeat.
>
> This release is what makes the fixes below **reachable by existing installations**.
> DirectAdmin compares the installed version against `version_url`; with both at
> 1.0.0 the corrected plugin was published but never offered as an update.

### Security
- **API key no longer reaches `argv`** (`exim/spamtroll-check`). The key was passed to `curl` as `-H "X-API-Key: …"`, once per delivered message; `/proc/<pid>/cmdline` is world-readable on a stock DirectAdmin install, so any shell user on a shared server could read the owner's key out of `ps`. It now travels over a curl config file on a pipe (`-K <(…)`). The message payload moved out of `curl -d` and `jq --arg` into `jq`'s environment for the same reason — `/proc/<pid>/environ` is 0400.
- **Stored XSS in the admin dashboard, triggered by a remotely sent email.** `admin/index.html` echoed `strtoupper($entry['status'])` unescaped. `status` is parsed back out of the plugin's own log line, which is built from message headers, so a `To:` header shaped like `x" status="<svg onload=alert(1)>" y="` injected a `status` field the parser preferred, executing script in the DirectAdmin admin's session. Two independent fixes: `spamtroll-check` strips quotes, backslashes, newlines and control characters from every value it logs, and the panel maps the verdict through a fixed table so only `BLOCKED`/`SUSPICIOUS`/`SAFE`/`ERROR`/`UNKNOWN` can be rendered. Remaining unescaped `<?=` sinks (message type, chart titles, config paths) were escaped as well.
- **`accept` at the top of the Exim ACL disabled DirectAdmin's own scanning.** The file is included at the start of `acl_check_message`, and `accept` ends evaluation of the whole ACL — so ClamAV (`malware = *`), SpamAssassin, outbound limits and any admin rules were skipped for all authenticated SMTP and all loopback-submitted mail. Replaced with negative conditions on the `warn` verb, which lets evaluation continue.
- **Argument splitting hardened against sender-controlled quotes** (W8). Message-derived values are passed base64-encoded behind a one-letter marker: the base64 alphabet has no whitespace or quotes, and the marker keeps every argument non-empty. Verified against Exim 4.98.2 that the previous `"${sg{$h_subject:}{\\n}{}}"` form splits `Re: "pilne" sprawy` into three arguments under `${run,preexpand}` and shifts every later argument, while the base64 form is stable under both preexpand and the modern split-then-expand default.
- **`Authentication-Results` is no longer forwarded to the API.** On a directly receiving MTA every copy of that header arrived with the message, and the backend grants a negative (ham) score for any `spf=pass` / `dmarc=pass` substring in it — handing the sender a switch for lowering their own score. DKIM is now covered properly by `raw_message`.
- `TIMEOUT` and `API_KEY` are validated before being written into the curl config file, so a hand-edited config file cannot inject curl options. The `API_URL` value stored in the config file is now genuinely ignored, as the comment above it always claimed — honouring it turned a config write into an API-key exfiltration primitive.
- Explicit `CURLOPT_SSL_VERIFYPEER` / `CURLOPT_SSL_VERIFYHOST`, `CURLOPT_FOLLOWLOCATION => false` and an https-only protocol restriction in `lib/api.php` and `lib/config.php`; `--proto '=https'` in `spamtroll-check`.

### Fixed
- **The spam verdict was unreachable — the filter marked nothing.** `${run{…}{$runrc}{2}}` expands its *second* branch for every non-zero exit code, so `exit 1` (blocked) produced the literal `"2"` and the rule adding `X-Spamtroll-Status: spam` was dead code. The run item now yields `$runrc/$value`, carrying both the exit code and the score.
- **Plugin updates were a no-op on the Exim ACL.** `install.sh` symlinks `/usr/local/bin/spamtroll-check` at the copy inside the plugin directory; `update.sh` then ran `cp` onto that symlink, i.e. the file onto itself. GNU `cp` refuses and exits 1, and `set -e` ended the script before the ACL, logrotate and Exim rebuild. `update.sh` now re-links the way `install.sh` does, sets `pipefail`, adds the missing `chown root:root` on the ACL and an `ERR` trap so a failure is visible in DirectAdmin.
- **`uninstall.sh` deleted the admin's own Exim rules.** `/etc/exim.acl_check_message.pre.conf` is a documented DirectAdmin extension point, not a file owned by this plugin. It now restores the newest backup that does not contain our own ACL, and only removes the file when there is no pre-install backup.
- **Only ~500 bytes of the body were ever scanned.** `$message_body` is capped by the main option `message_body_visible` (default 500), which cannot be set from an ACL file, so `substr{0}{50000}` and `MAX_BODY_SIZE` were dead code. The body is now read from the spool `-D` file, which Exim has flushed and fsynced before the DATA ACL runs.
- **Body and subject reached the API still MIME-encoded**, so `content_analysis`, `bayes` and `retvec` scored base64 and quoted-printable noise — a large part of the false-positive rate on Polish mail. The body is MIME-decoded with `python3`'s `email` package when available (raw wire form otherwise). The subject was already RFC 2047-decoded by Exim's `$h_subject:`; that is now stated in the ACL rather than worked around.
- **`raw_message` is now sent**, so the backend runs a real RFC 6376 cryptographic DKIM verification instead of the weak "a `DKIM-Signature` header exists and its `d=` aligns" fallback, which a sender can fake by pasting a header. Omitted, deliberately, when the reconstructed message is not 7-bit clean or exceeds 120 KB — `jq` substitutes U+FFFD for invalid UTF-8, and a `raw_message` that fails verification is worse than none because it suppresses the header-only fallback.
- **`List-Unsubscribe`, `List-Id` and `Precedence` are now sent** — the `sender_context` stage reads all three, and without them newsletters and transactional mail never got their symbol.
- **`suspicious` was reported as `clean`.** It now has its own exit code and its own `X-Spamtroll-Status: suspicious` header. Exit code 2, which the script documented but never returned, now covers every no-verdict path (quota exhausted, non-2xx, unparseable body, plugin disabled), so those messages pass through unmarked instead of being stamped `clean`.
- **`lib/api.php` returned the boolean `true` as an error message.** The rate limiter and Fiber's error handler both reply `{"error": true, "message": "…"}`, so the panel showed `Test failed: 1`. All four documented error-body shapes are now reduced to one, keeping the application code and the 402 `usage` block that was being discarded, with a per-status fallback for uninformative bodies (401 and 403 are distinguished).
- **"Test connection" always failed.** `SpamtrollConfig::testConnection()` built its URL with `str_replace('/scan/check', …)` on a value that has held the base URL since `api_url` was pinned, so every test requested `/api/v1` and told admins with a perfectly good key "API returned HTTP 404".
- Config parser now trims whitespace around values, so a hand-written `ENABLED = true` no longer silently disables the plugin.
- Added the missing `.alert-warning` CSS class used by the quota banner.
- **K1**: Added CSRF token protection to admin panel forms (DirectAdmin requirement)
- **K2**: Moved config file from /etc/spamtroll.conf to plugin data directory (fixes permission issue — admin panel runs as diradmin, not root)
- **K3**: Replaced PHP superglobals with DA environment parsing (parse_str/getenv) for CGI compatibility
- **W1**: Fixed potential XSS in score display (added htmlspecialchars)
- **W2**: Fixed lastEntries collecting oldest instead of newest log entries
- **W3**: Moved stats cache from world-readable /tmp to plugin data directory
- **W4**: Replaced `systemctl restart exim` with `da build exim_conf` for proper DA integration
- **W5**: Added ACL backup in update.sh before overwriting
- **W9**: Replaced unsafe `source` config loading with safe key=value parsing in spamtroll-check
- **W10**: Added body size limit in Exim ACL configuration
- **M3**: Fixed regex patterns for parsing quoted config values
- **M5**: Added API key format validation on save
- Server-side CSRF token validation (was only in forms, not verified on POST)
- Logrotate config now installed/removed/updated by lifecycle scripts
- SpamtrollAPI CGI compatibility ($_SERVER → getenv for REMOTE_ADDR)

### Added
- `X-Spamtroll-Score` header, carrying the numeric score the ACL comment has been promising. The value can only be what a numeric regex captured, so nothing from the message can reach a header.
- `tests/run-tests.sh` — 39 assertions over the exit-code contract, the fail-open guarantee on every error path (402, 429, 401, 403, HTML error pages, empty and unparseable bodies, curl failures, timeouts, unconfigured plugin), argv hygiene and payload shape. Stubs `curl`, so it touches neither the network nor an installed plugin.
- `tests/api-error-shapes.php` — 13 assertions over the four API error-body shapes.
- **Quota-aware fail-open** in the Exim ACL hook (`exim/spamtroll-check`). The script now captures the HTTP status code via `curl -w "\n%{http_code}"`; when the API returns 402 the script appends a one-line entry to `${LOG_DIR}/quota_skipped.log`, logs at WARN, and exits 0 (accept the message without scanning). Blocking legitimate mail because the user's plan ran out of paid scans was the wrong call.
- Admin panel now reads `quota_skipped.log` and shows a warning banner with the trailing-7-day count, the most recent timestamp, and an "Upgrade your plan →" CTA. Hidden when there are no entries in the window so a healthy account doesn't see it.
- Professional README.md with installation, configuration, and usage documentation
- MIT License
- **W6**: Pluggable menu support for DirectAdmin Evolution skin (images/menu.json)
- **W7**: Added version_url to plugin.conf for automatic update checking
- **M4**: Added logrotate configuration for /var/log/spamtroll.log
- Hourly activity bar chart on Dashboard (24h, safe/blocked breakdown)
- Whitelist/blacklist functionality — bypass or block emails by sender/domain
- Manual email content test from admin panel Settings
- API usage/quota display after successful connection test
- CSV export of statistics from Dashboard
- Log filtering by text search and status (All/Blocked/Safe/Error)
- Auto-refresh for log viewer (10s interval, state persisted in URL)
- Button loading states with "Processing..." feedback
- Confirmation dialog when disabling spam filtering

### Changed
- Messages the plugin could not get a verdict for no longer receive `X-Spamtroll-Status: clean`. They now arrive with no `X-Spamtroll-*` header at all. Sieve/Procmail rules that treated a missing header as suspicious need to be aware of this; the plugin remains fail-open in every case.
- `README.md` now describes what the ACL actually does: header-only verdicts, no `deny`/`defer`, and the fact that skipping outbound mail applies to the Spamtroll check only, not to DirectAdmin's ClamAV and SpamAssassin.
- Config file location: /etc/spamtroll.conf → plugin/data/spamtroll.conf
- Config permissions: 600 root:root → 660 diradmin:diradmin
- Log file permissions: 644 → 640 root:diradmin
- Build script excludes dev files and unused assets from distribution
- Recent Activity shows 25 entries (was 10)
- System Information shows file size, permissions, and modification date
- SpamtrollAPI reactivated for email testing and usage checks

### Removed
- Orphan WordPress uninstall.php (referenced $wpdb, WP_UNINSTALL_PLUGIN)
- Dead JavaScript for CSRF token fetch (guard always exited early)
- Removed DA-managed fields from plugin.conf (installed, *_script)

## [0.1.0] - 2026-02-04

### Added
- DirectAdmin plugin for Spamtroll spam detection integration
- Moved from root directory to `integrations/directadmin-plugin/`
