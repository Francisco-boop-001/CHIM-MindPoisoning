CREATE TABLE mp_judgments (
    id bigserial PRIMARY KEY,
    playthrough_id uuid NOT NULL,
    owner_id bigint NOT NULL CHECK (owner_id > 0),
    source_event_id bigint NOT NULL CHECK (source_event_id > 0),
    source_gamets bigint NOT NULL CHECK (source_gamets >= 0),
    source_gametm bigint NOT NULL DEFAULT 0 CHECK (source_gametm >= 0),
    route text NOT NULL CHECK (route IN ('direct', 'overheard', 'reflection')),
    target_kind text NOT NULL CHECK (target_kind IN ('player', 'npc')),
    target_character_id bigint CHECK (
        (target_kind = 'player' AND target_character_id IS NULL)
        OR (target_kind = 'npc' AND target_character_id > 0)
    ),
    mentioned boolean NOT NULL,
    applied boolean NOT NULL,
    delta jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(delta) = 'object'),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE UNIQUE INDEX mp_judgments_unique_pair_idx
    ON mp_judgments (playthrough_id, owner_id, source_event_id, target_kind, COALESCE(target_character_id, 0));

CREATE INDEX mp_judgments_owner_time_idx
    ON mp_judgments (playthrough_id, owner_id, source_gamets, source_gametm, source_event_id);
