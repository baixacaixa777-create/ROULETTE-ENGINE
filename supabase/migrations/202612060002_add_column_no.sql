ALTER TABLE public.roulette_rounds
    ADD COLUMN column_no smallint
    GENERATED ALWAYS AS (
        CASE
            WHEN number = 0 THEN NULL::smallint
            ELSE (((number - 1) % 3) + 1)::smallint
        END
    ) STORED;

ALTER TABLE public.roulette_rounds
    ADD CONSTRAINT roulette_rounds_column_integrity
    CHECK (
        (number = 0 AND column_no IS NULL)
        OR
        (
            number BETWEEN 1 AND 36
            AND column_no BETWEEN 1 AND 3
            AND column_no = ((number - 1) % 3) + 1
        )
    );

CREATE INDEX IF NOT EXISTS roulette_rounds_table_column_settled_idx
    ON public.roulette_rounds (table_id, column_no, settled_at DESC);
