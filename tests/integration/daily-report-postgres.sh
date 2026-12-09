#!/bin/sh
set -eu

# Fully isolated PostgreSQL integration test. Uses a disposable container and
# a fake Telegram delivery ledger; it never reads application/production secrets.
ROOT="$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)"
NAME="roulette-daily-it-$$"
IMAGE="postgres:16-alpine"
cleanup() {
  docker rm -f "$NAME" >/dev/null 2>&1 || true
  docker volume rm "$NAME-data" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

docker run -d --name "$NAME" \
  -e POSTGRES_PASSWORD=local_test_only \
  -e POSTGRES_DB=daily_test \
  -v "$NAME-data:/var/lib/postgresql/data" \
  "$IMAGE" >/dev/null

ready=0
for _ in $(seq 1 40); do
  if docker exec "$NAME" pg_isready -U postgres -d daily_test >/dev/null 2>&1 \
    && docker exec "$NAME" psql -X -U postgres -d daily_test -Atc 'SELECT 1' >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 1
done
test "$ready" -eq 1 || { echo "PostgreSQL did not become ready" >&2; exit 1; }

psql() {
  docker exec -i "$NAME" psql -X -v ON_ERROR_STOP=1 -U postgres -d daily_test "$@"
}

# Model the existing history table and role expected by the migration.
psql <<'SQL'
CREATE ROLE anon NOLOGIN;
CREATE ROLE authenticated NOLOGIN;
CREATE ROLE service_role NOLOGIN;
CREATE TABLE public.roulette_rounds (
  round_id text PRIMARY KEY,
  table_id text NOT NULL,
  outcome_at timestamptz NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now()
);
INSERT INTO public.roulette_rounds(round_id, table_id, outcome_at)
VALUES ('history-before', 'table-it', '2026-12-07T12:00:00Z');
SQL
psql < "$ROOT/supabase/migrations/202612080001_daily_cycle_reports.sql" >/dev/null

psql <<'SQL'
-- Outcomes on either side of Sao Paulo midnight (03:00Z), one pending cycle.
DO $$
BEGIN
 IF ('2026-12-08T03:00:00Z'::timestamptz AT TIME ZONE 'America/Sao_Paulo')::time <> time '00:00:00' THEN
   RAISE EXCEPTION 'timezone midnight boundary mismatch';
 END IF;
END $$;
INSERT INTO public.roulette_rounds(round_id, table_id, outcome_at)
VALUES
 ('r1','table-it','2026-12-08T02:58:00Z'),
 ('r2','table-it','2026-12-08T02:59:00Z'),
 ('r3','table-it','2026-12-08T03:01:00Z');
SELECT public.corvo_close_daily_report(
 'table-it','2026-12-07','America/Sao_Paulo',
 '{"wins_direct":1,"wins_g1":0,"losses":1,"pending":1,"zero":0}'::jsonb,
 2,0.5,'[{"cycle_id":"pending-at-close"}]'::jsonb
);
DO $$
BEGIN
 IF (SELECT count(*) FROM public.roulette_rounds) <> 4 THEN
   RAISE EXCEPTION 'history was not preserved';
 END IF;
 IF (SELECT resolved FROM public.daily_cycle_reports
     WHERE table_id='table-it' AND report_date='2026-12-07') <> 2 THEN
   RAISE EXCEPTION 'resolved count mismatch';
 END IF;
 IF (SELECT pending_at_close->0->>'cycle_id' FROM public.daily_cycle_reports
     WHERE table_id='table-it' AND report_date='2026-12-07') <> 'pending-at-close' THEN
   RAISE EXCEPTION 'pending cycle snapshot mismatch';
 END IF;
 IF (SELECT count(*) FROM public.roulette_rounds WHERE outcome_at >= '2026-12-08T03:00Z') <> 1 THEN
   RAISE EXCEPTION 'new-day round boundary mismatch';
 END IF;
END $$;
SQL

# Duplicate close is idempotent; race actual independent sessions for one claim.
psql <<'SQL'
SELECT public.corvo_close_daily_report(
 'table-it','2026-12-07','America/Sao_Paulo',
 '{"wins_direct":99}'::jsonb,99,1.0,'[]'::jsonb
);
DO $$
BEGIN
 IF (SELECT resolved FROM public.daily_cycle_reports WHERE table_id='table-it' AND report_date='2026-12-07') <> 2 THEN
   RAISE EXCEPTION 'duplicate close overwrote immutable report';
 END IF;
END $$;
SQL
claim_a_file="$(mktemp)"
claim_b_file="$(mktemp)"
psql -Atc "SELECT public.corvo_claim_daily_report('table-it','2026-12-07')" >"$claim_a_file" &
pid_a=$!
psql -Atc "SELECT public.corvo_claim_daily_report('table-it','2026-12-07')" >"$claim_b_file" &
pid_b=$!
wait "$pid_a"
wait "$pid_b"
claims="$(cat "$claim_a_file" "$claim_b_file" | sort | tr '\n' ' ')"
rm -f "$claim_a_file" "$claim_b_file"
test "$claims" = "f t "

# A proven failure is retryable; uncertain/in-flight delivery is not auto-retried.
psql <<'SQL'
SELECT public.corvo_finish_daily_report('table-it','2026-12-07','FAILED');
DO $$
BEGIN
 IF NOT public.corvo_claim_daily_report('table-it','2026-12-07') THEN
   RAISE EXCEPTION 'confirmed failure was not retryable';
 END IF;
END $$;
SELECT public.corvo_finish_daily_report('table-it','2026-12-07','UNKNOWN');
DO $$
BEGIN
 IF public.corvo_claim_daily_report('table-it','2026-12-07') THEN
   RAISE EXCEPTION 'uncertain delivery was retried';
 END IF;
 IF NOT has_table_privilege('service_role','public.daily_cycle_reports','SELECT')
    OR has_table_privilege('anon','public.daily_cycle_reports','SELECT')
    OR has_table_privilege('authenticated','public.daily_cycle_reports','SELECT') THEN
   RAISE EXCEPTION 'table grants are not least privilege';
 END IF;
END $$;
SQL

# Crash/restart the isolated database and verify report + source history survive.
docker restart "$NAME" >/dev/null
ready=0
for _ in $(seq 1 40); do
  if docker exec "$NAME" pg_isready -U postgres -d daily_test >/dev/null 2>&1 \
    && docker exec "$NAME" psql -X -U postgres -d daily_test -Atc 'SELECT 1' >/dev/null 2>&1; then ready=1; break; fi
  sleep 1
done
test "$ready" -eq 1 || { echo "PostgreSQL did not recover after restart" >&2; exit 1; }
psql <<'SQL'
DO $$
BEGIN
 IF (SELECT count(*) FROM public.daily_cycle_reports WHERE table_id='table-it') <> 1 THEN
   RAISE EXCEPTION 'daily report was lost after database restart';
 END IF;
 IF (SELECT count(*) FROM public.roulette_rounds) <> 4 THEN
   RAISE EXCEPTION 'round history was lost after database restart';
 END IF;
END $$;
SQL

# The collector's daily reset runs before source polling; emulate source outage
# and prove the report close itself needs only persisted checkpoints.
psql <<'SQL'
SELECT public.corvo_close_daily_report(
 'table-it','2026-12-06','America/Sao_Paulo',
 '{"wins_direct":0,"wins_g1":0,"losses":0,"pending":0,"zero":0}'::jsonb,
 0,NULL,'[]'::jsonb
);
DO $$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM public.daily_cycle_reports
     WHERE table_id='table-it' AND report_date='2026-12-06') THEN
   RAISE EXCEPTION 'late close failed while external source is unavailable';
 END IF;
 IF (SELECT count(*) FROM public.daily_cycle_reports WHERE table_id='table-it') <> 2 THEN
   RAISE EXCEPTION 'missed close recovery did not persist report';
 END IF;
END $$;
SQL

echo "PASS local PostgreSQL migration, fixed-clock timezone boundary, counts/pending snapshot, history preservation, idempotent/late close during source outage, concurrent claims, DB restart recovery, delivery retry/UNKNOWN policy, and role grants"
