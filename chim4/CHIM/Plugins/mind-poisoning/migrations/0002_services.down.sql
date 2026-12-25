DROP TABLE IF EXISTS written_documents;
DROP TABLE IF EXISTS reflection_lines;
DELETE FROM evaluations WHERE source_kind IN ('reflection', 'written') OR status IN ('running', 'skipped');
DROP INDEX IF EXISTS evaluations_jobs;
ALTER TABLE evaluations DROP COLUMN IF EXISTS job;
ALTER TABLE evaluations DROP COLUMN IF EXISTS ref;
ALTER TABLE evaluations DROP CONSTRAINT IF EXISTS evaluations_status_check;
ALTER TABLE evaluations ADD CONSTRAINT evaluations_status_check
    CHECK (status IN ('pending', 'applied', 'unchanged', 'invalid', 'failed'));
ALTER TABLE evaluations DROP CONSTRAINT IF EXISTS evaluations_listener_role_check;
ALTER TABLE evaluations ADD CONSTRAINT evaluations_listener_role_check
    CHECK (listener_role IN ('addressed', 'overheard'));
ALTER TABLE evaluations DROP CONSTRAINT IF EXISTS evaluations_source_kind_check;
ALTER TABLE evaluations ADD CONSTRAINT evaluations_source_kind_check
    CHECK (source_kind IN ('player', 'npc'));
