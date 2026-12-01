#!/usr/bin/env bash
# CW-1145 F2 (Codex T2-3): READ ONLY. Says, under the install lock install_cron.sh and push_code.sh take, whether the writers are paused
# (an install_cron.sh --migrate run that stopped part way) and WHICH run paused them: the record install_cron.sh writes before it pauses
# anything ($R/etc/cw/cw-prod.paused-for: the release it was installing, the release running then, the migrations pending then, when).
# A go-live kit resumes a pause only when this says it is its own release's (PAUSED THIS); any other pause is a person's.
# Run as root ON the production box; it needs no file of the release (a kit may send it on stdin: bash -s -- <args> < install_pause.sh):
#
#   bash install_pause.sh [--expect-revision=<commit> --expect-pending=<migration>[,<migration>...]]
#
# Prints two lines, then exits 0:
#   INSTALL paused=<yes|no> markers=<cron,web,fpm|none> record=<ok|absent|bad> revision=<commit|-> running=<commit|none|-> pending=<list|none|->
#           at=<UTC time|-> staged=<commit|none> live=<commit|none>
#       markers: the paused writers (the cron file aside, the vhost off, php-fpm stopped); the record's fields only when it is whole and
#       well formed (else -); staged: the release copy's REVISION (/opt/cw-prod-release); live: the running release's (/opt/cw-prod).
#   CLEAR                     no writer paused (a record left without a paused writer is no pause: the run stopped before pausing)
#   PAUSED                    paused (no expectation given)
#   PAUSED THIS               paused, the record says: release <--expect-revision>, pending exactly <--expect-pending> (in the order
#                             bin/migrate.php --status lists them), AND the release copy it read is that release (F3, T1-6)
#   PAUSED OTHER: <why>       paused by another release, for other migrations, with no whole record (an installer older than this
#                             one, or a person), or the release copy is another release: never resumed by a kit
# What it says can change as soon as it lets the lock go: the kit's resume is install_cron.sh --expect-pause=<the same migrations>, which
# checks the same again under its own lock before it builds, pauses or migrates anything (F3, T2-3).
# The lock not had within 30 s: LOCKED, exit 3 (an install or a push is running). Usage, or not root: exit 2. Writes nothing (the lock
# file is opened to append, created empty when missing, as the installer itself does).
set -euo pipefail
# CW_DEPLOY_ROOT: tests/Unit/ProductionDeployBehaviourTest.php runs this script against a temporary tree, every path below
# under $R, with its stub commands on PATH. A root is taken only when it holds the marker .cw-deploy-test-root, this is
# not a CW server (the kernel's own hostname, which no stub can change; unreadable or empty: refused), and the stub
# systemctl comes first on PATH. Unset, as it always is on the servers, $R is empty: every path is the real one.
R=${CW_DEPLOY_ROOT:-/}
R=${R%/}
if [[ -n $R ]]; then
    kernel_host=
    read -r kernel_host 2>/dev/null < /proc/sys/kernel/hostname || true
    [[ $R =~ ^/[A-Za-z0-9/._-]+$ && -f $R/.cw-deploy-test-root && -n $kernel_host ]] \
        && [[ ! $kernel_host =~ ^(cw-prod-lon1-01|vpg-ded-lon1-01|FlovEcom-Central-Warehouse)$ ]] \
        && grep -qsx '# cw-deploy-stub' "$(type -P systemctl)" \
        || { echo "install_pause: CW_DEPLOY_ROOT=$R is not a test tree (its marker, the stub commands first on PATH, never a CW server)" >&2; exit 2; }
fi

lock=$R/run/lock/cw-prod-install.lock
pause_record=$R/etc/cw/cw-prod.paused-for
paused_cron=$R/etc/cw/cw-prod.cron.paused
paused_web=$R/etc/cw/cw-https.paused
paused_fpm=$R/etc/cw/cw-fpm.stopped
src=$R/opt/cw-prod-release
live=$R/opt/cw-prod
usage() { echo "usage: install_pause.sh [--expect-revision=<commit> --expect-pending=<migration>[,<migration>...]]" >&2; exit 2; }
expect_rev=
expect_pending=
for a in "$@"; do
    case $a in
        --expect-revision=*) [[ -z $expect_rev ]] || usage; expect_rev=${a#*=} ;;
        --expect-pending=*) [[ -z $expect_pending ]] || usage; expect_pending=${a#*=} ;;
        *) usage ;;
    esac
