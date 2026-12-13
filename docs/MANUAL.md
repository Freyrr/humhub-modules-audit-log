# Manual

GDPR Tools does two jobs: it lets your users download their personal data
on their own, and it keeps a structured audit log of the administrative
actions for the administrators.

## For the users: your data, in your hands

From the menu of your account you find **Your data**. The page explains
what the export contains — your account and profile, the settings of
your account, your posts and other content, comments, likes, uploaded
files, spaces, follows and friends, the private messages you wrote, and
the audit rows about you — and lets you ask for it. The export is prepared
in the background — on a large account it takes a while — and you get a
notification when it is ready. You then have some days (seven, unless the
administrators changed it) to download it; afterwards the file is deleted
and you can ask for a fresh one.

The package is a ZIP with three parts:

- **`index.html`** — open it in your browser: a readable summary of
  everything, section by section;
- **`data/*.json`** — the same data in a machine-readable format, as the
  GDPR requires: you can hand them to another service or process them
  yourself;
- **`files/`** — the files you uploaded, as they are.

The first page of the package also says what it does **not** contain: the
platform you are on may have modules this export cannot read — the list is
written there honestly, so that you know what you are looking at.

One section deserves a word of its own: the export includes **the audit
rows about you** — your sign-ins, the actions recorded under your name.
They are your personal data like everything else, so they belong to you
like everything else. Few platforms show this; here the same log that
protects the community is transparent towards you.

## For the administrators: the audit log

In the administration you find **GDPR Tools**, visible to the system
administrators only: the log holds the actions of every administrator,
so a delegated permission is not enough to read it. Three tabs.

**Audit log** — who did what, when, on whom: sign-ins, users created,
approved, deactivated and deleted, content removed and restored,
memberships given and taken, settings changed, modules enabled and
disabled, exports requested and downloaded. You can filter by period,
category, actor and subject, and download the filtered rows as CSV — the
download is itself recorded. Some rows have no user behind them: console
commands and background jobs are marked as such instead of inventing an
author.

When a space is deleted, its memberships and its contents go with it, one
by one. The log shows the decision — the deletion of the space, with how
many memberships and contents went with it — and folds the rest: a line
above the table says how many rows are not shown and opens them, and *Show
them* on the row of the space opens only its own. These rows carry
`cascade: space_deleted` in the details. The CSV always contains all of
them. The rows written before version 1.0.1 are not marked and are shown
as before.

**Exports** — the requests of your users and their state: queued, in
preparation, ready, expired. You can also ask for the export of a user
yourself — that is how you answer a signed request under article 15/20 of
the GDPR when the user cannot use the self-service page. You can then
download it to hand it over; nobody else can, and every download is
recorded.

### While an administrator impersonates a user

HumHub lets administrators use the platform as another user. The log records
when this starts and ends, and what is done in between carries the name of
the administrator, with the user in the details. The personal data of the
user cannot be exported in this way: use the tab **Data exports**, which
records who asked.

### What the log does not record, by design

- **No IP addresses** — the easiest way to never misuse them is to never
  have them;
- **no content of posts or comments** — the log says *what happened*, not
  what the content was;
- **no secret values** — when a setting like a password or a token
  changes, the log records that it changed, never its value;
- **no page views** — acting is audited, reading is not. One exception:
  the downloads of the exports are recorded, because a download is a
  disclosure of personal data and you want to know it happened.

### Retention — a decision you must write down

The audit log is itself personal data: it says who did what. It is kept
for the time you configure — **one year by default** — and then deleted,
day by day, by the daily cron. Whatever time you choose, write it in your
privacy policy: the module makes the choice easy, but the choice and its
disclosure belong to you as the controller. The same holds for the export
files: they are copies of personal data and they expire on purpose.

One more thing to know: the trail records the actions that go through
HumHub. Someone operating directly on the database leaves no trace here —
the audit log does not replace the access control of your server, it
complements it.

### Settings

- **Audit log** and **data export**: the two jobs can be switched on and
  off independently — whoever needs only one does not run the other.
  Both are on by default. Switching the audit off stops the recording;
  the rows already written are still purged when their retention ends;
- **Audit retention**: days the log is kept (30 to 3650, default 365);
- **Export expiry**: days an export can be downloaded before the file is
  deleted (1 to 30, default 7);
- **Self-service export**: whether the users can ask for their export on
  their own (default) or only the administrators can start one.

## Console

```
php yii gdpr-tools/purge
php yii gdpr-tools/export <username-or-email>
```

The first purges now what the daily cron would purge; the second queues
the export of a user from the shell.

## Disabling

Disabling the module drops its tables, its settings and the export files:
**the audit trail is lost**. If you need the trail for compliance, export
it before disabling the module.

## Privacy of the module itself

The module is designed to the standard it helps you meet: nothing is
recorded that is not needed, nothing is kept longer than declared, every
exception is deliberate and documented. One exception deserves to be
known: when a user is deleted, their actions in the log keep the name they
had — an audit trail that forgets who did things exactly when the user
leaves would not be an audit trail. This is a documented, deliberate
choice under the accountability principle; mention it in your records of
processing. The full reasoning is in [DESIGN.md](DESIGN.md).
