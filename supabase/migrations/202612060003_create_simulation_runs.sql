CREATE TABLE IF NOT EXISTS public.simulation_runs (
    simulation_id text PRIMARY KEY,
    table_id text NOT NULL,
    created_at timestamptz NOT NULL,
    mode text NOT NULL CHECK (mode = 'virtual_only'),
    records jsonb NOT NULL CHECK (jsonb_typeof(records) = 'array'),
    metrics jsonb NOT NULL CHECK (jsonb_typeof(metrics) = 'object')
);

ALTER TABLE public.simulation_runs ENABLE ROW LEVEL SECURITY;
GRANT SELECT, INSERT ON public.simulation_runs TO service_role;
CREATE INDEX IF NOT EXISTS simulation_runs_table_created_at_idx
    ON public.simulation_runs (table_id, created_at DESC);
