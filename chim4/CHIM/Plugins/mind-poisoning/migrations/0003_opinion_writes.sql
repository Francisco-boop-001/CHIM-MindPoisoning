-- Each opinion write takes a number from opinion_writes. The NPC data keeps the numbers of that NPC's newest writes
-- and the evaluation row keeps its own, so save.loaded can tell which applied judgments the loaded save does not hold.
CREATE SEQUENCE opinion_writes;
ALTER TABLE evaluations ADD COLUMN write_seq BIGINT;
