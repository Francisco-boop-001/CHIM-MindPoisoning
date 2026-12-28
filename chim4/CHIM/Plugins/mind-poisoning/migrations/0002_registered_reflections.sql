CREATE TABLE reflection_registrations (
    registration_id uuid PRIMARY KEY,
    intent_id uuid NOT NULL UNIQUE,
    nonce_sha256 character(64) NOT NULL UNIQUE CHECK (nonce_sha256 ~ '^[a-f0-9]{64}$'),
    playthrough_id uuid NOT NULL,
    session_id uuid NOT NULL,
    control_revision bigint NOT NULL CHECK (control_revision >= 0),
    owner_id bigint NOT NULL CHECK (owner_id > 0),
    direction_sha256 character(64) NOT NULL CHECK (direction_sha256 ~ '^[a-f0-9]{64}$'),
    allowed_npc_target_ids jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(allowed_npc_target_ids) = 'array'),
    moment_id uuid,
    planner_request_id uuid,
    director_plan_id uuid,
    plan_message_id bigint,
    plan_sha256 character(64),
    status text NOT NULL CHECK (status IN (
        'requesting', 'pending', 'accepted', 'source_pending', 'plan_invalid', 'line_invalid', 'cancelled',
        'stale_scope', 'no_terminal_source', 'ambiguous_source', 'evaluation_failed', 'policy_paused',
        'core_owned_only', 'no_native_subjects'
    )),
    observed_event_ids jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(observed_event_ids) = 'array'),
    accepted_event_ids jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(accepted_event_ids) = 'array'),
    source_proof jsonb,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    expires_at timestamptz NOT NULL,
    CHECK (expires_at > created_at)
);

CREATE INDEX reflection_registrations_pending_idx
    ON reflection_registrations (playthrough_id, session_id, owner_id, expires_at)
    WHERE status IN ('requesting', 'pending');

