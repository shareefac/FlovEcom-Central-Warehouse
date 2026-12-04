#!/usr/bin/env bash
# step 2 on the box, in a slot copy of 8c5a9ae1: the new migrator on cw_test_swapup + the bench (upgrade_new.php), then CW's own checks on the
# upgraded, used schema. Args: passed to upgrade_new.php.
set -uo pipefail
D=cw_test_swapup; P="php -d memory_limit=2G"
t() { local s=$(date +%s.%N); "$@"; local rc=$?; echo "## rc=$rc seconds=$(echo "$(date +%s.%N) - $s" | bc) :: $*"; return 0; }
echo "## release $(cat .release 2>/dev/null) php $(php -r 'echo PHP_VERSION;')"
t env CW_DB_NAME=$D timeout 5400 $P tests/perf/upgrade_new.php "$@"
t timeout 300 $P bin/migrate.php --db=$D --status
t timeout 1800 $P bin/invariants.php --db=$D --admin
t timeout 1800 $P bin/rebuild_profit_days.php --db=$D --admin --from=2026-11-01 --to=2026-12-04 --check
t timeout 1800 $P bin/rebuild_profit_days.php --db=$D --admin --owner-facts --check
