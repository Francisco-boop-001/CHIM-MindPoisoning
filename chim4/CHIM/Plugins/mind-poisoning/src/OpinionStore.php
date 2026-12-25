<?php
declare(strict_types=1);

namespace MindPoisoning;

use Chim\Managers\PluginManager\Api\PluginContext;

/**
 * Each NPC's opinions of other people, kept in the NPC's plugin data so they follow saves.
 *
 * CHIM (Legacy) wrote these changes into the core relationship map. CHIM has no core affinity, so the
 * plugin owns the same listener-to-subject edge: affinity from -100 to +100 and a relationship type.
 * Subjects are "player" or "npc:<character id>".
 */
final class OpinionStore
{
    /** The relationship types CHIM (Legacy) allowed; the model may only pick one of these. */
    public const TYPES = [
        'romantic', 'platonic', 'familial', 'professional', 'rival', 'enemy', 'neutral',
        'nemesis', 'estranged', 'transactional', 'protective', 'indebted', 'fanatical',
        'mentor', 'student', 'servant', 'client', 'patron', 'crush', 'ex',
        'betrayed', 'suspicious', 'admirer', 'jealous', 'fearful', 'obsessed',
        'awed', 'contempt', 'pitying', 'grateful', 'curious', 'dismissive',
    ];

    // A lasting bond is not replaced by a passing feeling about the same person.
    private const PROTECTED_TYPES = ['romantic', 'familial', 'professional'];
    private const PASSING_TYPES = [
        'jealous', 'protective', 'suspicious', 'fearful', 'obsessed', 'awed',
        'contempt', 'pitying', 'grateful', 'curious', 'dismissive', 'admirer',
    ];
    // Keeps one NPC's entry well under the 64 KiB plugin data limit.
    private const MAX_SUBJECTS = 256;
    // How many of the NPC's newest write numbers its data keeps (see MindPoisoningPlugin::forgetFuture()).
    public const WRITE_LEDGER = 32;

    public function __construct(private readonly PluginContext $context)
    {
    }

    /**
     * Returns the owner's valid opinions by subject token; damaged entries are left out.
     *
     * @return array<string, array{name: string, affinity: int, type: string, updated_gamets: int, event_id: int}>
     */
    public function opinionsOf(int $ownerId): array
    {
        return self::validOpinions($this->context->npcData($ownerId)['opinions'] ?? null);
    }

    /**
     * Returns the owner's opinion of one subject, or the neutral default when none is stored.
     *
     * @param array<string, array<string, mixed>> $opinions
     * @return array{aff: int, type: string}
     */
    public static function relation(array $opinions, string $subject): array
    {
        $entry = $opinions[$subject] ?? null;

        return ['aff' => (int) ($entry['affinity'] ?? 0), 'type' => (string) ($entry['type'] ?? 'neutral')];
    }

