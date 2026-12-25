<?php
declare(strict_types=1);

namespace MindPoisoning;

use Chim\Managers\PluginManager\Api\PluginContext;
use RuntimeException;

/**
 * The `reflection` service (version 2) for Private Conversation: the reflecting NPC's own opinions change from what it
 * said in a private reflection. It replaces the CHIM (Legacy) reflection APIs v1 (one line) and v2 (a full reply).
 *
 * submit() only checks the registration and claims it; the evaluate worker checks the lines against chim's stored
 * speech and makes the model call. The contract is SERVICES.md.
 */
final class ReflectionService
{
    public const VERSION = 2;
    public const MAX_LINES = 24;
    public const MAX_TEXT_CODEPOINTS = 2000;
    public const MAX_TEXT_BYTES = 8000;

    public function __construct(private readonly PluginContext $context)
    {
    }

    public function version(): int
    {
        return self::VERSION;
    }

    /**
     * @return array{version: int, max_lines: int, max_text_codepoints: int, max_text_bytes: int, max_subjects: int}
     */
    public function capability(): array
    {
        return [
            'version' => self::VERSION,
            'max_lines' => self::MAX_LINES,
            'max_text_codepoints' => self::MAX_TEXT_CODEPOINTS,
            'max_text_bytes' => self::MAX_TEXT_BYTES,
            'max_subjects' => 8,
        ];
    }

    /**
     * Claims one reflection for judgment. Never throws for bad input; a repeat returns the existing claim.
     *
     * @param array<string, mixed> $registration {playthrough_id, actor_id, lines: [{event_id, text_sha256}], ref?}
     * @return array{status: string, reason: string|null, reflection_id: string|null}
     */
    public function submit(array $registration): array
    {
        $lines = self::validLines($registration);
        if ($lines === null) {
            $tooMany = is_array($registration['lines'] ?? null) && count($registration['lines']) > self::MAX_LINES;

            return self::answer('invalid', $tooMany ? 'too_many_lines' : 'registration_invalid', null);
        }
        $playthroughId = $registration['playthrough_id'];
        $actorId = $registration['actor_id'];
        $final = $lines[count($lines) - 1];
        $id = "r:{$playthroughId}:{$actorId}:{$final['event_id']}";
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null || $playthrough['id'] !== $playthroughId) {
            return self::answer('invalid', 'scope_stale', null);
        }
        if ($this->context->setting('enabled') !== true) {
            return self::answer('skipped', 'plugin_paused', null);
        }
        $existing = $this->existingClaim($playthroughId, $actorId, $lines, $id);
        if ($existing !== null) {
            return $existing;
        }
        $actor = $this->context->core()->npcs()->get($actorId);
        if ($actor === null) {
            return self::answer('invalid', 'actor_unmatched', null);
        }

        $database = $this->context->database();
        $job = ['lines' => $lines];
        try {
            $database->transactional(function () use ($database, $playthroughId, $actorId, $final, $lines, $actor, $playthrough, $registration, $job): void {
                $inserted = $database->execute(
                    'INSERT INTO ' . $database->table('evaluations')
                        . ' (event_id, listener_id, playthrough_id, gamets, source_kind, speaker_id, speaker_name, listener_name, listener_role, ref, job)'
                        . " VALUES (?, ?, ?, ?, 'reflection', ?, ?, ?, 'reflecting', ?, CAST(? AS jsonb)) ON CONFLICT (event_id, listener_id) DO NOTHING",
                    [
                        $final['event_id'], $actorId, $playthroughId, $playthrough['gamets'], $actorId, $actor['name'], $actor['name'],
                        $registration['ref'] ?? null, json_encode($job, JSON_THROW_ON_ERROR),
                    ],
                );
                if ($inserted !== 1) {
                    throw new RuntimeException('line_already_registered');
                }
                foreach ($lines as $line) {
                    $claimed = $database->execute(
                        'INSERT INTO ' . $database->table('reflection_lines')
                            . ' (playthrough_id, actor_id, event_id, text_sha256, final_event_id, gamets) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING',
                        [$playthroughId, $actorId, $line['event_id'], $line['text_sha256'], $final['event_id'], $playthrough['gamets']],
                    );
                    if ($claimed !== 1) {
                        throw new RuntimeException('line_already_registered');
                    }
                }
            });
        } catch (RuntimeException $refused) {
            if ($refused->getMessage() !== 'line_already_registered') {
                throw $refused;
            }

            // An identical submit running at the same time may have claimed it first.
            return $this->existingClaim($playthroughId, $actorId, $lines, $id) ?? self::answer('invalid', 'line_already_registered', null);
        }
        $this->context->wakeWorker(EvaluateWorker::NAME);

