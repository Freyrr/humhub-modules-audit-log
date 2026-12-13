# Developer documentation

How the module works and why is in [DESIGN.md](DESIGN.md). This page is
about testing it and running it for development.

The scripts named here are in the
[repository](https://github.com/Freyrr/humhub-modules-gdpr-tools), not in
the package of the Marketplace: clone the repository to use them.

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
database.

| Test class | What it covers |
|---|---|
| `unit/MigrationTest` | Collation, engine and keys of the tables |
| `unit/AuditTest` | What is recorded and what is not, secrets, impersonation, the rows that go with a deleted space |
| `unit/ExportTest` | The content of the package, memory and queries on large accounts, who may download, expiry |
| `functional/AdminCest` | The pages and the access rights |

## Development environment

`tests/docker-compose.yml` runs a HumHub at http://localhost:8084 with the
module mounted. From the root of the repository:

```
bash tests/bin/dev-setup.sh           # install HumHub, enable the module, add demo data
bash tests/bin/dev-setup.sh --reset   # start over from empty volumes
python tests/bin/take-screenshots.py  # screenshots, English and Italian; needs Chrome and selenium
```

## Adding data to the export

Another module adds its section on the event
`Exporter::EVENT_COLLECT_CONTRIBUTORS`: append an object that implements
`humhub\modules\gdprTools\export\ExportContributor` to
`$event->contributors`.

## Translations

The texts are English in the code; `messages/` holds the translations only.
Every language has the same keys (checked by the Lint workflow).
