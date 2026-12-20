# Manual

Audit Log keeps a structured audit log of the administrative actions of
your community, for the administrators.

## The audit log

In the administration you find **Audit Log**, visible to the system
administrators only: the log holds the actions of every administrator,
so a delegated permission is not enough to read it. Two tabs.

**Audit log** — who did what, when, on whom: sign-ins, users created,
approved, deactivated and deleted, content removed and restored,
memberships given and taken, settings changed, modules enabled and
disabled. You can filter by period, category, actor and subject, and
download the filtered rows as CSV — the download is itself recorded. Some
rows have no user behind them: console commands and background jobs are
marked as such instead of inventing an author.

When a space is deleted, its memberships and its contents go with it, one
by one. The log shows the decision — the deletion of the space, with how
many memberships and contents went with it — and folds the rest: a line
above the table says how many rows are not shown and opens them, and *Show
them* on the row of the space opens only its own. These rows carry
`cascade: space_deleted` in the details. The CSV always contains all of
them.

**Settings** — see below.

### While an administrator impersonates a user

HumHub lets administrators use the platform as another user. The log records
when this starts and ends, and what is done in between carries the name of
the administrator, with the user in the details.

### What the log does not record, by design

- **No IP addresses** — the easiest way to never misuse them is to never
  have them;
- **no content of posts or comments** — the log says *what happened*, not
  what the content was;
- **no secret values** — when a setting like a password or a token
  changes, the log records that it changed, never its value;
- **no page views** — acting is audited, reading is not. One exception:
  the download of the log as CSV is recorded, because taking the log out
  is a disclosure of personal data and you want to know it happened;
- **no failed sign-ins** — HumHub 1.19 has no event for them.

### Retention — a decision you must write down

The audit log is itself personal data: it says who did what. It is kept
for the time you configure — **one year by default** — and then deleted,
day by day, by the daily cron. Whatever time you choose, write it in your
privacy policy: the module makes the choice easy, but the choice and its
disclosure belong to you as the controller.

One more thing to know: the trail records the actions that go through
HumHub. Someone operating directly on the database leaves no trace here —
the audit log does not replace the access control of your server, it
complements it.

### Settings

- **Keep the audit log**: on by default. Switching it off stops the
  recording — the last row says who switched it off; the rows already
  written are still purged when their retention ends;
- **Keep the audit log for**: days the log is kept (30 to 3650, default
  365).

## Console

```
php yii audit-log/purge
```

Purges now what the daily cron would purge.

## Disabling

Disabling the module drops its table and its settings: **the audit trail
is lost**. If you need the trail for compliance, download it as CSV before
disabling the module.

## Privacy of the module itself

The module is designed to the standard it helps you meet: nothing is
recorded that is not needed, nothing is kept longer than declared, every
exception is deliberate and documented. One exception deserves to be
known: when a user is deleted, their actions in the log keep the name they
had — an audit trail that forgets who did things exactly when the user
leaves would not be an audit trail. This is a documented, deliberate
choice under the accountability principle; mention it in your records of
processing. The full reasoning is in the design document (`docs/DESIGN.md`).
