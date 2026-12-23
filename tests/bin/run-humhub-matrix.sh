#!/bin/bash
# The non-regression matrix: the suites of the module on every version of
# HumHub it must work with, on both database engines, plus the upgrade
# tests (run-humhub-upgrade.sh). Run it before every release, and when a
# new version of HumHub comes out: add it to HUMHUB_VERSIONS.
#
# Usage, from the module root:
#   bash tests/bin/run-humhub-matrix.sh
#   HUMHUB_VERSIONS="1.19.6 1.20.0" bash tests/bin/run-humhub-matrix.sh
#   DB_ENGINES=mariadb SKIP_UPGRADE=1 bash tests/bin/run-humhub-matrix.sh
#
# HUMHUB_VERSIONS: tags of the image humhub/humhub. The default is the
#   oldest version module.json accepts (minVersion 1.19), the version the
#   module was released on and the latest one: what the module promises is
#   checked at both ends.
# The upgrade tests run on the latest version of the list: from the
# previous release of the module (FROM_MODULE, default the latest tag
# audit-log-v*) to this working tree, and from the oldest HumHub of the
# list to the latest with this working tree installed.
#
# Everything runs one after the other (the suites of one engine share their
# containers). A failed run does not stop the others: the summary at the end
# lists them all, and the exit status is 1 if any failed.
set -uo pipefail

cd "$(dirname "$0")/../.."
VERSIONS=(${HUMHUB_VERSIONS:-1.19.0 1.19.5 1.19.6})
ENGINES=(${DB_ENGINES:-mariadb mysql})
OLDEST="${VERSIONS[0]}"
LATEST="${VERSIONS[${#VERSIONS[@]}-1]}"
LOGS=tests/docker/matrix
mkdir -p "$LOGS"
results=()
failed=0

run() {
    local name="$1"; shift
    local log="$LOGS/${name// /_}.log"
    echo "=== $name"
    if "$@" > "$log" 2>&1; then
        results+=("ok   $name")
    else
        results+=("FAIL $name  (see $log)")
        failed=1
    fi
    # The suites write in colour: the codes are taken out before the match.
    sed 's/\x1b\[[0-9;]*m//g' "$log" | grep -aE '^(OK \(|Tests:|FAIL|ok )' | sed 's/^/    /' || true
}

for version in "${VERSIONS[@]}"; do
    for engine in "${ENGINES[@]}"; do
        for suite in unit functional; do
            run "HumHub $version $engine $suite" \
                env HUMHUB_IMAGE="humhub/humhub:$version" DB_ENGINE="$engine" bash tests/bin/run-humhub-tests.sh "$suite"
        done
    done
done

if [ -z "${SKIP_UPGRADE:-}" ]; then
    for engine in "${ENGINES[@]}"; do
        run "upgrade module ${FROM_MODULE:-previous release} to working tree on HumHub $LATEST $engine" \
            env HUMHUB_VERSION="$LATEST" DB_ENGINE="$engine" bash tests/bin/run-humhub-upgrade.sh
        if [ "$OLDEST" != "$LATEST" ]; then
            run "upgrade HumHub $OLDEST to $LATEST with the working tree $engine" \
                env FROM_HUMHUB="$OLDEST" TO_HUMHUB="$LATEST" FROM_MODULE=working DB_ENGINE="$engine" bash tests/bin/run-humhub-upgrade.sh
        fi
    done
fi

echo
echo "Summary:"
printf '  %s\n' "${results[@]}"
exit "$failed"