    /**
     * Applies validated judgments to one owner and returns what changed, or null when a save or load made the read stale.
     *
     * A write that changes something takes a number from the opinion_writes sequence and keeps it in the owner's data
     * (the newest WRITE_LEDGER numbers). The caller stores it on the evaluation row, so a load can find the rows whose
     * write the loaded save does not hold. write is null when nothing changed.
     *
     * @param list<array{subject: string, name: string, delta: int, type_to: string|null}> $changes
     * @return array{write: int|null, results: list<array<string, mixed>>}|null
     */
    public function apply(int $ownerId, array $changes, int $gamets, int $eventId): ?array
    {
        $database = $this->context->database();

        // The gossip judge and the evaluate worker run in separate processes: one read-merge-write per owner at a time.
        return $database->transactional(function () use ($database, $ownerId, $changes, $gamets, $eventId): ?array {
            $database->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', ['mind-poisoning:opinions:' . $ownerId]);
            $data = $this->context->npcData($ownerId);
            $opinions = self::validOpinions($data['opinions'] ?? null);
            $results = [];
            $changed = false;
            foreach ($changes as $change) {
                $token = $change['subject'];
                $before = self::relation($opinions, $token);
                $after = max(-100, min(100, $before['aff'] + $change['delta']));
                $typeTo = $before['type'];
                $typeKept = null;
                if ($change['type_to'] !== null && $change['type_to'] !== $before['type']) {
                    $typeKept = self::typePreservationReason($before['type'], $change['type_to']);
                    $typeTo = $typeKept === null ? $change['type_to'] : $before['type'];
                }
                $results[] = [
                    'subject' => $token,
                    'before' => $before['aff'],
                    'after' => $after,
                    'type_from' => $before['type'],
                    'type_to' => $typeTo,
                    'type_kept' => $typeKept,
                ];
                if ($after === $before['aff'] && $typeTo === $before['type']) {
                    continue;
                }
                $opinions[$token] = [
                    'name' => $change['name'],
                    'affinity' => $after,
                    'type' => $typeTo,
                    'updated_gamets' => $gamets,
                    'event_id' => $eventId,
                ];
                $changed = true;
            }
            if (!$changed) {
                return ['write' => null, 'results' => $results];
            }
            if (count($opinions) > self::MAX_SUBJECTS) {
                uasort($opinions, static fn (array $a, array $b): int => $b['updated_gamets'] <=> $a['updated_gamets']);
                $opinions = array_slice($opinions, 0, self::MAX_SUBJECTS, true);
            }
            $data['opinions'] = $opinions;
            $write = (int) $database->fetchOne('SELECT nextval(CAST(? AS regclass)) AS n', [$database->table('opinion_writes')])['n'];
            $writes = array_values(array_filter(is_array($data['writes'] ?? null) ? $data['writes'] : [], 'is_int'));
            $data['writes'] = array_slice([...$writes, $write], -self::WRITE_LEDGER);

            return $this->context->setNpcData($ownerId, $data) ? ['write' => $write, 'results' => $results] : null;
        });
    }

    /**
     * Describes an affinity in a few words for prompts and pages.
     */
    public static function describe(int $affinity): string
    {
        return match (true) {
            $affinity <= -60 => 'hostile',
            $affinity <= -25 => 'distrustful',
            $affinity <= -8 => 'wary',
            $affinity < 8 => 'neutral',
            $affinity < 25 => 'warm',
            $affinity < 60 => 'friendly',
            default => 'devoted',
        };
    }

    /**
     * Returns why a type change is refused, or null when it may apply.
     */
    private static function typePreservationReason(string $from, string $to): ?string
    {
        if (in_array($from, self::PROTECTED_TYPES, true) && in_array($to, self::PASSING_TYPES, true)) {
            return 'protected_type_preserved';
        }

        return null;
    }

    /**
     * @return array<string, array{name: string, affinity: int, type: string, updated_gamets: int, event_id: int}>
     */
    private static function validOpinions(mixed $stored): array
    {
        if (!is_array($stored)) {
            return [];
        }
        $valid = [];
        foreach ($stored as $token => $entry) {
            if (
                !is_string($token)
                || ($token !== 'player' && preg_match('/\Anpc:[1-9][0-9]*\z/', $token) !== 1)
                || !is_array($entry)
                || !is_string($entry['name'] ?? null)
                || !is_int($entry['affinity'] ?? null) || $entry['affinity'] < -100 || $entry['affinity'] > 100
                || !in_array($entry['type'] ?? null, self::TYPES, true)
            ) {
                continue;
            }
            $valid[$token] = [
                'name' => $entry['name'],
                'affinity' => $entry['affinity'],
                'type' => $entry['type'],
                'updated_gamets' => is_int($entry['updated_gamets'] ?? null) ? $entry['updated_gamets'] : 0,
                'event_id' => is_int($entry['event_id'] ?? null) ? $entry['event_id'] : 0,
            ];
        }

        return $valid;
    }
}
