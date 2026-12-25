-- Private Conversation reflections and written letters are judged through the plugin's services, in the evaluate
-- worker. Their claims share the evaluations table: event_id is the final reflection line or the letter's exposure
-- event, listener_id the NPC whose own opinions may change. job holds the work until the worker finishes it; a
-- letter body is kept only that long.
ALTER TABLE evaluations DROP CONSTRAINT IF EXISTS evaluations_source_kind_check;
ALTER TABLE evaluations ADD CONSTRAINT evaluations_source_kind_check
    CHECK (source_kind IN ('player', 'npc', 'reflection', 'written'));
ALTER TABLE evaluations DROP CONSTRAINT IF EXISTS evaluations_listener_role_check;
ALTER TABLE evaluations ADD CONSTRAINT evaluations_listener_role_check
    CHECK (listener_role IN ('addressed', 'overheard', 'reflecting', 'recipient'));
ALTER TABLE evaluations DROP CONSTRAINT IF EXISTS evaluations_status_check;
ALTER TABLE evaluations ADD CONSTRAINT evaluations_status_check
    CHECK (status IN ('pending', 'running', 'applied', 'unchanged', 'skipped', 'invalid', 'failed'));
ALTER TABLE evaluations ADD COLUMN ref TEXT;
ALTER TABLE evaluations ADD COLUMN job JSONB;

CREATE INDEX evaluations_jobs ON evaluations (status, id) WHERE job IS NOT NULL;

-- One spoken line counts in one reflection only. text_sha256 stays after the worker drops the job, so a repeated
-- submit() can still be matched to its claim.
CREATE TABLE reflection_lines (
    playthrough_id TEXT NOT NULL,
    actor_id INTEGER NOT NULL,
    event_id BIGINT NOT NULL,
    text_sha256 TEXT NOT NULL,
    final_event_id BIGINT NOT NULL,
    gamets BIGINT NOT NULL,
    PRIMARY KEY (playthrough_id, actor_id, event_id)
);

-- One letter (document) is bound to one exposure event and one recipient per playthrough.
CREATE TABLE written_documents (
    playthrough_id TEXT NOT NULL,
    document_id TEXT NOT NULL,
    event_id BIGINT NOT NULL,
    recipient_id INTEGER NOT NULL,
    gamets BIGINT NOT NULL,
    PRIMARY KEY (playthrough_id, document_id)
);
