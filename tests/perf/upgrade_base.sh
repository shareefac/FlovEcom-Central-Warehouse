#!/usr/bin/env bash
# step 1 on the box, in a slot copy of 1ebf6492: build + fill + use cw_test_swapup, rebuild its day summaries and Dashboard facts, then the
# release before's own checks (baseline). Args: passed to upgrade_fill.php.
set -uo pipefail
D=cw_test_swapup; P="php -d memory_limit=2G"
t() { local s=$(date +%s.%N); "$@"; local rc=$?; echo "## rc=$rc seconds=$(echo "$(date +%s.%N) - $s" | bc) :: $*"; return 0; }
echo "## release $(cat .release 2>/dev/null) php $(php -r 'echo PHP_VERSION;')"
t env CW_DB_NAME=$D timeout 5400 $P tests/perf/upgrade_fill.php "$@"
t timeout 1800 $P bin/rebuild_profit_days.php --db=$D --admin --from=2026-11-01 --to=2026-12-04 --apply
t timeout 1800 $P bin/rebuild_profit_days.php --db=$D --admin --owner-facts --apply
t timeout 1800 $P bin/invariants.php --db=$D --admin
t timeout 1800 $P bin/rebuild_profit_days.php --db=$D --admin --from=2026-11-01 --to=2026-12-04 --check
t timeout 1800 $P bin/rebuild_profit_days.php --db=$D --admin --owner-facts --check
t timeout 300 $P bin/migrate.php --db=$D --status
