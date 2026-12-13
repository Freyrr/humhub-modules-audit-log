# Changelog

## 1.0.1 (December 13, 2026)

- Deleting a space no longer floods the audit log: the rows of the
  memberships and of the contents that go with it (also when the space goes
  with its owner) are marked `cascade: space_deleted`, the row of the space
  says how many they are, and the page folds them, says how many it does not
  show and opens them on request. Nothing is dropped, and the CSV is always
  complete. Rows written before this version are not marked.

Fixes of a second review:

- the files the users uploaded are in the package again: since HumHub 1.19
  their path is relative to the file storage, and every file was listed as
  missing. Storages that are not a local disk work too;
- the text of a post with a title is in the export, not only its title;
- long file names keep the id at their start and their extension;
- secrets inside the value of a setting are masked (`mailerDsn` with the
  password of the mail server, the access tokens of the OEmbed providers,
  addresses with a password), in the audit log and in the export;
- an administrator who impersonates a user is the actor of what they do,
  with the user in the details; the start and the end are recorded; the
  export cannot be asked for or downloaded while impersonating;
- what a killed export job left on the disk is deleted after a day, and a
  failed purge of the log no longer stops the expiry of the packages;
- an administrator no longer gets the pending export of the user, which
  they could not download;
- a name that matches two users (the username of one is the e-mail of the
  other) starts no export.

For the Marketplace:

- accessibility: the tabs of the page are marked as links with the current
  one; the heading of the page can be translated; the empty English message
  file is gone;
- documentation: `docs/README.md`, and `docs/DEVELOPER.md` for the tests and
  the development environment; shorter description.

## 1.0.0 (December 12, 2026)

First version.

- Database schema: `gdpr_tools_audit_event` for the audit trail,
  `gdpr_tools_export` for the export of the personal data;
- events wired to the lifecycle of HumHub: sign-ins, users, content,
  spaces, memberships, settings, modules;
- the audit recorder: sign-ins, users (created, approved, deactivated,
  soft-deleted — through the dedicated event of the core — deleted, and
  who asked for a deletion, recorded when the job is pushed), content
  removed and restored, spaces, memberships and roles, settings (only by
  a hand: web requests outside the queue jobs, not the own account of the
  actor, secrets masked, old values never), modules; never breaks the
  action it records;
- the export of the personal data: account and profile, settings of the
  account, content, comments, likes, files, spaces, follows, friends,
  the private messages the user wrote, the audit rows about the user; a
  ZIP with JSON files, a readable index and the files; other modules add
  their sections through `Exporter::EVENT_COLLECT_CONTRIBUTORS`;
  download bound to the session, expiry, every step in the audit log;
- the CSV of the audit log is safe to open in a spreadsheet: a cell
  starting with `=`, `+`, `-`, `@`, a tab or a carriage return is prefixed
  with an apostrophe, so it is shown as text instead of being run (CSV
  injection: HumHub only trims the names of the users, and the names
  reach the labels of the log);
- the export works for the largest accounts: every list is written to the
  package row by row instead of being held in memory, and what a row
  points to (containers, contents, names of friends and participants) is
  read with one query per batch of 500, never one per row;
- the administration (system administrators only): audit log with
  filters and CSV, exports with the export on behalf of a user, settings;
- "Your data" in the account menu of the users;
- the daily purge of the audit log and of the expired exports — the
  retention applies to the stored rows also when the recording is off;
  console `gdpr-tools/purge` and `gdpr-tools/export`;
- the column `token_hash` of the exports is gone: the download is bound
  to the session, never to a link;
- the caches the core writes on its own (the variables of the theme, the
  id of the administrators group, the auto-start of the tour) and the
  settings written in a web request with nobody signed in are not
  recorded: no hand, no accountability;
- the actions and the kinds of subject are translated on the page; the
  CSV keeps the stable codes;
- screenshots in English and Italian (`resources/screenshots`, `/it`),
  taken by `tests/bin/take-screenshots.py` from the development instance;
- translations: Italian, German;
- tests: Codeception unit and functional suites, green on MariaDB 11 and
  MySQL 8.4; the runner checks the install before running and never
  reuses incomplete containers;
- design and documentation: [DESIGN.md](DESIGN.md), [MANUAL.md](MANUAL.md).
