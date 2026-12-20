# Developer documentation

How the module works and why is in the design document (`docs/DESIGN.md`).
This page is about testing it and running it for development.

The scripts named here are in the repository
(https://github.com/Freyrr/humhub-modules-audit-log), not in the package of
the Marketplace: clone the repository to use them.

## Running the tests

The tests need Docker. From the root of the repository:

```
bash tests/bin/run-humhub-tests.sh unit
bash tests/bin/run-humhub-tests.sh functional
DB_ENGINE=mysql bash tests/bin/run-humhub-tests.sh unit
```

The script starts the database (MariaDB 11, or MySQL 8.4 with
`DB_ENGINE=mysql`) and the official HumHub image, installs the test
database, enables the module and runs the suite. `--keep` keeps the
containers for faster reruns. Run one suite at a time: they share the
database. The containers are named `audit-log-test-db-<engine>` and
`audit-log-test-app-<engine>`, apart from those of other modules.

| Test class | What it covers |
|---|---|
| `unit/MigrationTest` | The collation of the table |
| `unit/AuditTest` | What is recorded and what is not, secrets, impersonation, the rows that go with a deleted space, no error while the module is enabled, a missing table is logged |
| `unit/PurgeTest` | The retention, also with the recording switched off |
| `functional/AdminCest` | The pages and the access rights |

## Development environment

`tests/docker-compose.yml` runs a HumHub at http://localhost:8086 with the
module mounted. From the root of the repository:

```
bash tests/bin/dev-setup.sh           # install HumHub, enable the module, add demo data
bash tests/bin/dev-setup.sh --reset   # start over from empty volumes
python tests/bin/take-screenshots.py  # screenshots, English and Italian; needs Chrome and selenium
```

## Recording from another module

Another module can write its own rows with
`humhub\modules\auditLog\services\Audit::record($category, $action,
$subject, $details)`, when the module is enabled. The same promises hold:
nothing sensitive in the details, and the call never throws.

## Translations

The texts are English in the code; `messages/` holds the translations only.
Every language has the same keys (checked by the Lint workflow).