done
mig='[0-9]{4}_[a-z0-9_]+\.sql'
[[ ( -z $expect_rev && -z $expect_pending ) || ( $expect_rev =~ ^[0-9a-f]{40}$ && $expect_pending =~ ^${mig}(,${mig})*$ ) ]] \
    || { echo "install_pause: --expect-revision (a whole commit id, 40 hex) and --expect-pending (migration files, comma separated) go together" >&2; usage; }
[[ $(id -u) -eq 0 ]] || { echo "install_pause: run as root" >&2; exit 2; }

exec 9>>"$lock"
flock -w 30 9 || { echo LOCKED; exit 3; }

rev_of() { local r; r=$(head -n 1 "$1" 2>/dev/null | tr -cd '0-9a-f' || true); [[ ${#r} -eq 40 ]] && echo "$r" || echo none; }
markers=
[[ -e $paused_cron ]] && markers+=,cron
[[ -e $paused_web ]] && markers+=,web
[[ -e $paused_fpm ]] && markers+=,fpm
markers=${markers#,}
record=absent
r_rev=- r_running=- r_pending=- r_at=-
if [[ -e $pause_record || -L $pause_record ]]; then
    record=bad
    if [[ -f $pause_record && ! -L $pause_record ]]; then
        declare -A got=()
        n=0 bad=0 v_rev= v_running= v_pending= v_at=
        while IFS= read -r line || [[ -n $line ]]; do
            n=$((n + 1))
            key=${line%%=*}
            val=${line#*=}
            [[ $line == *=* && $key =~ ^[a-z]+$ ]] || { bad=1; break; }
            [[ -z ${got[$key]+x} ]] || { bad=1; break; }
            got[$key]=1
            case $key in
                revision) [[ $val =~ ^[0-9a-f]{40}$ ]] && v_rev=$val || bad=1 ;;
                running) [[ $val =~ ^([0-9a-f]{40}|none)$ ]] && v_running=$val || bad=1 ;;
                pending) [[ $val =~ ^(none|${mig}(,${mig})*)$ ]] && v_pending=$val || bad=1 ;;
                at) [[ $val =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]] && v_at=$val || bad=1 ;;
                *) bad=1 ;;
            esac
            [[ $bad -eq 0 ]] || break
        done < "$pause_record"
        if [[ $bad -eq 0 && $n -eq 4 && ${#got[@]} -eq 4 ]]; then
            record=ok r_rev=$v_rev r_running=$v_running r_pending=$v_pending r_at=$v_at
        fi
    fi
fi
staged=$(rev_of "$src/REVISION")
echo "INSTALL paused=$([[ -n $markers ]] && echo yes || echo no) markers=${markers:-none} record=$record revision=$r_rev running=$r_running pending=$r_pending at=$r_at" \
    "staged=$staged live=$(rev_of "$live/REVISION")"
if [[ -z $markers ]]; then
    echo CLEAR
elif [[ -z $expect_rev ]]; then
    echo PAUSED
elif [[ $record != ok ]]; then
    echo "PAUSED OTHER: no whole record of the run that paused the writers (record=$record: an installer older than CW-1145 F2, or a person)"
elif [[ $r_rev != "$expect_rev" ]]; then
    echo "PAUSED OTHER: paused while installing release $r_rev, not $expect_rev"
elif [[ $r_pending != "$expect_pending" ]]; then
    echo "PAUSED OTHER: paused for the migrations $r_pending, not $expect_pending"
elif [[ $staged != "$expect_rev" ]]; then
    echo "PAUSED OTHER: the release copy is $staged, not $expect_rev"
else
    echo "PAUSED THIS"
fi
exit 0
