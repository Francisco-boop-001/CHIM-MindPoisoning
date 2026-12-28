CREATE TABLE owner_versions (
    character_id BIGINT PRIMARY KEY CHECK (character_id > 0),
    revision BIGINT NOT NULL DEFAULT 0 CHECK (revision >= 0)
);
