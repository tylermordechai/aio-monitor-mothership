#!/usr/bin/env bash
# 12-retention.sh: partitions, summaries, retention and health checks
# (milestone 4, M-075 to M-079).
#   - the nightly job and its timer (aio-nightly, 01:15 UTC, confirm);
#   - the health checks and their timer (aio-health, every minute);
#   - the first partition run, then a first nightly run;
#   - checks.
# The first run splits the data collected so far into days; it takes a few
# minutes on hard drives and prints a line per table (M-069).
#
# Needs sudo: yes (run as aioadmin with sudo). Reboots: no.
# Safe to re-run: yes. Run after a git pull and, in this order: 06 (migrations
# 0009 and 0010), 09 (tests), then this.
# Usage: sudo bash setup/12-retention.sh
# Requirements: MS-DAT-02, MS-DAT-03, MS-OPS-05, MS-OPS-06, MS-SEC-04, MS-SEC-08, MS-SEC-09.

source "$(dirname "$0")/lib.sh"
need_root
banner "Nightly summaries, partitions and retention; health checks" "yes" "no"

DB=$AIO_DB_NAME
HEALTH_DIR=/var/lib/aio-mothership/health
URL="https://$AIO_IP"
WEBCA="$AIO_ETC/pki/public/web-ca.crt"
db() { mariadb -N -e "$1" "$DB"; }
mig() { [[ $(db "SELECT COUNT(*) FROM schema_migrations WHERE version='$1'") == 1 ]]; }
mig 0009_retention || die "migration 0009 isn't applied; run 06-mariadb.sh first"
mig 0010_health || die "migration 0010 isn't applied; run 06-mariadb.sh first"
[[ -f "$AIO_REPO/vendor/autoload.php" ]] || die "vendor/ missing; run 09-app.sh first"

install -d -m 0755 -o root -g root /var/lib/aio-mothership "$HEALTH_DIR"
CHANGED=0
for u in aio-nightly.service aio-nightly.timer aio-health.service aio-health.timer; do
    render "$u" "/etc/systemd/system/$u" && CHANGED=1 || true
done
[[ $CHANGED -eq 1 ]] && systemctl daemon-reload

info "partitions (the first run splits the data so far: a line per table, some minutes)"
php "$AIO_REPO/tools/jobs/nightly.php" --only=partitions && PART=0 || PART=1
info "one connections-per-hour run, so the summaries can use it"
systemctl start aio-flow-rollup.service || warn "aio-flow-rollup.service failed"
info "the nightly job, as the timer runs it: summaries, partitions, retention (some minutes the first time)"
systemctl start aio-nightly.service && NIGHT=0 || NIGHT=1
journalctl -u aio-nightly.service -n 25 --no-pager -o cat 2>/dev/null || true
systemctl enable --quiet --now aio-nightly.timer aio-health.timer
info "the health checks"
systemctl start aio-health.service && HEALTH=0 || HEALTH=1

