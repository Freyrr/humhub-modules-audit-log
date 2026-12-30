# Design

Audit Log does one job for the administrators of a HumHub community: a
structured trail of the administrative actions — logins, users created,
approved, deactivated and deleted, content removed, memberships given and
taken, settings and modules changed. Who did what, when, on whom. This is
the accountability of article 5(2) of the GDPR and the security of article
32: not a legal duty to log everything, but the only way to answer "what
happened?" when it matters.

The module was born as half of GDPR Tools, a module that also exported the
personal data of the users. That half belongs with the Legal Tools module
of HumHub, which already serves the legal obligations of a community: Audit
Log keeps only the trail, and does it alone.

## What the module does not do

The perimeter is declared, like every semantic choice of the module:

- **No export of the personal data.** The right of access and the
  portability (articles 15 and 20) are the business of Legal Tools; this
  module does not copy the data of the users anywhere.
- **No automatic erasure.** Article 17 (the right to be forgotten) in
  HumHub is a judgment call, not a button: the deletion stays in the hands
  of the administrators with the tools of HumHub. The audit log records it.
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
| Sign-in, sign-out | `yii\web\User::EVENT_AFTER_LOGIN / EVENT_AFTER_LOGOUT`, only from a component with a session: the REST API swaps in a user component with `enableSession = false` and calls `login()` for every request with a token or a password — the authentication of a request, not a sign-in. The sign-out is written after the identity is gone (`logout()` switches to nobody, then triggers the event): its actor is the identity of the event, the user who signed out |
| Failed sign-ins | `Model::EVENT_AFTER_VALIDATE` of the login form `user\models\forms\Login`. Its `afterValidate()` returns early when an auth client accepts the credentials and calls `parent::afterValidate()`, which triggers the event, only after adding the error "User or Password incorrect" (verified in 1.19.0 and 1.19.6): the event is the failure. Recorded only when the name typed is an account, which becomes the subject; nothing typed is copied. The REST API validates the same form. A failed check is not yet a failed sign-in: the Calendar checks the credentials of a CalDAV client as a password first and as a token second (`calendar\helpers\dav\CalDavAuth::auth()`), so the failures wait for the end of the request (`yii\web\Response::EVENT_AFTER_SEND`, sent by the error handler too: a 401 is an exception) and are written only if it ends with nobody signed in. During the delay HumHub imposes after some failures (`nextLoginPossibleTime`, read at `EVENT_BEFORE_VALIDATE`) the attempts are refused unchecked: they are counted on the row of the failure that started it, `refused: n`, not written one by one. That failure is at most the longest delay of `failedLoginDelayTimes` before the end of the delay, so only a row that recent is used; without one (purged, or the delay followed checks that were no failure, like the first step of a calendar sync, which HumHub counts too) the first one gets a row of its own |
| Impersonation | `humhub\modules\user\components\User::EVENT_BEFORE_SWITCH_IDENTITY`: no sign-in happens. While it lasts the actor is the administrator, and the details name the user. Signing out while impersonating ends it: `logout()` switches to nobody while the marker of the core is still there, so the end is recorded (`ended_by: sign-out`) and the sign-out has the administrator as actor |
| Users | lifecycle events of the `User` ActiveRecord: created, updated (status, approval), deleted; `User::EVENT_BEFORE_SOFT_DELETE` for the soft deletion — `softDelete()` writes the status with `updateAttributes()`, which triggers no update event |
| Who asked for a deletion | `Queue::EVENT_AFTER_PUSH` of a `SoftDeleteUser` / `DeleteUser` job: the deletion runs in the queue, without the administrator; the push, in the request of the administrator, is where the hand behind it is known (`deletion_requested`) |
| Inside a job or not | `Queue::EVENT_BEFORE_EXEC / AFTER_EXEC / AFTER_ERROR`: a depth counter, because the instant driver runs nested jobs inside the request |
| Content | `Content::EVENT_STATE_CHANGED` (soft delete and restore), `EVENT_BEFORE_HARD_DELETE` |
| Spaces, memberships | lifecycle events of `Space` and `space\models\Membership`. Every space page saves the `last_visit` of the membership with `update()`, which triggers the update event: that handler reads nothing before it knows the update is a fact |
| Groups of users | lifecycle events of `GroupUser` (added, removed, made manager) and `Group` (created, deleted). Membership of the group with `is_admin_group` is what makes a system administrator: its rows say `administrators: true` |
| Permissions | lifecycle events of `GroupPermission`, `ContentContainerPermission` and `ContentContainerDefaultPermission`. `PermissionManager::setGroupState()` stores no row for the default state, so an insert comes from *default* and a delete goes back to it. The permissions of a user on their own profile are self-service, like the settings of their account |
| Passwords | `Password::EVENT_AFTER_INSERT`: the core adds a row for every new password and never updates one. The first row of a user is part of its creation; nothing of the password is copied |
| Settings | lifecycle events of `humhub\models\Setting` and `ContentContainerSetting` — both written with `save()` in `BaseSettingsManager`. The core stores no defaults, so a form saved for the first time stores values that were in effect anyway: an insert is "set for the first time", with its value, not "changed" — nothing can tell whether it differs from the default |
| Modules enabled/disabled | `ModuleManager::EVENT_AFTER_MODULE_ENABLE / DISABLE` |
| The log itself | the module records the download of the CSV and the switching off of the recording |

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
auto-start of the tour, the signature of the system
(`system.rev.signature`), a random value the core writes again at every
module enabled or disabled — the decision is already the row of the module
— and the lookup cache of the theme (`themeParents`), deleted at every
module enabled and written back by the next page. The context stays the
rule; the list is for the few writers that are known to be caches and would
bury the trail.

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

