CREATE TABLE IF NOT EXISTS public.roulette_rounds (
    round_id text PRIMARY KEY,
    table_id text NOT NULL,
    number smallint NOT NULL CHECK (number BETWEEN 0 AND 36),
    color text NOT NULL CHECK (color IN ('red', 'black', 'green')),
    parity text NOT NULL CHECK (parity IN ('odd', 'even', 'zero')),
    started_at timestamptz NOT NULL,
    settled_at timestamptz NOT NULL,
    collected_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT roulette_rounds_settlement_after_start
        CHECK (settled_at >= started_at),
    CONSTRAINT roulette_rounds_outcome_integrity
        CHECK (
            (
                number = 0
                AND color = 'green'
                AND parity = 'zero'
            )
            OR
            (
                number BETWEEN 1 AND 36
                AND color = CASE
                    WHEN number IN (
                        1, 3, 5, 7, 9, 12, 14, 16, 18, 19,
                        21, 23, 25, 27, 30, 32, 34, 36
                    ) THEN 'red'
                    ELSE 'black'
                END
                AND parity = CASE
                    WHEN number % 2 = 0 THEN 'even'
                    ELSE 'odd'
                END
            )
        )
);

CREATE INDEX IF NOT EXISTS roulette_rounds_table_settled_idx
    ON public.roulette_rounds (table_id, settled_at DESC);

CREATE INDEX IF NOT EXISTS roulette_rounds_collected_idx
    ON public.roulette_rounds (collected_at DESC);

ALTER TABLE public.roulette_rounds ENABLE ROW LEVEL SECURITY;

GRANT USAGE ON SCHEMA public TO service_role;
GRANT SELECT, INSERT ON public.roulette_rounds TO service_role;
