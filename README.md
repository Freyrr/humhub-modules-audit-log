# GDPR Tools — data export & audit log

Privacy and accountability for your HumHub community.

- **Your users download their personal data on their own** — profile,
  posts, comments, likes, files, messages, memberships — as a portable,
  machine-readable package, as article 20 of the GDPR requires. Other
  modules can add their own data to the export.
- **The administrators see who did what** — a structured audit log of the
  administrative actions: sign-ins, users created, approved, deactivated
  and deleted, content removed, memberships, settings and modules changed.

The module is careful about the privacy of what it records itself: no IP
addresses, no content of the posts, no secret values — the audit log says
who did what, not what the content was.

## Documentation

- [Manual](docs/MANUAL.md) — what it does, how to use it
- [Design](docs/DESIGN.md) — how and why it works this way
- [Changelog](docs/CHANGELOG.md)

## Status

Version 1.0.0: audit log, self-service export of the
personal data, administration, purge, console. Codeception suites in
`tests/` (`bash tests/bin/run-humhub-tests.sh unit`), green on MariaDB 11
and MySQL 8.4.

## License

[AGPL-3.0-or-later](LICENSE)
