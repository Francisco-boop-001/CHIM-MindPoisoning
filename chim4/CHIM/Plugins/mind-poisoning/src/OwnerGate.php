<?php
declare(strict_types=1);

namespace MindPoisoning;

use Chim\Managers\PluginManager\Api\PluginContext;
use Throwable;

/**
 * Reads the parts of chim's NPC record that decide whether an NPC's opinions may change, and the authored notes it
 * holds about other people. The plugin API has no reader for these, so they are read from core_npc with SELECT,
 * which plugin SQL may do; a column a future chim renames reads as "not known".
 *
 * CHIM (Legacy) refused relationship writes while CHIM's AI interaction was off or the NPC's profile was locked, and
 * gave the model each relationship's relation, note, best and worst texts. In CHIM the AI switch is per NPC, the
 * profile lock is the same lock_profile column, and those four texts live in the NPC's sentiment seed.
 */
final class OwnerGate
{
    private const NOTE_FIELDS = ['relation', 'note', 'best', 'worst'];
    private const NOTE_BYTES = 160;

    /** @var array<int, array<string, array<string, string>>> */
    private array $notes = [];

    public function __construct(private readonly PluginContext $context)
    {
    }

    /**
     * Returns why this NPC's opinions may not change now, or null: interaction_off, profile_locked, owner_unknown,
     * or gate_unavailable when the record cannot be read (fails closed).
     */
    public function blocked(int $ownerId): ?string
    {
        try {
            $row = $this->context->database()->fetchOne(
                "SELECT lock_profile, metadata->>'active' AS active FROM core_npc WHERE character_id = ?",
                [$ownerId],
            );
        } catch (Throwable) {
            return 'gate_unavailable';
        }
        if ($row === null) {
            return 'owner_unknown';
        }
        if ($row['active'] !== 'true') {
            return 'interaction_off';
        }

        return (int) $row['lock_profile'] !== 0 ? 'profile_locked' : null;
    }

    /**
     * Returns the owner's authored relation, note, best and worst texts about one named person, each cut to 160 bytes.
     *
     * The player is never a seed target, so the player gets []. A schema without sentiment seeds reads as [].
     *
     * @return array<string, string>
     */
    public function notesAbout(int $ownerId, string $name): array
    {
        if (!isset($this->notes[$ownerId])) {
            $this->notes[$ownerId] = [];
            try {
                $row = $this->context->database()->fetchOne('SELECT sentiments FROM core_npc WHERE character_id = ?', [$ownerId]);
            } catch (Throwable) {
                $row = null;
            }
            $seed = is_string($row['sentiments'] ?? null) ? json_decode($row['sentiments'], true) : null;
            foreach (is_array($seed['targets'] ?? null) ? $seed['targets'] : [] as $target => $fields) {
                if (!is_array($fields)) {
                    continue;
                }
                $kept = [];
                foreach (self::NOTE_FIELDS as $field) {
                    $value = $fields[$field] ?? null;
                    if (is_string($value) && trim($value) !== '' && preg_match('//u', $value) === 1) {
                        $kept[$field] = mb_strcut(trim($value), 0, self::NOTE_BYTES, 'UTF-8');
                    }
                }
                if ($kept !== []) {
                    $this->notes[$ownerId][mb_strtolower(trim((string) $target), 'UTF-8')] = $kept;
                }
            }
        }

        return $this->notes[$ownerId][mb_strtolower(trim($name), 'UTF-8')] ?? [];
    }

    /**
     * Returns the first NPC subject whose catalog name changed or who is gone since the subjects were found, or null.
     *
     * @param array<string, array{name: string, id: int|null}> $subjects
     */
    public function staleSubject(array $subjects): ?string
    {
        foreach ($subjects as $token => $subject) {
            if ($subject['id'] === null) {
                continue;
            }
            $now = $this->context->core()->npcs()->get($subject['id']);
            if ($now === null || trim($now['name']) !== $subject['name']) {
                return $token;
            }
        }

        return null;
    }
}
