# Design

GDPR Tools does two jobs for the administrators of a HumHub community:

- **the export of the personal data**: the users download what the platform
  knows about them — profile, posts, comments, likes, files, messages,
  memberships — as a portable, machine-readable package, on their own and
  without writing to the administrators. This is article 20 of the GDPR
  (data portability), and it covers most of article 15 too (right of
  access).
- **the audit log**: a structured trail of the administrative actions —
  logins, users created, approved, deactivated and deleted, content
  removed, memberships given and taken, settings and modules changed. Who
  did what, when, on whom. This is the accountability of article 5(2) and
  the security of article 32: not a legal duty to log everything, but the
  only way to answer "what happened?" when it matters.

The two jobs share the buyer, the infrastructure (retention, purge,
download protection, the administration pages) and the same question they
answer: *can you show how you treat the data of your people?*

## What the module does not do

The perimeter is declared, like every semantic choice of the module:

- **No automatic erasure.** Article 17 (the right to be forgotten) in
  HumHub is a judgment call, not a button: deleting a user anonymises their
  profile but the posts stay, and whether they should is a decision of the
  controller, not of a module. The export helps answering the requests; the
  deletion stays in the hands of the administrators with the tools of
  HumHub. A careful erasure assistant may come in a later version — it is
  deliberately not in this one.
- **No consent management.** Cookie banners and consent records are a
  different obligation with different mechanics.
- **No breach detection.** The audit log records what happened inside
  HumHub; it does not watch the server, the network or the database.
- The audit log records the actions that go through the models of HumHub.
  An operator typing SQL in the database console leaves no trace here —
  nothing at this level can change that, and the manual says it.

## Sources in HumHub (1.19)

The events the audit log listens to, all verified in the core:

| What | How |
|---|---|
| Sign-in, sign-out | `yii\web\User::EVENT_AFTER_LOGIN / EVENT_AFTER_LOGOUT` |
| Failed sign-ins | **no event exists in 1.19** — see "Alternatives considered" |
| Impersonation | `humhub\modules\user\components\User::EVENT_BEFORE_SWITCH_IDENTITY`: no sign-in happens. While it lasts the actor is the administrator, and the details name the user |
| Users | lifecycle events of the `User` ActiveRecord: created, updated (status, approval), deleted; `User::EVENT_BEFORE_SOFT_DELETE` for the soft deletion — `softDelete()` writes the status with `updateAttributes()`, which triggers no update event |
| Who asked for a deletion | `Queue::EVENT_AFTER_PUSH` of a `SoftDeleteUser` / `DeleteUser` job: the deletion runs in the queue, without the administrator; the push, in the request of the administrator, is where the hand behind it is known (`deletion_requested`) |
| Inside a job or not | `Queue::EVENT_BEFORE_EXEC / AFTER_EXEC / AFTER_ERROR`: a depth counter, because the instant driver runs nested jobs inside the request |
| Content | `Content::EVENT_STATE_CHANGED` (soft delete and restore), `EVENT_BEFORE_HARD_DELETE` |
| Spaces, memberships | lifecycle events of `Space` and `space\models\Membership` |
| Settings | lifecycle events of `humhub\models\Setting` and `ContentContainerSetting` — both written with `save()` in `BaseSettingsManager` |
| Modules enabled/disabled | `ModuleManager::EVENT_AFTER_MODULE_ENABLE / DISABLE` |
| Exports | the module records its own lifecycle: requested, ready, failed, downloaded, expired |

## Recording the audit log

### Who did it — the actor

The actor is the signed-in user, when there is one. Console commands,
queue jobs and system actions have no user: the row says so (null actor,
source console/queue) instead of inventing one. The display name is copied
into the row at the time of the action, because the row must keep its
meaning after the user is deleted — that is exactly what an audit log is
for. The id stays as a foreign key with `SET NULL`: while the user exists
the row links to the profile, afterwards the name remains as plain text.
This is a deliberate, documented exception to the minimisation of the
personal data, and it is the kind of decision the GDPR asks to write down
— the module writes it down in its own manual.

### The noise problem of the settings