The rows are kept and **marked**: `details.cascade = space_deleted`, and the
same value in the column `cascade_of`. The row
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
deletion of the space, updates those rows — one of the two changes the
module ever makes to a row (the other is the count of the sign-ins refused
during a delay, `refused`), and both only add. Consequences, stated honestly:

- a deletion that fails half way leaves its rows unmarked: true, since the
  space was not deleted;
- if the update fails, the rows stay unmarked and the error is logged;
- a member removed, or a content deleted, by hand in the very same request
  before the deletion of the space is marked too: nothing can tell them
  apart, and no page of HumHub does both in one request;
- the memberships a deleted user had in the spaces of others are not
  marked: there the user leaves, the space stays;
- the mark is also in the column `cascade_of`, with an index, and the page
  finds the rows through it. Until 1.0.2 it searched the text of
  `details`: measured on two million rows (MariaDB 11), about fifteen
  seconds for every opening of the page without filters — the count of
  the folded rows and the count for the pager each read every row —
  against a third of a second with the column. The migration of 1.0.3
  fills the column for the rows marked before.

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

This is a recognition, not a guarantee, and the documents say so: a
secret stored under an innocent name, in a form no pattern matches, is
recorded like any value. "The known secrets are masked" is the promise the
module can keep; "no secret is ever recorded" would not be honest.

A write that does not change the value is no fact. `BaseSettingsManager::set()`
saves every setting of a form, changed or not, and yii triggers the
update event even when it writes nothing, with no changed attribute
(`BaseActiveRecord::updateInternal()`): a row is written only when the
value is among the changed attributes and differs from the new one.

### What the log does not record

No IP addresses — the easiest way to never misuse them is to never have
them. No content of posts or comments: the row says "content #1234 of user
X deleted", not what it said. No page views: reading is not audited, only
acting is — with one exception, the download of the log as CSV, because
taking the log out *is* a disclosure of personal data. The audit log does not record
its own viewing: the recursion would be noise, and who can read the log is
already restricted to the administrators.

### Nothing may break because of the audit

