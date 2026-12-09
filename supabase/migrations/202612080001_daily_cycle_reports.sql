CREATE TABLE IF NOT EXISTS public.daily_cycle_reports (
    table_id text NOT NULL,
    report_date date NOT NULL,
    timezone text NOT NULL CHECK (timezone = 'America/Sao_Paulo'),
    counts jsonb NOT NULL CHECK (jsonb_typeof(counts) = 'object'),
    resolved integer NOT NULL CHECK (resolved >= 0),
    hit_rate double precision,
    pending_at_close jsonb,
    delivery_state text NOT NULL DEFAULT 'PENDING'
        CHECK (delivery_state IN ('PENDING', 'SENDING', 'SENT', 'FAILED', 'UNKNOWN')),
    delivery_attempted_at timestamptz,
    updated_at timestamptz NOT NULL DEFAULT now(),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (table_id, report_date)
);

ALTER TABLE public.daily_cycle_reports ENABLE ROW LEVEL SECURITY;
GRANT SELECT, INSERT, UPDATE ON public.daily_cycle_reports TO service_role;

CREATE OR REPLACE FUNCTION public.corvo_close_daily_report(
    p_table_id text,
    p_report_date date,
    p_timezone text,
    p_counts jsonb,
    p_resolved integer,
    p_hit_rate double precision,
    p_pending_at_close jsonb
) RETURNS SETOF public.daily_cycle_reports
LANGUAGE plpgsql SECURITY INVOKER SET search_path = public AS $$
BEGIN
    IF p_table_id IS NULL OR length(trim(p_table_id)) = 0
       OR p_timezone <> 'America/Sao_Paulo'
       OR p_counts IS NULL OR jsonb_typeof(p_counts) <> 'object'
       OR p_resolved < 0 OR p_hit_rate < 0 OR p_hit_rate > 1 THEN
        RAISE EXCEPTION 'Invalid daily report snapshot';
    END IF;
    INSERT INTO public.daily_cycle_reports
        (table_id, report_date, timezone, counts, resolved, hit_rate, pending_at_close)
    VALUES
        (p_table_id, p_report_date, p_timezone, p_counts, p_resolved, p_hit_rate, p_pending_at_close)
    ON CONFLICT (table_id, report_date) DO NOTHING;
    RETURN QUERY SELECT * FROM public.daily_cycle_reports
        WHERE table_id = p_table_id AND report_date = p_report_date;
END;
$$;

CREATE OR REPLACE FUNCTION public.corvo_claim_daily_report(
    p_table_id text, p_report_date date
) RETURNS boolean
LANGUAGE plpgsql SECURITY INVOKER SET search_path = public AS $$
DECLARE claimed integer;
BEGIN
    UPDATE public.daily_cycle_reports
       SET delivery_state = 'SENDING', delivery_attempted_at = now()
     WHERE table_id = p_table_id AND report_date = p_report_date
         AND (
            delivery_state IN ('PENDING', 'FAILED')
         );
    GET DIAGNOSTICS claimed = ROW_COUNT;
    RETURN claimed = 1;
END;
$$;

CREATE OR REPLACE FUNCTION public.corvo_finish_daily_report(
    p_table_id text, p_report_date date, p_delivery_state text
) RETURNS boolean
LANGUAGE plpgsql SECURITY INVOKER SET search_path = public AS $$
DECLARE changed integer;
BEGIN
    IF p_delivery_state NOT IN ('SENT', 'FAILED', 'UNKNOWN') THEN
        RAISE EXCEPTION 'Invalid daily report delivery state';
    END IF;
    UPDATE public.daily_cycle_reports SET delivery_state = p_delivery_state, updated_at = now()
     WHERE table_id = p_table_id AND report_date = p_report_date
       AND delivery_state = 'SENDING';
    GET DIAGNOSTICS changed = ROW_COUNT;
    RETURN changed = 1;
END;
$$;

GRANT EXECUTE ON FUNCTION public.corvo_close_daily_report(text, date, text, jsonb, integer, double precision, jsonb) TO service_role;
GRANT EXECUTE ON FUNCTION public.corvo_claim_daily_report(text, date) TO service_role;
GRANT EXECUTE ON FUNCTION public.corvo_finish_daily_report(text, date, text) TO service_role;
REVOKE ALL ON FUNCTION public.corvo_close_daily_report(text, date, text, jsonb, integer, double precision, jsonb) FROM PUBLIC, anon, authenticated;
REVOKE ALL ON FUNCTION public.corvo_claim_daily_report(text, date) FROM PUBLIC, anon, authenticated;
REVOKE ALL ON FUNCTION public.corvo_finish_daily_report(text, date, text) FROM PUBLIC, anon, authenticated;
