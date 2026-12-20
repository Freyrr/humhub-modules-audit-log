# Changelog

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
