# AGENTS.md — instructions for AI agents and developers

Read this before touching the code. Then read `docs/DESIGN.md`: it is the
source of truth for **what the module does and why** — do not duplicate it
here, do not contradict it without updating it.

## What this is

A HumHub module (id `audit-log`, namespace `humhub\modules\auditLog`):
structured audit log of the administrative actions. AGPL-3.0-or-later,
HumHub >= 1.19.

**Status: 1.0.0 submitted to the Marketplace, 1.0.1 adds the tests against new HumHub versions and upgrades, 1.0.2 answers the review of 1.0.1 (closed by the Marketplace), 1.0.3 records the failed sign-ins and gives the sign-ins a retention of their own, 1.0.4 answers the review of 1.0.3 (calendar syncs, sign-in delay, first storage of a setting, sign-out while impersonating), approved; 1.0.5 names the user who signed out as the actor of the sign-out.** It replaces GDPR
Tools (never published): at the request of the Marketplace team the
personal-data export was dropped (it belongs with the Legal Tools module of
HumHub) and the audit log became a module of its own. The repository is the
one of GDPR Tools, renamed: its history and its tags `v1.0.0`/`v1.0.1`
(GDPR Tools) come before Audit Log 1.0.0. The releases of Audit Log are
tagged `audit-log-vX.Y.Z` (`audit-log-v1.0.0` first): `v1.0.0` is taken.
The version in `module.json` stays plain (`1.0.0`): the Marketplace reads
it, not the tag.
Audit recorder (`services/Audit`) wired to every capture point of
DESIGN.md, purge, administration (system administrators only), console,
translations (it, de). Codeception suites green on MariaDB 11 and MySQL 8.4
(`tests/bin/run-humhub-tests.sh`, `DB_ENGINE=mysql`).

## Environment facts (Windows machine, use these paths)

- HumHub core source for reference: `C:\scr\humhub\protected\humhub` —
  always verify events, classes and table structures there before using
  them; never assume an event exists without checking
- Yii framework: `C:\scr\humhub-vendor\yiisoft\yii2`
- The reference implementation for everything: `C:\scr\humhub-modules-community-insights` —
  sibling module by the same author. Copy its patterns (migrations,
  services, tests, translations) instead of inventing new ones
- PHP is on PATH: verify every PHP file with `php -l` after editing
- **Database target** (official HumHub requirements): **MySQL 8.0+ or
  MariaDB 10.11+**, InnoDB, utf8mb4 — nothing else. PostgreSQL, SQLite and
  MyISAM are not supported by HumHub: do not add code paths for them.
  MySQL-specific SQL (`information_schema`, `DATABASE()`, `CAST(... AS
  UNSIGNED)`) is fine; still prefer the Yii query builder, and remember the
  two engines differ (MySQL 8 caches `information_schema` statistics for up
  to a day — `information_schema_stats_expiry`; MariaDB does not). The
  database user has only SELECT, INSERT, DELETE, UPDATE, CREATE, ALTER,
  INDEX, DROP, REFERENCES: no query may need PROCESS, SUPER or similar

## Conventions — follow them exactly

- Every PHP file starts with the license docblock `@license AGPL-3.0-or-later`
- Language: English everywhere — code, comments, docs, commit messages.
  The user interface is translated in `messages/` (it, de); English is the
  source language and has no file. Add new keys to all languages
- Comments and docblocks are prose that explains **why**, often with the
  facts verified in the core. No trivial comments, never remove existing
  ones
- Table prefix `audit_log_`, created with `humhub\components\Migration`
  `safe*` methods, no explicit charset/collation options (see the comment
  in the initial migration — it matters)
- Semantic honesty is the identity of this project: the module never
  shows data it cannot back, degrades loudly instead of failing silently,
  and documents its blind spots in the manual. Every feature must
  maintain this standard

## The two promises of the audit recorder — never break them

1. **Nothing may break because of the audit**: every entry point catches
   its own errors into the Yii log. A broken audit table must never take
   a sign-in or a deletion down with it
