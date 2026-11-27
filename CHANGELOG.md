# Changelog

## 1.5.0 — 2026-11-27

### Added
- **Charts in the app:** "Status share" donut beside a "Mail per hour" stacked bar chart on the Mail log page.
  Click a donut segment or legend row to filter by status; click an hour bar to filter the table to that hour
  (kept in the URL as `&hour=`). SVG/CSS only, no chart library.
- **Weekly and monthly reports:** weekly on a chosen weekday (covers the 7 days before), monthly on the 1st
  (covers the previous month). Per-day table, top senders / domains / problems for the whole period.
  "Send report now" can send a day, a week or a month. New subject placeholder `{period}`.
- **Chart images in e-mail reports:** status donut + mail per hour (daily) or per day (weekly/monthly), drawn
  on the server with PHP GD and embedded as inline images. No external chart service. Setting "Include charts".
- The scheduler indexes each finished day once an hour, so weekly/monthly reports keep data after
  `mail.log` is rotated. The cache keeps at least 14 days (weekly on) or 62 days (monthly on).
- App version in `app/VERSION`, shown at the bottom of the side menu and by `deploy.sh update` / `status`.
- `deploy.sh`: one-command update from a package or from git, with backup, PHP syntax check, change list,
  targeted restarts, health check and automatic rollback.

### Changed
- Side menu no longer shows the username and Sign out; the bottom shows the app version and server name.
- User menu in the top bar (avatar + username): Settings and Sign out.
- PHP image now includes GD (with FreeType) and DejaVu fonts — the image is rebuilt on update.
- `.gitignore` covers the database, `.env*`, keys/certificates, backups, packages and logs.

### Fixed
- "Clear hour" button was visible when no hour was selected.
- Problem-message time in reports no longer wraps.

### Security
- Sign out only via POST with a CSRF token.

## 1.4.0 — 2026-11-11

### Fixed
- Parser ran out of memory on days above ~250k lines: messages are now written to SQLite as soon as Postfix
  logs `removed` (1.5M lines/day tested, ~45 MB RAM).
- Messages queued on one day and delivered the next showed "null sender"; they now take sender, size,
  client and subject from the earlier day.
- `NOQUEUE: milter-reject` counted as Rejected; `warning:` lines get their own Warning status.
- Spam-heavy days no longer lose rejects after 20,000 events (limit 200,000).
- Late log lines after `removed` no longer create a broken duplicate message.
- Single parse lock (old per-day lock files are removed).
- "Next day" disabled on today; "Today" button always uses the server's current date.
- Expired login form shows "session expired" instead of a bare CSRF error.

### Changed
- Message details stored compressed (cache ~45% smaller); expired days are vacuumed.
- Log files older than the selected day are skipped.
- Fonts and icons served locally (no Google Fonts / jsdelivr).

### Security
- Strict Content-Security-Policy, no inline scripts; Secure session cookie behind HTTPS; nginx hides its version.
- Static files have version stamps, so browsers pick up updates without a hard refresh.

## 1.0.0 — 2026-11-03
- First version: Docker Compose (nginx + php-fpm + scheduler, host network), Postfix log parser with
  SQLite cache, mail log page with filters, search and detail drawer, daily HTML e-mail report, settings.
