-- Older local drafts may have applied 0002 before this scope fence existed.
-- NULL stays unknown and is rejected by current ticket readers.
ALTER TABLE reflection_registrations
    ADD COLUMN IF NOT EXISTS control_revision bigint CHECK (control_revision >= 0);
