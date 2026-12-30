# Changelog

## 1.0.5 (December 30, 2026)

- A sign-out names the user who signed out under "Who", like the
  sign-in: the Actor filter finds both. It showed "no user" because the
  row is written after HumHub has signed the user out. The sign-outs
  recorded before stay as they were. The update changes nothing in the
  database.
- Fixed: on MySQL the count of the sign-ins refused during the delay was
  stored as `1.0`, `2.0`; it is an integer now, as on MariaDB.

## 1.0.4 (December 30, 2026)

Answers the review of 1.0.3 on the Marketplace. The update from 1.0.3
changes nothing in the database.

- Fixed: a successful calendar sync was recorded as "sign-in failed". The
  Calendar checks the credentials of a CalDAV client as an account
  password first and as a token second; the failures of a request are now
  written at its end, and only if it ends with nobody signed in.
- The attempts HumHub refuses during its sign-in delay are counted on the
  row of the failure before them (`refused: n`), not written one by one:
  the log stays readable during an attack.
- A setting stored for the first time is "set for the first time", no
  longer "changed": the first save of Settings > General stored defaults
  that had never been stored and showed them as changes.
- Fixed: signing out while impersonating a user left the impersonation
  without an end. Its end is recorded (`ended_by: sign-out`), and the
  sign-out has the administrator as actor.

## 1.0.3 (December 26, 2026)

- New: failed sign-ins on existing accounts are recorded, with the account
  as subject. Nothing typed is recorded — not the password, and not a name
  that is no account, which is often a password typed in the wrong field.
- New: a sign-in made by the cookie of "remember me" says
  `remembered: true`.
- New setting "Keep the sign-ins for": the sign-ins, most of the log and
  the most personal part of it, can be kept for less time than the rest
  (0, the default, keeps them as long as the rest).
- Faster page on large logs: the rows folded under a deleted space are
  found through an indexed column instead of the text of the details.
  Measured on two million rows: about fifteen seconds for every opening
  of the page without filters before, a third of a second now. The update
  adds the column and fills it for the rows marked before: on a very
  large log this takes a while, once.
- Switching the recording on again leaves a row "audit log enabled",
  like the switching off; the setting is no longer recorded a second time.
- Documentation: the manual and the design said that HumHub 1.19 has no
  event for failed sign-ins; it has one, now used. They also say why the
  external accounts linked to users (LDAP, single sign-on) are not
  recorded.

## 1.0.2 (December 24, 2026)

Answers the review of 1.0.1 on the Marketplace. The update from 1.0.0 or
1.0.1 changes nothing in the database; the rows already written stay as
they are.

- Fixed: saving a settings page without changing anything recorded every
  setting of the form as "changed" under the name of the administrator.
  HumHub triggers its update event also when nothing was modified: now
  only a value that really changed is recorded. "Flush Caches" no longer
  records a change of theme: HumHub writes again the theme in use.
- Fixed: every request to the REST API with a token or a password was
  recorded as a sign-in. Those requests are authenticated one by one, no
  session is opened: they are no longer recorded.
- Fixed: users deleted with their contributions kept were shown as
  "deleted (recoverable)"; HumHub anonymises them and they cannot be
  restored. They are now "deleted, contributions kept". Contents in the
  trash stay "deleted (recoverable)".
- Faster: the update of a membership that HumHub writes at every visit of
  a space no longer reads the user before knowing there is something to
  record.
- New: the groups of users — members added and removed, made group
  managers, groups created and deleted. Rows of the administrators group
  say `administrators: true`: that is how a user becomes a system
  administrator.
- New: permissions changed, of the groups, of the roles in the spaces and
  the defaults of all spaces and profiles.
- New: passwords changed, by the user, by an administrator or through the
  "forgotten password" link — only the fact, never anything of the
  password.
- Documentation: the README says that the names of deleted users stay in
  the log until the retention ends; "no secret values" became "the known
  secret settings are masked", which is what the module can promise; the
  manual lists what is still not recorded. New screenshot.

## 1.0.1 (December 23, 2026)

No change in the behaviour of the module: an update from 1.0.0 changes
nothing in the database and keeps the log and the settings as they are.

- Tests against the core of HumHub: the tables and columns the module
  reads, the classes and methods it uses, and every event it listens to,
  exercised through HumHub itself. A new version of HumHub that stops
  sending an event now fails a test instead of leaving the log silent.
- Checked on HumHub 1.19.0, 1.19.5 and 1.19.6, on MariaDB 11 and MySQL
  8.4, and on the update from 1.0.0 (the developer documentation, in
  `docs/DEVELOPER.md`, explains how to run the checks).

## 1.0.0 (December 20, 2026)

First release. Audit Log is the audit log of GDPR Tools 1.0.1, never
published, as a module of its own: the export of the personal data is not
part of it (the Legal Tools module of HumHub is the place for it).

- Audit log of the administrative actions: sign-ins and sign-outs, users
  created, approved, deactivated and deleted (also who asked for the
  deletion), content removed and restored, spaces, memberships, settings
  and modules.
- What an administrator does while impersonating a user is recorded under
  the name of the administrator, with the user in the details; the start
  and the end are recorded.
- The memberships and contents that go with a deleted space are marked
  `cascade: space_deleted` and folded under the row of the space, which
  says how many they are; the CSV is always complete.
- Filters by period, category, actor and subject; CSV download, itself
  recorded, with the cells a spreadsheet would read as a formula made text.
- No IP addresses, no content of posts, no secret values (by the name of
  the setting and by its value), no old values of settings.
- Retention of 30 to 3650 days (365 by default), purged by the daily cron
  also when the recording is switched off; `yii audit-log/purge`.
- System administrators only. English, Italian and German.

Changes from the audit log of GDPR Tools 1.0.1:

- enabling the module no longer logs the errors "Audit failed … The table
  does not exist": the core registers the handlers of a module before its
  migrations create the table, and while the module is not installed the
  recorder now skips silently. A table missing from an installed module is
  still logged as an error;
- the signature of the system (`system.rev.signature`) and the cache of the
  theme (`themeParents`), which the core writes again at every module
  enabled or disabled, are no longer recorded as changes of settings: the
  row of the module is the decision;
- the table is `audit_log_event`, the settings of the export are gone.