        return self::answer('queued', null, $id);
    }

    /**
     * Returns how a claimed reflection ended, or status unknown.
     *
     * @return array{status: string, reason: string|null, ref: string|null, changes: list<array<string, mixed>>}
     */
    public function status(string $reflectionId): array
    {
        if (preg_match('/\Ar:(.{1,128}):([1-9][0-9]{0,9}):([1-9][0-9]{0,18})\z/', $reflectionId, $parts) !== 1) {
            return ['status' => 'unknown', 'reason' => 'reflection_id_invalid', 'ref' => null, 'changes' => []];
        }
        $row = $this->row($parts[1], (int) $parts[2], (int) $parts[3]);
        if ($row === null || $row['source_kind'] !== 'reflection') {
            return ['status' => 'unknown', 'reason' => null, 'ref' => null, 'changes' => []];
        }

        return [
            'status' => self::contractStatus((string) $row['status']),
            'reason' => $row['reason'],
            'ref' => $row['ref'],
            'changes' => self::changes((string) $row['judgments']),
        ];
    }

    /**
     * Returns the public projection of stored judgments: ids, names and numbers, never reasons or evidence.
     *
     * @return list<array<string, mixed>>
     */
    public static function changes(string $judgments): array
    {
        $changes = [];
        foreach (json_decode($judgments, true) ?: [] as $judgment) {
            if (!is_array($judgment)) {
                continue;
            }
            $changes[] = [
                'subject' => (string) ($judgment['subject'] ?? ''),
                'name' => (string) ($judgment['subject_name'] ?? ''),
                'delta' => (int) ($judgment['delta'] ?? 0),
                'before' => (int) ($judgment['before'] ?? 0),
                'after' => (int) ($judgment['after'] ?? 0),
                'type_from' => (string) ($judgment['type_from'] ?? 'neutral'),
                'type_to' => (string) ($judgment['type_to'] ?? 'neutral'),
            ];
        }

        return $changes;
    }

    /**
     * Maps a stored status to the contract's: a claim the worker has not finished (pending or running) is queued.
     */
    public static function contractStatus(string $stored): string
    {
        return in_array($stored, ['pending', 'running'], true) ? 'queued' : $stored;
    }

    /**
     * @return array{status: string, reason: string|null, reflection_id: string|null}
     */
    private static function answer(string $status, ?string $reason, ?string $id): array
    {
        return ['status' => $status, 'reason' => $reason, 'reflection_id' => $id];
    }

    /**
     * Returns the answer for a claim already stored on the final line: the same registration gets the existing claim,
     * anything else line_already_registered. Null when no claim is stored there.
     *
     * @param list<array{event_id: int, text_sha256: string}> $lines
     * @return array{status: string, reason: string|null, reflection_id: string|null}|null
     */
    private function existingClaim(string $playthroughId, int $actorId, array $lines, string $id): ?array
    {
        $final = $lines[count($lines) - 1]['event_id'];
        $existing = $this->row($playthroughId, $actorId, $final);
        if ($existing === null) {
            return null;
        }
        // The worker drops the job when it finishes, so the registered lines are read from reflection_lines.
        $database = $this->context->database();
        $stored = array_map(
            static fn (array $line): array => ['event_id' => (int) $line['event_id'], 'text_sha256' => (string) $line['text_sha256']],
            $database->fetchAll(
                'SELECT event_id, text_sha256 FROM ' . $database->table('reflection_lines')
                    . ' WHERE playthrough_id = ? AND actor_id = ? AND final_event_id = ? ORDER BY event_id',
                [$playthroughId, $actorId, $final],
            ),
        );

        return $existing['source_kind'] === 'reflection' && $stored === $lines
            ? self::answer(self::contractStatus((string) $existing['status']), $existing['reason'], $id)
            : self::answer('invalid', 'line_already_registered', null);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(string $playthroughId, int $actorId, int $finalEventId): ?array
    {
        $database = $this->context->database();

        return $database->fetchOne(
            'SELECT source_kind, status, reason, ref, judgments FROM ' . $database->table('evaluations')
                . ' WHERE event_id = ? AND listener_id = ? AND playthrough_id = ?',
            [$finalEventId, $actorId, $playthroughId],
        );
    }

    /**
     * Returns the registration's lines when its shape is exact, or null.
     *
     * @param array<string, mixed> $registration
     * @return list<array{event_id: int, text_sha256: string}>|null
     */
    private static function validLines(array $registration): ?array
    {
        $keys = array_keys($registration);
        sort($keys);
        if ($keys !== ['actor_id', 'lines', 'playthrough_id'] && $keys !== ['actor_id', 'lines', 'playthrough_id', 'ref']) {
            return null;
        }
        if (
            !is_string($registration['playthrough_id']) || preg_match('/\A[A-Za-z0-9-]{1,128}\z/', $registration['playthrough_id']) !== 1
            || !is_int($registration['actor_id']) || $registration['actor_id'] < 1
            || (isset($registration['ref']) && (!is_string($registration['ref']) || preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/', $registration['ref']) !== 1))
            || !is_array($registration['lines']) || !array_is_list($registration['lines'])
            || $registration['lines'] === [] || count($registration['lines']) > self::MAX_LINES
        ) {
            return null;
        }
        $lines = [];
        $previous = 0;
        foreach ($registration['lines'] as $line) {
            if (
                !is_array($line) || array_is_list($line) || count($line) !== 2
                || !is_int($line['event_id'] ?? null) || $line['event_id'] <= $previous
                || !is_string($line['text_sha256'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $line['text_sha256']) !== 1
            ) {
                return null;
            }
            $previous = $line['event_id'];
            $lines[] = ['event_id' => $line['event_id'], 'text_sha256' => $line['text_sha256']];
        }

        return $lines;
    }
}