echo
is0() { [[ $1 -eq 0 ]]; }
job_ok() { [[ $(db "SELECT status FROM job_runs WHERE job='$1' ORDER BY id DESC LIMIT 1") == ok ]]; }
days_ahead() {
    # Every day table has a partition for today plus 7 days, every month table for 2 months on.
    php -r 'require "'"$AIO_REPO"'/vendor/autoload.php"; use Aio\Config; $c = Config::load();
        $a = (new Aio\Jobs\Partitions(new Aio\Jobs\PartitionStore(Aio\Db::connect($c->string("db", "maint_cnf"), $c->string("db", "name")))))->ahead(gmdate("Y-m-d"));
        $bad = array_filter($a, fn ($x) => $x["ahead"] < Aio\Jobs\Partitions::wanted($x["unit"])); exit(count($a) > 30 && $bad === [] ? 0 : 1);'
}
future_empty() {
    # Nothing but rows dated later than 7 days ahead may be in p_future; agents may be 1 day ahead at most.
    local t
    for t in net_flows process_events snapshots agent_heartbeats ingest_batches; do
        [[ $(db "SELECT COUNT(*) FROM $t PARTITION (p_future)") == 0 ]] || return 1
    done
}
rerun_nothing() { php "$AIO_REPO/tools/jobs/nightly.php" --only=partitions | grep -q 'made 0'; }
dry_run() { php "$AIO_REPO/tools/jobs/nightly.php" --only=retention --dry-run | grep -q 'RESULT: OK'; }
drop_needs_yes() { ! php "$AIO_REPO/tools/jobs/nightly.php" --only=retention --keep-days=5; }
refused() { local before; before=$(db "SELECT keep_days FROM retention_policies WHERE table_name='$1'"); ! php "$AIO_REPO/bin/retention.php" set "$1" "$2" && [[ $(db "SELECT keep_days FROM retention_policies WHERE table_name='$1'") == "$before" ]]; }
lists() { php "$AIO_REPO/bin/retention.php" list | grep -q '^audit_log *730'; }
maint_only() {
    # MS-SEC-04: only aio_maint may change partitions.
    local u
    for u in ingest dashboard analyst admin; do
        if mariadb -N -e "SHOW GRANTS FOR 'aio_$u'@'localhost'" | grep -qE '\b(ALTER|DROP)\b'; then return 1; fi
    done
    mariadb -N -e "SHOW GRANTS FOR 'aio_maint'@'localhost'" | grep -q 'ALTER'
}
health_rows() { [[ $(db "SELECT COUNT(*) FROM health_checks WHERE checked_at > UTC_TIMESTAMP() - INTERVAL 3 MINUTE") -ge 13 ]]; }
health_state_public() { [[ $(stat -c '%a' "$HEALTH_DIR/state.json") == 644 ]] && ! grep -qiE 'password|/etc/' "$HEALTH_DIR/state.json"; }
health_json() { curl -sS --max-time 15 --cacert "$WEBCA" "$URL/health.php" | grep -q '"health":{"state"'; }
redirects() { [[ $(curl -sS --max-time 15 --cacert "$WEBCA" -o /dev/null -w '%{http_code}' "$URL$1") == 303 ]]; }
logs_clean() { ! journalctl -u aio-nightly.service -u aio-health.service --since today --no-pager -o cat 2>/dev/null | grep -qiE 'password|PRIVATE'; }

check "the partition run succeeded" is0 "$PART"
check "the nightly run succeeded, as systemd runs it" is0 "$NIGHT"
check "job_runs: summaries ok" job_ok summaries
check "job_runs: partitions ok" job_ok partitions
check "job_runs: retention ok" job_ok retention
check "every partitioned table has 7 days (summaries: 2 months) ahead (MS-DAT-02)" days_ahead
check "p_future is empty in the big tables" future_empty
check "a second partition run makes nothing" rerun_nothing
check "retention dry run" dry_run
check "a shorter test period without --yes-drop-data is refused" drop_needs_yes
check "bin/retention.php list shows the audit log kept 730 days" lists
check "bin/retention.php refuses the audit log under 2 years (MS-SEC-08)" refused audit_log 729
check "bin/retention.php refuses command lines over 30 days (MS-SEC-09)" refused process_command_lines 31
check "only aio_maint may alter or drop (MS-SEC-04)" maint_only
check "aio-nightly.timer is active" systemctl is-active --quiet aio-nightly.timer
check "aio-health.timer is active" systemctl is-active --quiet aio-health.timer
check "the health job ran, as systemd runs it" is0 "$HEALTH"
check "health_checks has fresh results" health_rows
check "the health state file is public and has no secret" health_state_public
check "health.php shows the state without signing in" health_json
check "443: signed out, the Health page redirects" redirects /health
check "443: signed out, the Retention page redirects" redirects /admin/retention
check "the jobs' logs have no password or key (MS-SEC-10)" logs_clean

echo
info "The checks now:"
db "SELECT CONCAT(RPAD(state, 5, ' '), RPAD(name, 18, ' '), message) FROM health_checks ORDER BY FIELD(state, 'fail', 'warn', 'ok', 'na'), name"
info "Nightly job: journalctl -u aio-nightly.service -n 50"
finish
