# GDPR Tools

An audit log for the administrators of your community, and the personal data
of each user in one download.

## Why this module

When somebody asks who deleted a post, who changed a setting or who removed a
member, HumHub has no record to look at. And when a user asks for their
personal data, somebody has to collect it by hand. This module answers both
questions.

## Features

- **Audit log**: who did what, when and on whom. Sign-ins, users created,
  approved, deactivated and deleted, content removed and restored, spaces,
  memberships, settings and modules.
- **Impersonation**: what an administrator does while impersonating a user is
  recorded under the name of the administrator.
- **Filters and CSV** for the log, and a retention you choose: older entries
  are deleted every day.
- **Data export**: users download their profile, posts, comments, likes,
  files, spaces, friends, account settings, the private messages they wrote
  and the log entries about them, as a ZIP with a readable page and JSON
  files.
- **Requests by letter or mail**: an administrator can prepare the export for
  a user.
- **Careful with what it records**: no IP addresses, no content of posts, no
  secret values.
- **Access**: only system administrators see the log. Each of the two parts
  can be switched off.
- Other modules can add their data to the export.
- English, Italian and German.

## Documentation

- [Manual](MANUAL.md): the log, the export, the settings, the console
- [Design](DESIGN.md): how the module works and why
- [Developer documentation](DEVELOPER.md): tests and development environment
- [Changelog](CHANGELOG.md)
- [Licence](LICENCE.md): AGPL-3.0-or-later
