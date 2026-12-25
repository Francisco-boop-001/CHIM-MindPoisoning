-- Runs in the plugin's own schema, plugin_mind_poisoning.
-- One row per heard line and listener: the claim that stops a second delivery of the same line from judging twice,
-- then what the model decided. The dialogue itself is not stored; judgments keep only short evidence excerpts.
CREATE TABLE evaluations (
    id BIGSERIAL PRIMARY KEY,
    event_id BIGINT NOT NULL,
    listener_id INTEGER NOT NULL,
    playthrough_id TEXT NOT NULL,
    gamets BIGINT NOT NULL,
    source_kind TEXT NOT NULL CHECK (source_kind IN ('player', 'npc')),
    speaker_id INTEGER,
    speaker_name TEXT NOT NULL,
    listener_name TEXT NOT NULL,
    listener_role TEXT NOT NULL CHECK (listener_role IN ('addressed', 'overheard')),
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'applied', 'unchanged', 'invalid', 'failed')),
    reason TEXT,
    judgments JSONB NOT NULL DEFAULT '[]'::jsonb,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (event_id, listener_id)
);

CREATE INDEX evaluations_recent ON evaluations (playthrough_id, gamets DESC);
CREATE INDEX evaluations_listener ON evaluations (playthrough_id, listener_id, gamets DESC);
