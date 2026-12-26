#!/bin/bash
# The upgrade test: an installation with the previous release of the
# module, with data, is updated to the code of this working tree (and, on
# request, to another version of HumHub), the migrations run as they run
# on an update, and then:
#
# - every migration of the new code is recorded, the module is enabled;
# - the rows of the audit log and the settings written before are intact,
#   byte for byte;
# - the update wrote no error in the log of HumHub;
# - the unit and functional suites of the new code pass on the updated
#   database.
#
# Usage, from the module root:
#   bash tests/bin/run-humhub-upgrade.sh [--keep]
#   FROM_MODULE=audit-log-v1.0.0 bash tests/bin/run-humhub-upgrade.sh
#   FROM_HUMHUB=1.19.0 TO_HUMHUB=1.19.6 FROM_MODULE=working bash tests/bin/run-humhub-upgrade.sh
#   DB_ENGINE=mysql bash tests/bin/run-humhub-upgrade.sh
#
# FROM_MODULE: the git ref of the release installed first; by default the
#   latest tag audit-log-v*. "working" installs this working tree itself:
#   with FROM_HUMHUB/TO_HUMHUB it tests the update of HumHub alone.
# FROM_HUMHUB / TO_HUMHUB: versions of the HumHub image (default: both
#   HUMHUB_VERSION, 1.19.6). The update replaces the container of the
#   application, keeps the database, and runs the migrations of the core and
#   of the modules (migrate/up --includeModuleMigrations=1), as the
#   update of HumHub does.
#
# The data is written with SQL in the columns of audit_log_event that exist
# since 1.0.0: a future migration that changes them must keep the old rows
# readable, and this test is what says so.
#
# The containers are audit-log-upgrade-*, apart from those of
# run-humhub-tests.sh, and always start from scratch.
set -euo pipefail

KEEP="${1:-}"
MODULE_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
ENGINE="${DB_ENGINE:-mariadb}"
DB="audit-log-upgrade-db-$ENGINE"
APP="audit-log-upgrade-app-$ENGINE"
HUMHUB_VERSION="${HUMHUB_VERSION:-1.19.6}"
FROM_HUMHUB="${FROM_HUMHUB:-$HUMHUB_VERSION}"
TO_HUMHUB="${TO_HUMHUB:-$HUMHUB_VERSION}"
FROM_MODULE="${FROM_MODULE:-$(cd "$MODULE_DIR" && git tag -l 'audit-log-v*' --sort=-v:refname | head -1)}"
[ -n "$FROM_MODULE" ] || { echo "No previous release: set FROM_MODULE." >&2; exit 2; }
if [ "$ENGINE" = "mysql" ]; then
    DB_IMAGE=mysql:8.4
    DB_ENV="-e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=humhub_test"
    DB_CLI=mysql
else
    DB_IMAGE=mariadb:11
    DB_ENV="-e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=humhub_test"
    DB_CLI=mariadb
fi
# The module is mounted from a copy (inside tests/docker/, ignored by git):
# the update replaces the files of the copy, as the Marketplace replaces the
# folder of the module.
WORK="$MODULE_DIR/tests/docker/upgrade-$ENGINE"
export MSYS_NO_PATHCONV=1

sql() { docker exec "$DB" "$DB_CLI" -h127.0.0.1 -uroot -proot humhub_test -N -e "$1"; }
yii() { docker exec "$APP" sh -c "cd /opt/humhub && php protected/humhub/tests/codeception/bin/yii $* --interactive=0"; }
step() { echo "--- $*"; }

# The code of a ref, or of the working tree (tracked and untracked files,
# the ignored ones left out), in the mounted copy.
fill_module() {
    find "$WORK/module" -mindepth 1 -delete 2>/dev/null || true
    mkdir -p "$WORK/module"
    if [ "$1" = "working" ]; then
        (cd "$MODULE_DIR" && git ls-files -co --exclude-standard -z | tar --null -T - -cf -) | tar -xf - -C "$WORK/module"
    else
        (cd "$MODULE_DIR" && git archive "$1") | tar -xf - -C "$WORK/module"
    fi
    # The tests of the new code run in the copy: Codeception writes there.
    chmod -R a+rwX "$WORK/module"
}

start_app() {
    docker rm -f "$APP" > /dev/null 2>&1 || true
    docker run -d --name "$APP" --network "container:$DB" -e HUMHUB_PATH=/opt/humhub \
        -v "$WORK/module:/opt/humhub/protected/modules/audit-log" \
        --entrypoint sleep "humhub/humhub:$1" infinity > /dev/null
    docker exec "$APP" sh -c 'mkdir -p /data/themes /data/assets /data/uploads /opt/humhub/assets/tests /opt/humhub/uploads/tests'
}

cleanup() {
    if [ "$KEEP" != "--keep" ]; then
        docker rm -f "$APP" "$DB" > /dev/null 2>&1 || true
    fi
}
trap cleanup EXIT

echo "Upgrade: module $FROM_MODULE -> working tree, HumHub $FROM_HUMHUB -> $TO_HUMHUB, $ENGINE"
docker rm -f "$APP" "$DB" > /dev/null 2>&1 || true

step "Installing HumHub $FROM_HUMHUB with the module at $FROM_MODULE"
fill_module "$FROM_MODULE"
# shellcheck disable=SC2086
docker run -d --name "$DB" $DB_ENV "$DB_IMAGE" \
    --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci > /dev/null