2. **Nothing sensitive is recorded**: no IP addresses, no content of
   posts, no secret values (mask by name pattern), no old values of
   settings. If you add a capture point, ask what it copies first

## Non-obvious design decisions — read before "fixing"

- The audit subject has **no foreign keys** on purpose: the row must
  survive the deletion of the subject
- `actor_label` survives the user deletion on purpose — documented
  GDPR exception, do not "anonymize" it
- Settings are audited **only in web requests outside the queue jobs**
  (`Audit::isAdministrativeContext()`) — this is what keeps the trail free
  of the state noise the modules write to themselves; do not remove the
  context filter. The job context is a depth counter fed by the queue
  events: the instant driver nests jobs inside the request
- `User::softDelete()` triggers no update event: the soft deletion is
  caught on `User::EVENT_BEFORE_SOFT_DELETE`; who asked is recorded at the
  push of the deletion job (`Queue::EVENT_AFTER_PUSH`)
- In `tests/config/test.php` the module list stays empty: the run script
  enables the module once; listing it would enable it again before every
  test and attach its handlers twice
- What goes with a deleted space is marked **after** the deletion
  (`Audit::spaceDeleted()`): the core removes the memberships before
  `EVENT_BEFORE_DELETE`, so it cannot be known earlier. Rows are never
  dropped, only marked with `details.cascade`
- While an administrator impersonates a user, the actor is the
  administrator (`Audit::actor()`), with the user in
  `details.impersonating`
- Secrets are recognised by the name **and by the value**
  (`Audit::isSecret()`): `mailerDsn` and `oembedProviders` have innocent
  names
- `AGENTS.md`, `tests/bin/` and `resources/screenshots/it/` are not in the
  Marketplace package
- `Module::enable()` of the core registers the handlers and fires
  `EVENT_AFTER_MODULE_ENABLE` **before** the migrations create the table:
  `Audit::record()` skips silently when a write fails and its migration
  (`Audit::INITIAL_MIGRATION`) is not in the `migration` table. Keep the
  check on the failure path only, and keep the error when the migration is
  recorded: a missing table of an installed module must stay loud. A new
  migration that renames the table must keep this in mind
- There is **no export of the personal data**: it was removed on purpose
  (Legal Tools covers it). Do not bring it back
- Failed logins are not recorded: no event exists in HumHub 1.19.
  Documented in DESIGN.md "Alternatives considered" — do not promise the
  feature without adding the hook design first

## Verification

- `php -l` on every PHP file touched
- Tests: `bash tests/bin/run-humhub-tests.sh unit|functional [--keep]`,
  `DB_ENGINE=mysql` for MySQL 8.4 — **run only one suite at a time**,
  parallel runs share the same database and produce false errors
- **Every test failing with the same setup error** (a missing table such as
  `live`, a fixture that cannot load) is the setup, not the code: run again
  before debugging. The runner waits for the database over TCP, checks the
  install before running and recreates containers that are incomplete or
  mount another module. The containers are `audit-log-test-*`, apart from
  the `ci-test-*` of the sibling modules
- Update `docs/CHANGELOG.md` with every user-visible change
- **Every release after 1.0.0 upgrades an installation in production.**
  Never edit a migration that is already in a published version: add a new
  one. Keep the setting names and the meaning of the stored values, or
  convert them in that migration. Test the upgrade too, not only a fresh
  install: `bash tests/bin/run-humhub-upgrade.sh` does it from the latest
  `audit-log-v*` tag. Before a release run `bash tests/bin/run-humhub-matrix.sh`
  (every supported HumHub version, both engines, the upgrade tests)
- **A new HumHub version**: add it to `HUMHUB_VERSIONS` of the matrix.
  `unit/CoreContractTest` lists what the module needs from the core (tables,
  columns, classes, constants, methods) and exercises every capture point:
  when the module starts to use something new of the core, add it there

## What not to do

- Do not write in tables of HumHub core or other modules — ever
- Do not add features outside the declared scope (no data export, no
  consent management, no automatic erasure — the scope is a deliberate
  decision, documented in DESIGN.md)
- Do not commit without being asked; never commit secrets