Every handler only collects facts and hands them to the recorder; the
recorder catches its own errors and writes them to the Yii log. A broken
audit table must never take a login, a deletion or a settings page down
with it. This is the same isolation principle as the interactions of
community-insights, for the same reason: this module is infrastructure,
not a feature that can fail loudly.

### While the module is enabled

There is one moment when the table does not exist and the handlers are
already listening: the enabling of the module. `Module::enable()` of the
core first registers the module (`ModuleService::enable()`, which attaches
its event handlers and fires `EVENT_AFTER_MODULE_ENABLE`) and only then runs
the migrations (`MigrationService::migrateUp()`). The settings the core
writes in between — in a web request, by an administrator — reach the
recorder, and each failed with an error in the log: "The table does not
exist". The same holds, the other way round, in the request that disables
the module, after the table is dropped.

The recorder is told by its own migration: when a write fails and the
migration that creates the table is not recorded in the `migration` table
of HumHub (the core removes the record when it uninstalls a module), the
module is not installed, and the failure is silent — there is nothing to
record and nothing wrong. When the migration is recorded and the table is
missing anyway, the install is broken, and the error is logged as before:
a monitor that silently cannot write is the failure this module must never
hide. The check runs only after a write has failed: the rows written
normally cost no query more. The name of the migration carries the id of
the module, because the `migration` table holds the migrations of every
module by name.

## Tables

- `audit_log_event`: one row per action. Category and action are
  short strings; the subject is a free-form type/id/label triple with no
  foreign keys, because the row must survive the deletion of the subject
  — recording the deletion of something that then disappears from the log
  would be no audit at all. Indexed by time, by category+time, by actor,
  by subject: the pages of the module read by all of them.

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
table.

The sign-ins (category `auth`: sign-ins, sign-outs, failed sign-ins) can
have a shorter retention of their own (`authRetentionDays`, 0 = as long
as the rest, at least 7 days otherwise). In a large community they are
most of the rows, and the most personal ones: when each member comes and
goes. The purge reads them through the index on `(category, created_at)`.
A longer value than the retention of the log has no effect: the general
purge comes first.

## Reading

One page in the administration, for the **system administrators only**:
the audit log holds the actions of every administrator, and a delegated
permission like "Manage users" must not read what the administrators did.
Two tabs: the audit log — filterable by period, category, actor, subject,
and downloadable as CSV with the same filters (the download is itself
recorded: taking the log out is a disclosure; every text cell that a
spreadsheet would read as a formula is prefixed with an apostrophe — the
labels carry names typed by users, and the reader is a system
administrator) — and the settings: the switch of the recording and the
retentions. Switching the recording off and on leaves a row each, "audit
log disabled" before and "enabled" after, so the gap between them is
visible; the setting itself is not recorded a second time.

## Alternatives considered

- **Failed sign-ins of names that are no account**: what was typed is
  often a password typed in the wrong field. Recording it would put
  secrets in the log; recording "somebody failed" without a subject says
  nothing an administrator can act on. Only the failures on an existing
  account are recorded, with the account as subject.
- **The external accounts linked to a user** (`user_auth`: LDAP, SSO):
  HumHub writes the link by itself at the first sign-in through the
  client (`AuthClientUserService::add()`) and removes it with
  `Auth::deleteAll()`, which triggers no event. The log would see half of
  the facts, the automatic half: not recorded, rather than recorded
  wrong.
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

Disabling the module drops its table and its settings: the audit trail is
lost. This is consistent with the lifecycle of
the HumHub modules and is written in the manual, because a trail that
silently survives the removal of its module would be worse.

## Privacy

The module exists for privacy, so its own design is written to the same
standard: nothing is recorded that is not needed, nothing is kept longer
than declared, nothing sensitive is copied where a note would do, access
is restricted to the system administrators, and every exception (the
actor name surviving the user) is deliberate,
documented and disclosed. The measure of the module is whether a data
protection officer reading this document finds every decision written
down — because writing the decisions down is what accountability means.