Every write of a setting goes through `Setting::save()` — including the
state the modules write to themselves: timestamps, flags, counters. A
naive listener would drown the trail in hundreds of system rows a day,
and the trail would become useless precisely because it records too much.

The design filters by **context, not by name**: settings are recorded only
in web requests and outside the queue jobs (the instant and sync drivers
run the jobs inside the request, and a job is never a hand), where a change is almost always the hand of an
administrator in the settings pages. The cron and the queue — where the
modules write their state — stay out. This is imperfect in both
directions, honestly: a module writing its state in a web request leaves a
row (rare, and the row is even true — the state did change), and a setting
changed by a console command of the platform is missed (rare too, and the
administrator running console commands knows what they type). Compared to
a whitelist of setting names — brittle, outdated at every HumHub release —
the context is stable and needs no maintenance.

Two refinements came from watching a real install (the screenshots of the
module, taken on a fresh HumHub, showed them): a web request **without a
signed-in user** records no setting — no hand, no accountability; what it
writes is a cache, or the self-service of a registration — and a short
list of **caches of the core** is left out by name or prefix
(`Audit::STATE_SETTINGS`, `Audit::STATE_SETTING_PREFIXES`): the variables
of the theme, stored by the first page that needs them (tens of rows after
an install or a change of theme — derived values; the choice is the theme
setting, which is recorded), the id of the administrators group, the
auto-start of the tour. The context stays the rule; the list is for the
few writers that are known to be caches and would bury the trail.

**The context filter is necessary but not sufficient.** The settings of
the content containers include the *self-service* preferences of the
users — `hideOnlineStatus`, `markdownEditorMode`, the tour panel
(verified in `AccountController`): a user editing their own account is
not an administrative action, and recording thousands of them would be
both noise and a quiet surveillance of the users — the opposite of what
this module is for. The implementation therefore applies a second filter:
a change of a container setting is not recorded when the container is
**the account of the actor itself** — an administrator editing somebody
else's settings is accountability; you editing your own is none of the
audit log's business. The settings of a space are recorded whoever
changes them, its owner included: managing a space for its members is an
administrative act. The same test applies to the global settings: they have
no owner, so every web change of them is administrative by construction.

### The cascades of a deletion

The other source of noise. When a space is deleted, HumHub removes its
memberships one by one (`Space::beforeDelete()`) and moves its contents to
the deleted state one by one (`content\Events::onSpaceDelete()`), and each
of them triggers its own event: a space with 500 members and 1,000 posts
leaves 1,500 rows for one decision. The deletion of a user does the same
for every space they own, inside the queue job. Every row is a true fact,
but "membership removed" reads like a decision nobody took.

The rows are kept and **marked**: `details.cascade = space_deleted`. The row
of the space carries the numbers (`memberships`, `contents`). The page shows
the decision, folds the marked rows and always says how many it does not
show, with a link to open them; the CSV is always complete. Dropping them
was the alternative, and it would lose facts: who was a member of a space
that no longer exists is precisely what nobody can look up afterwards.

The mark is added **after the fact**, when the space is gone.
`Space::beforeDelete()` removes the memberships before it triggers
`EVENT_BEFORE_DELETE`, so while they go nothing announces the deletion. The
recorder remembers the ids of the removals of the request (or of the queue
job: one frame per job, a worker runs many in one process) and, on the
deletion of the space, updates those rows — the only change the module ever
makes to a row, and it only adds. Consequences, stated honestly:

- a deletion that fails half way leaves its rows unmarked: true, since the
  space was not deleted;
- if the update fails, the rows stay unmarked and the error is logged;
- a member removed, or a content deleted, by hand in the very same request
  before the deletion of the space is marked too: nothing can tell them
  apart, and no page of HumHub does both in one request;
- the rows written before version 1.0.1 are not marked;
- the memberships a deleted user had in the spaces of others are not
  marked: there the user leaves, the space stays;
- the marked rows are found by text in `details`, which has no index: the
  page reads the rows of the period shown. It keeps the table unchanged.

### Secrets and values