start_app "$FROM_HUMHUB"
until sql 'select 1' > /dev/null 2>&1; do sleep 2; done
yii migrate/up --includeModuleMigrations=1 > /dev/null
yii installer/auto > /dev/null
yii module/enable audit-log > /dev/null

step "Writing data with the previous release"
sql "INSERT INTO audit_log_event (created_at, category, action, actor_user_id, actor_label, source, subject_type, subject_id, subject_label, details) VALUES
    (NOW() - INTERVAL 3 DAY, 'auth', 'login', 1, 'Sys Admin (admin)', 1, 'user', '1', 'Sys Admin (admin)', NULL),
    (NOW() - INTERVAL 2 DAY, 'settings', 'changed', 1, 'Sys Admin (admin)', 1, 'setting', 'base.name', 'base.name', '{\"value\":\"Before the update\"}'),
    (NOW() - INTERVAL 1 DAY, 'space', 'deleted', 1, 'Sys Admin (admin)', 1, 'space', '9', 'Gone', '{\"memberships\":1,\"contents\":0}'),
    (NOW() - INTERVAL 1 DAY, 'membership', 'removed', 1, 'Sys Admin (admin)', 1, 'space', '9', 'Gone', '{\"user\":\"x\",\"cascade\":\"space_deleted\"}'),
    (NOW(), 'user', 'soft_deleted', NULL, '', 4, 'user', '99', 'Former (former)', NULL)"
sql "DELETE FROM setting WHERE module_id='audit-log' AND name IN ('auditRetentionDays', 'auditEnabled');
     INSERT INTO setting (name, value, module_id) VALUES ('auditRetentionDays', '400', 'audit-log'), ('auditEnabled', '1', 'audit-log')"
yii audit-log/purge > /dev/null
ROWS_QUERY="SELECT id, created_at, category, action, IFNULL(actor_user_id, ''), actor_label, source, subject_type, subject_id, subject_label, IFNULL(details, '') FROM audit_log_event ORDER BY id"
SETTINGS_QUERY="SELECT name, value FROM setting WHERE module_id='audit-log' AND name <> 'lastPurgeAt' ORDER BY name"
BEFORE_ROWS="$(sql "$ROWS_QUERY")"
BEFORE_SETTINGS="$(sql "$SETTINGS_QUERY")"
LOG_BEFORE="$(sql 'SELECT IFNULL(MAX(id), 0) FROM log')"
CASCADE_MIGRATED_BEFORE="$(sql "SELECT COUNT(*) FROM migration WHERE version='m261226_000000_audit_log_cascade_column'")"

step "Updating to the working tree and HumHub $TO_HUMHUB"
fill_module working
if [ "$TO_HUMHUB" != "$FROM_HUMHUB" ]; then
    start_app "$TO_HUMHUB"
fi
yii migrate/up --includeModuleMigrations=1 > /dev/null

step "Checking the updated installation"
failed=0
check() { if eval "$2"; then echo "ok   $1"; else echo "FAIL $1"; failed=1; fi; }
for file in "$WORK"/module/migrations/m*.php; do
    version="$(basename "$file" .php)"
    check "migration $version recorded" "[ \"\$(sql \"SELECT COUNT(*) FROM migration WHERE version='$version'\")\" = 1 ]"
done
check "module enabled" "[ \"\$(sql \"SELECT COUNT(*) FROM module_enabled WHERE module_id='audit-log'\")\" = 1 ]"
check "rows of the audit log intact" '[ "$(sql "$ROWS_QUERY")" = "$BEFORE_ROWS" ]'
check "settings intact" '[ "$(sql "$SETTINGS_QUERY")" = "$BEFORE_SETTINGS" ]'
# 1.0.3: the rows marked in the details before get the indexed column, when
# its migration runs in this update (from a release before 1.0.3; otherwise
# it ran at the install, before the rows above were written by SQL).
[ "$CASCADE_MIGRATED_BEFORE" = 1 ] || \
check "rows marked before have cascade_of" "[ \"\$(sql \"SELECT GROUP_CONCAT(IFNULL(cascade_of, '-') ORDER BY id) FROM audit_log_event\")\" = '-,-,-,space_deleted,-' ]"
ERRORS="$(sql "SELECT CONCAT(category, ': ', LEFT(message, 200)) FROM log WHERE id > $LOG_BEFORE AND level <= 2")"
check "no error or warning logged by the update" '[ -z "$ERRORS" ]'
[ -z "$ERRORS" ] || echo "$ERRORS"

step "Running the suites of the new code on the updated database"
docker exec "$APP" sh -c 'cd /opt/humhub/protected/humhub/tests && php ../../vendor/bin/codecept build > /dev/null 2>&1'
for suite in unit functional; do
    status=0
    out="$(docker exec "$APP" sh -c "cd /opt/humhub/protected/modules/audit-log/tests \
        && php /opt/humhub/protected/vendor/bin/codecept build > /dev/null \
        && php -d 'error_reporting=E_ALL & ~E_DEPRECATED' /opt/humhub/protected/vendor/bin/codecept run $suite --no-colors" 2>&1)" || status=$?
    echo "$out" | grep -aE '^(OK|Tests:|FAILURES|There w|[0-9]+\) )' || true
    check "$suite suite on the updated database" '[ "$status" = 0 ]'
done

[ "$failed" = 0 ] && echo "Upgrade test passed." || echo "Upgrade test FAILED." >&2
exit "$failed"
