# Audit Log

An audit log for the administrators of your community: who did what, when
and on whom.

## Why this module

When somebody asks who deleted a post, who changed a setting or who removed a
member, HumHub has no record to look at. This module keeps one.

## Features

- **Audit log**: who did what, when and on whom. Sign-ins, users created,
  approved, deactivated and deleted, passwords changed, content removed and
  restored, spaces, memberships, groups (who became a system
  administrator), permissions, settings and modules.
- **Impersonation**: what an administrator does while impersonating a user is
  recorded under the name of the administrator.
- **Deleted spaces stay readable**: the memberships and contents that go with
  a deleted space are folded under its row, and one click opens them.
- **Failed sign-ins** on existing accounts, without recording what was
  typed.
- **Filters and CSV** for the log, and a retention you choose: older entries
  are deleted every day. The sign-ins, most of the log, can be kept for
  less time.
- **Careful with what it records**: no IP addresses, no content of posts, no
  passwords; the settings recognised as secrets, by their name or by what
  their value carries, are recorded as changed, without their value.
- **Names outlive the users**: when a user is deleted, the entries that
  name them keep the name until their retention ends — an audit log that
  forgets who did something when they leave is no audit log. Mention it in
  your records of processing.
- **Access**: only system administrators see the log.
- English, Italian and German.

## Documentation

- Manual (`docs/MANUAL.md`): the log, the settings, the console
- Design (`docs/DESIGN.md`): how the module works and why
- Developer documentation (`docs/DEVELOPER.md`): tests and development
  environment
- Changelog (`docs/CHANGELOG.md`)
- Licence (`docs/LICENCE.md`): AGPL-3.0-or-later