A settings change is audit-relevant *because of what it says*: "the
registration policy changed from open to approval". But some values are
secrets — the SMTP password, an API token — and the audit log must never
become a copy of them. The rule: the value is recorded (truncated) for
scalar settings, **except** when the name of the setting matches the
patterns of the secrets (`password`, `secret`, `token`, `key`, and a few
more) or **the value itself carries one** — an address with a password
(`mailerDsn`), a token inside a JSON or a query string (the OEmbed
providers): the names of those settings give nothing away. In both cases
the row says only that the value changed. The old
value is never recorded: it would double the exposure for no benefit.

### What the log does not record

No IP addresses — the easiest way to never misuse them is to never have
them. No content of posts or comments: the row says "content #1234 of user
X deleted", not what it said. No page views: reading is not audited, only
acting is — with one exception, the downloads of the exports, because a
download *is* a disclosure of personal data. The audit log does not record
its own viewing: the recursion would be noise, and who can read the log is
already restricted to the administrators.

### Nothing may break because of the audit

Every handler only collects facts and hands them to the recorder; the
recorder catches its own errors and writes them to the Yii log. A broken
audit table must never take a login, a deletion or a settings page down
with it. This is the same isolation principle as the interactions of
community-insights, for the same reason: this module is infrastructure,
not a feature that can fail loudly.

## Tables

- `gdpr_tools_audit_event`: one row per action. Category and action are
  short strings; the subject is a free-form type/id/label triple with no
  foreign keys, because the row must survive the deletion of the subject
  — recording the deletion of something that then disappears from the log
  would be no audit at all. Indexed by time, by category+time, by actor,
  by subject: the pages of the module read by all of them.
- `gdpr_tools_export`: one row per export of a user. The files live in the
  runtime directory, outside the web root, under a random name, and are
  served by the controller after the checks — never by the web server
  directly. The download is bound to the session, not to a token in the
  address: only the signed-in user of the export, or the system
  administrator who asked for it on the user's behalf (to hand it over),
  can download it. A link in a mail or in a browser history hands out
  nothing; the notification says the export is ready and points to the
  account page.

## The export of the personal data

### What is exported

Core data, always: account and profile, **the settings of the account**
(the preferences are the person's choices: personal data too — a setting
whose name sounds like a secret is exported masked), posts and other
content created, comments, likes, files uploaded, space memberships,
follows and friends. Never the password hash, the auth key or the tokens:
secrets of the authentication, not information about the person.

Optional modules: private messages when the mail module is installed —
**only the messages the user wrote**, with the context of each
conversation (title, date, participants). The messages of the other
participants are their personal data, and the right to portability must
not adversely affect the rights of others (art. 20(4) GDPR). The audit
rows show the actions of administrators on the user as "administrator",
not by name.

**The audit rows about the user are in the export too.** They are
personal data like everything else — they say when the user signed in and
what they did — so the right of access covers them exactly as it covers
the posts. Nobody else does this: the audit log is usually the place
where the users are watched, not the place they can read. Here the same
rows serve accountability towards the community *and* transparency
towards the person — which is what the GDPR asks both sides to be.

The package states clearly what it contains
and what it does not — a platform with the calendar installed knows data
this module cannot see, and the user must read that honestly in the first
page of the package, not in a footnote.

### The contributors registry

The personal data of a user are scattered across the tables of every
module, and no export module can know them all. The design is the registry
pattern — the same answer community-insights gives for the optional
metrics: core contributors for core data, and a public interface
(`ExportContributor`) any module can implement to add its own section.
A contributor declares an id, a label, whether it is available, and
collects the data of one user into the writer of the package. A failing
contributor degrades its own section to a note in the index — it never
fails the export: a partial package with an honest note beats no package.

### The package

A ZIP with three parts: `data/*.json` — the machine-readable files the
GDPR asks for ("structured, commonly used and machine-readable format");
`index.html` — a human-readable summary the user can actually open;
`files/` — the binary files the user uploaded. The index lists every
section, what it contains, and the sections that are missing and why.

**The package must work for the largest accounts**, because they are the
ones that need it most: a user with fifty thousand posts must get them,
not a failed export. So neither the memory nor the number of queries
grows with the data. Every list is written row by row to a part file next
to the package (`PackageWriter::begin()`, `row()`, `end()`), which
`ZipArchive` reads when the package is closed, and deleted afterwards; the
JSON is the same that `json_encode()` of the whole list would give. The
contributors read by batches of 500 and resolve what a row points to — the
container of a content, the content itself, the names of friends and of
the participants of a conversation — with one query per batch, never one
per row. A section that fails midway drops its unfinished file: the index
says it failed, and the package never holds a JSON cut in the middle.

