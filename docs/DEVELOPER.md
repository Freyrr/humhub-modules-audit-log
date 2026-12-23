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
| `unit/CoreContractTest` | What the module takes for granted in HumHub: the tables and columns it reads, the classes, constants and methods it uses, and every capture point exercised through the core, so that an event the core stops triggering fails a test instead of silencing the log |
| `functional/AdminCest` | The pages and the access rights |

## New versions of HumHub and updates of the module

`HUMHUB_IMAGE` runs the suites on another version of HumHub:

```
HUMHUB_IMAGE=humhub/humhub:1.19.0 bash tests/bin/run-humhub-tests.sh unit
```

The upgrade test installs the previous release of the module (by default
the latest tag `audit-log-v*`), writes audit rows and settings, updates
the files to the working tree, runs the migrations as an update does
(`migrate/up --includeModuleMigrations=1`), and checks that every
migration is recorded, the rows and the settings are intact byte for byte,
nothing was logged as an error or a warning, and the suites pass on the
updated database. `FROM_HUMHUB` and `TO_HUMHUB` update HumHub too:

```
bash tests/bin/run-humhub-upgrade.sh
FROM_HUMHUB=1.19.0 TO_HUMHUB=1.19.6 FROM_MODULE=working bash tests/bin/run-humhub-upgrade.sh
```

The matrix runs everything: the suites on every version of
`HUMHUB_VERSIONS` (by default the oldest version the module accepts, the
one it was released on and the latest) and both engines, and the upgrade
tests. Run it before every release, and when a new version of HumHub comes
out, adding it to the list:

```
bash tests/bin/run-humhub-matrix.sh
HUMHUB_VERSIONS="1.19.6 1.20.0" bash tests/bin/run-humhub-matrix.sh
```

It takes a while: each run installs HumHub from scratch. The logs are in
`tests/docker/matrix/`, a summary at the end.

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