### The lifecycle of an export

The user asks from their account menu (or an administrator asks for them,
answering a signed request). One export per user at a time; a fresh
request too soon after the last one is answered with the one already
there — the export is heavy on large accounts and the queue is for real
requests. A long-running queue job assembles the package; when it is
ready the user gets a notification and downloads it within the expiry
(default seven days). Then the file is deleted — the package is a copy of
the personal data of the user, and keeping it around forever would be a
privacy problem the module created itself. The row stays longer as the
record that the export happened, and the audit log records the request,
the completion, every download and the expiry.

## Retention and the purge

The audit log is itself personal data — it says who did what — so it
cannot be kept forever: retention is configurable, one year by default,
and the daily cron deletes what is older. The manual tells the
administrator to write the chosen retention in their privacy policy: the
module makes the choice easy, but the choice and its disclosure belong to
the controller, as the GDPR requires.

The purge does not depend on `auditEnabled`. The switch stops the
**recording**; the rows already written are still personal data at rest,
and the retention is what the privacy policy promised about them. Coupling
the two would let an administrator freeze the log forever by switching
the audit off — the storage limitation of the GDPR (art. 5(1)(e)) applies
to the data kept, not to the data collected. Whoever wants the log gone
sooner lowers the retention, or disables the module, which drops its
tables.

## Reading

One page in the administration, for the **system administrators only**:
the audit log holds the actions of every administrator, and a delegated
permission like "Manage users" must not read what the administrators did.
Three tabs: the audit log — filterable by period, category, actor,
subject, and downloadable as CSV with the same filters (the download is
itself recorded: taking the log out is a disclosure; every text cell that a
spreadsheet would read as a formula is prefixed with an apostrophe — the
labels carry names typed by users, and the reader is a system
administrator) — the exports — the
requests, their state, their expiry, and the form to start the export of
a user — and the settings. The user side is a single page in the account: what the
export contains, the button to ask for it, the download when ready.

The two jobs are independent subsystems, each with its own switch:
`auditEnabled` and `exportEnabled` in the settings. Whoever wants only
the audit does not pay for the export machinery — no listeners beyond
the cron purge, no entry in the account menu — and whoever wants only
the export keeps no audit table growing. Both default to on: the module
is at its best when the two halves answer for each other, but neither
holds the other hostage.

## Alternatives considered

- **Failed sign-ins**: no event exists in HumHub 1.19 when a login fails
  — the form simply adds an error. Recording them would mean hooking the
  login form or the auth clients, fragile across versions, for a signal
  that is security-relevant but noisy (most failures are typos). Version
  one records successful sign-ins only and says so; the hooking is a
  documented future extension.
- **Recording the old values of everything** (a full before/after diff):
  doubles the personal data in the log for a benefit few investigations
  need. The row records the new state; the old state only where the
  transition is the fact ("status: enabled → deactivated").
- **The `log` table of HumHub**: it is the Yii error log — level,
  category, message. Technical errors are not an audit trail, there is no
  actor and no subject, and reusing it would mix two audiences. Separate
  table, separate semantics.
- **Storing the actor id only, without the name copy**: cleaner
  normalisation, but deleting a user would erase the attribution of every
  action they ever performed — precisely when the questions start. The
  name stays.

## Disabling

Disabling the module drops its tables and settings and deletes the export
files: the audit trail is lost. This is consistent with the lifecycle of
the HumHub modules and is written in the manual, because a trail that
silently survives the removal of its module would be worse.

## Privacy

The module exists for privacy, so its own design is written to the same
standard: nothing is recorded that is not needed, nothing is kept longer
than declared, nothing sensitive is copied where a note would do, access
is restricted by permission, and every exception (the actor name surviving
the user, the export files being copies of personal data) is deliberate,
documented and disclosed. The measure of the module is whether a data
protection officer reading this document finds every decision written
down — because writing the decisions down is what accountability means.
