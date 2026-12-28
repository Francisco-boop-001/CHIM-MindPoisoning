<?php

declare(strict_types=1);

namespace DramaLlama\MindPoisoning4;

use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\DbManager\Dao\NpcSentimentDAO;
use Chim\Core\Entities\System\NpcProfileValues;
use Chim\Core\Entities\System\NpcSentiment;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\SentimentManager\SentimentClassifier;
use Chim\Managers\SentimentManager\SentimentEngine;
use Chim\Managers\SentimentManager\SentimentManager;
use Chim\Managers\SentimentManager\SentimentParameters;
use Chim\Managers\SentimentManager\SentimentRecalculation;
use Chim\Workers\Sentiments\SentimentWorker;
use InvalidArgumentException;
use Throwable;

/** Stores MP judgments in plugin schema and applies deltas onto CHIM 4 native sentiment snapshots. */
final class SentimentStore
{
    private const MAX_PROMPT_ITEMS = 8;
    private const MAX_OVERVIEW_ITEMS = 12;

    public function __construct(private readonly PluginContext $context)
    {
    }

    public function enabledFor(int $ownerId): bool
    {
        if ($ownerId < 1) {
            return false;
        }

        return SentimentManager::enabledFor(new ConfigManager(), $ownerId);
    }

    /**
     * Filters out targets already recorded in mp_judgments for this (playthrough, owner, sourceEventId).
     *
     * @param list<array<string, mixed>> $targets
     * @return list<array<string, mixed>>
     */
    public function filterPendingTargets(string $playthroughId, int $ownerId, int $sourceEventId, array $targets): array
    {
        if ($targets === []) {
            return [];
        }
        $rows = $this->context->database()->fetchAll(
            'SELECT target_kind, target_character_id FROM mp_judgments '
            . 'WHERE playthrough_id = ? AND owner_id = ? AND source_event_id = ?',
            [$playthroughId, $ownerId, $sourceEventId]
        );
        $done = [];
        foreach ($rows as $row) {
            $key = self::pairKey((string) $row['target_kind'], $row['target_character_id'] === null ? null : (int) $row['target_character_id']);
            $done[$key] = true;
        }

        return array_values(array_filter($targets, static function (array $target) use ($done): bool {
            $key = self::pairKey((string) $target['targetKind'], $target['targetCharacterId'] ?? null);
            return !isset($done[$key]);
        }));
    }

    /**
     * Reads faded native vector and label types for prompt context or judgment baseline.
     *
     * @return array{feelings: array<string, int>, labels: list<string>}
     */
    public function readBaseline(string $playthroughId, int $ownerId, string $targetKind, ?int $targetId, int $gamets): array
    {
        $parameters = SentimentParameters::forCharacter(new ConfigManager(), $ownerId);
        $snapshot = NpcSentimentDAO::latest($playthroughId, $ownerId, $targetKind === 'player' ? null : $targetId);
        if ($snapshot === null || !is_array($snapshot['state']['anchor'] ?? null)) {
            return ['feelings' => SentimentClassifier::zeroVector(), 'labels' => []];
        }
        $at = max($gamets, (int) $snapshot['cursor_gamets']);
        $vector = SentimentEngine::vectorAt($snapshot['state'], $at, $parameters);
        $labels = SentimentEngine::labelsAt($snapshot['state'], $at, 0, $parameters);

        return [
            'feelings' => $vector,
            'labels' => array_values(array_unique(array_column($labels, 'type'))),
        ];
    }

    /**
     * Records judgment rows and applies nonzero deltas to native snapshots under Core's owner lock.
     *
     * @param list<array{target_kind: string, target_character_id: int|null, mentioned: bool, delta: array<string, int>}> $judgments
     * @return array{status: string, applied: int, recorded: int, skipped: int}
     */
    public function recordAndApply(
        string $playthroughId,
        int $ownerId,
        int $sourceEventId,
        int $gamets,
        int $gametm,
        string $route,
        array $judgments,
    ): array {
        if ($judgments === []) {
            return ['status' => 'ok', 'applied' => 0, 'recorded' => 0, 'skipped' => 0];
        }
        if (!WorkerUnit::tryLock(SentimentWorker::NAME, $ownerId)) {
            return $this->deferJudgments($playthroughId, $ownerId, $sourceEventId, $gamets, $gametm, $route, $judgments);
        }

        try {
            $captured = Playthrough::captureTimelineSession();
            if (($captured['playthrough_id'] ?? null) !== $playthroughId) {
                return ['status' => 'stale_scope', 'applied' => 0, 'recorded' => 0, 'skipped' => count($judgments)];
            }

            $outcome = Playthrough::withCurrentWorkerCapture($captured, function () use (
                $playthroughId, $ownerId, $sourceEventId, $gamets, $gametm, $route, $judgments
            ): array {
                $exists = $this->context->database()->fetchOne(
                    'SELECT 1 FROM core_context_event WHERE id = ? AND playthrough_id = ?',
                    [$sourceEventId, $playthroughId]
                );
                if ($exists === null) {
                    return ['status' => 'source_missing', 'applied' => 0, 'recorded' => 0, 'skipped' => count($judgments)];
                }

                $config = new ConfigManager();
                $parameters = SentimentParameters::forCharacter($config, $ownerId);
                $appliedCount = 0;
                $recordedCount = 0;
                $skippedCount = 0;

                foreach ($judgments as $judgment) {
                    $targetKind = (string) $judgment['target_kind'];
                    $targetId = $targetKind === 'player' ? null : (int) $judgment['target_character_id'];
                    $mentioned = (bool) $judgment['mentioned'];
                    $rawDelta = $judgment['delta'];

                    $already = $this->context->database()->fetchOne(
                        'SELECT id FROM mp_judgments '
                        . 'WHERE playthrough_id = ? AND owner_id = ? AND source_event_id = ? '
                        . 'AND target_kind = ? AND COALESCE(target_character_id, 0) = ?',
                        [$playthroughId, $ownerId, $sourceEventId, $targetKind, $targetId ?? 0]
                    );
                    if ($already !== null) {
                        $skippedCount++;
                        continue;
                    }

                    $latest = NpcSentimentDAO::latest($playthroughId, $ownerId, $targetId);
                    $state = $this->baseState($config, $playthroughId, $latest);
                    $atGamets = max($gamets, (int) ($latest['cursor_gamets'] ?? 0));
                    $before = SentimentEngine::vectorAt($state, $atGamets, $parameters);
                    $appliedResult = self::applyDelta($before, $rawDelta);
                    $effectiveDelta = $appliedResult['effective'];
                    $shouldApply = $mentioned && $effectiveDelta !== [];

                    $inserted = $this->context->database()->fetchOne(
                        'INSERT INTO mp_judgments '
                        . '(playthrough_id, owner_id, source_event_id, source_gamets, source_gametm, route, '
                        . 'target_kind, target_character_id, mentioned, applied, delta) '
                        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb)) RETURNING id',
                        [
                            $playthroughId,
                            $ownerId,
                            $sourceEventId,
                            $gamets,
                            $gametm,
                            $route,
                            $targetKind,
                            $targetId,
                            $mentioned ? 'true' : 'false',
                            $shouldApply ? 'true' : 'false',
                            json_encode($shouldApply ? (object) $effectiveDelta : new \stdClass(), JSON_THROW_ON_ERROR),
                        ]
                    );
                    $judgmentId = (int) ($inserted['id'] ?? 0);
                    $recordedCount++;

                    if (!$shouldApply) {
                        continue;
                    }

                    $mpIds = self::appliedIdsOf($state);
                    $mpIds[] = $judgmentId;
                    $mpIds = self::normalizeIds($mpIds);
                    $mpDeltas = self::appliedDeltasOf($state);
                    $mpDeltas[$judgmentId] = $effectiveDelta;
                    $state['anchor'] = ['vector' => $appliedResult['after'], 'gamets' => $atGamets];
                    $state['interactions'] = (int) ($state['interactions'] ?? 0) + 1;
                    $state['mp_applied_ids'] = $mpIds;
                    $state['mp_applied_deltas'] = self::pruneDeltasToIds($mpDeltas, $mpIds);
                    // Preserve $state['cursor'] for both Player and NPC targets so Core and BSB never skip unsettled events.

                    NpcSentiment::append([
                        'playthrough_id' => $playthroughId,
                        'source_character_id' => $ownerId,
                        'target_character_id' => $targetId,
                        'cursor_gamets' => $atGamets,
                        'cursor_gametm' => $gametm,
                        'cursor_event_id' => $sourceEventId,
                        'cursor_diary_id' => $latest['cursor_diary_id'] ?? null,
                        'state' => $state,
                        'vector' => SentimentEngine::vectorAt($state, $atGamets, $parameters),
                        'labels' => SentimentEngine::labelsAt($state, $atGamets, $gametm, $parameters),
                        'evaluations' => (int) $state['interactions'],
                    ]);
                    $appliedCount++;
                }

                return [
                    'status' => 'ok',
                    'applied' => $appliedCount,
                    'recorded' => $recordedCount,
                    'skipped' => $skippedCount,
                ];
            });

            if (($outcome['outcome'] ?? null) !== 'accepted') {
                return ['status' => 'stale_scope', 'applied' => 0, 'recorded' => 0, 'skipped' => count($judgments)];
            }

            return $outcome['result'];
        } finally {
            WorkerUnit::unlock(SentimentWorker::NAME, $ownerId);
        }
    }

    /** @return list<int> */
    public function pendingReconcileOwners(string $playthroughId): array
    {
        $owners = [];
        $rows = $this->context->database()->fetchAll(
            'SELECT DISTINCT owner_id FROM mp_judgments WHERE playthrough_id = ?',
            [$playthroughId]
        );
        foreach ($rows as $row) {
            $owners[(int) $row['owner_id']] = true;
        }
        foreach (NpcSentiment::sourcesTowardPlayer($playthroughId) as $sourceId) {
            $owners[(int) $sourceId] = true;
        }
        $snapshotOwners = $this->context->database()->fetchAll(
            "SELECT DISTINCT source_character_id FROM core_npc_sentiment_snapshot "
            . "WHERE playthrough_id = ? AND jsonb_exists(state, 'mp_applied_ids')",
            [$playthroughId]
        );
        foreach ($snapshotOwners as $row) {
            $owners[(int) $row['source_character_id']] = true;
        }

        $pending = [];
        foreach (array_keys($owners) as $ownerId) {
            if ($ownerId > 0 && $this->ownerNeedsReconcile($playthroughId, $ownerId)) {
                $pending[] = $ownerId;
            }
        }
        sort($pending, SORT_NUMERIC);

        return $pending;
    }

    public function reconcileOwner(string $playthroughId, int $ownerId): bool
    {
        if (!WorkerUnit::tryLock(SentimentWorker::NAME, $ownerId)) {
            return false;
        }

        try {
            $captured = Playthrough::captureTimelineSession();
            if (($captured['playthrough_id'] ?? null) !== $playthroughId) {
                return false;
            }

            $outcome = Playthrough::withCurrentWorkerCapture($captured, function () use ($playthroughId, $ownerId): bool {
                $changed = false;

                // Prune any mp_judgments whose source event no longer exists.
                $this->context->database()->execute(
                    'DELETE FROM mp_judgments j WHERE j.playthrough_id = ? AND j.owner_id = ? '
                    . 'AND NOT EXISTS (SELECT 1 FROM core_context_event e WHERE e.id = j.source_event_id AND e.playthrough_id = j.playthrough_id)',
                    [$playthroughId, $ownerId]
                );

                $config = new ConfigManager();
                $parameters = SentimentParameters::forCharacter($config, $ownerId);

                if ($this->reconcileNpcPairs($playthroughId, $ownerId, $config, $parameters)) {
                    $changed = true;
                }
                if ($this->reconcilePlayerPair($playthroughId, $ownerId, $config, $parameters)) {
                    $changed = true;
                }

                return $changed;
            });

            return ($outcome['outcome'] ?? null) === 'accepted' && ($outcome['result'] ?? false) === true;
        } finally {
            WorkerUnit::unlock(SentimentWorker::NAME, $ownerId);
        }
    }

    public function onSaveLoaded(SaveEvent $save): void
    {
        $this->context->database()->execute(
            'DELETE FROM mp_judgments j WHERE j.playthrough_id = ? '
            . 'AND (j.source_gamets > ? OR NOT EXISTS ('
            . 'SELECT 1 FROM core_context_event e WHERE e.id = j.source_event_id AND e.playthrough_id = j.playthrough_id'
            . '))',
            [$save->playthroughId, $save->gamets]
        );
    }

    public function onPlaythroughDeleted(PlaythroughDeletedEvent $event): void
    {
        $this->context->database()->execute(
            'DELETE FROM mp_judgments WHERE playthrough_id = ?',
            [$event->playthroughId]
        );
    }

    /**
     * Formats NPC -> NPC opinions for the owner's prompt without duplicating Core's Player block.
     *
     * @return list<string>
     */
    public function npcPromptLines(string $playthroughId, int $ownerId, int $gamets): array
    {
        if (!$this->enabledFor($ownerId)) {
            return [];
        }
        $parameters = SentimentParameters::forCharacter(new ConfigManager(), $ownerId);
        $rows = NpcSentiment::latestTowardNpcs($playthroughId, $ownerId);
        $lines = [];
        foreach ($rows as $row) {
            if (!is_array($row['state']['anchor'] ?? null)) {
                continue;
            }
            $at = max($gamets, (int) $row['cursor_gamets']);
            $vector = SentimentEngine::vectorAt($row['state'], $at, $parameters);
            arsort($vector);
            $top = [];
            foreach ($vector as $dimension => $value) {
                if ($value >= 1 && count($top) < 3) {
                    $top[] = strtolower($dimension) . ' ' . $value . '/100';
                }
            }
            if ($top === []) {
                continue;
            }
            $name = is_string($row['target_name'] ?? null) && trim($row['target_name']) !== ''
                ? trim($row['target_name'])
                : 'NPC #' . (int) $row['target_character_id'];
            $lines[] = sprintf('Toward %s: %s.', $name, implode(', ', $top));
            if (count($lines) >= self::MAX_PROMPT_ITEMS) {
                break;
            }
        }

        return $lines;
    }

    /** @return array{version: 1, title: string, summary: string, items: list<array<string, mixed>>} */
    public function ownerOverview(string $playthroughId, int $ownerId, int $gamets): array
    {
        $parameters = SentimentParameters::forCharacter(new ConfigManager(), $ownerId);
        $items = [];
        $player = SentimentManager::currentTowardPlayer($playthroughId, $ownerId, $gamets, $parameters);
        if ($player !== null) {
            $items[] = [
                'title' => 'Player',
                'detail' => self::formatDetail($player['vector'], array_column($player['labels'], 'type')),
                'gamets' => (int) $player['updated_gamets'],
            ];
        }
        foreach (NpcSentiment::latestTowardNpcs($playthroughId, $ownerId) as $row) {
            if (count($items) >= self::MAX_OVERVIEW_ITEMS) {
                break;
            }
            if (!is_array($row['state']['anchor'] ?? null)) {
                continue;
            }
            $at = max($gamets, (int) $row['cursor_gamets']);
            $vector = SentimentEngine::vectorAt($row['state'], $at, $parameters);
            $labels = SentimentEngine::labelsAt($row['state'], $at, 0, $parameters);
            $items[] = [
                'title' => mb_substr((string) ($row['target_name'] ?? ('NPC #' . (int) $row['target_character_id'])), 0, 80, 'UTF-8'),
                'detail' => self::formatDetail($vector, array_column($labels, 'type')),
                'characterId' => (int) $row['target_character_id'],
                'gamets' => (int) $row['cursor_gamets'],
            ];
        }

        return [
            'version' => 1,
            'title' => 'Mind Poisoning',
            'summary' => $items === [] ? 'No native opinions recorded yet.' : count($items) . ' native opinion view(s) available.',
            'items' => $items,
        ];
    }

    /**
     * Pure helper identifying snapshots that carry non-MP evaluations (e.g. bgl-sentiments-bridge).
     *
     * Note: SentimentEngine::initialState() sets cursor.diary.id = 0 when no diary has been scanned,
     * so only a positive diary ID counts as diary history.
     *
     * @param array<string, mixed> $state
     */
    public static function hasNonMpHistory(array $state): bool
    {
        if (($state['bsb_evaluated'] ?? false) === true) {
            return true;
        }
        if ((int) ($state['interactions'] ?? 0) > count(self::appliedIdsOf($state))) {
            return true;
        }

        return (int) ($state['cursor']['diary']['id'] ?? 0) > 0;
    }

    /**
     * Pure helper applying signed deltas clamped to [0, 100].
     *
     * @param array<string, int> $vector
     * @param array<string, int> $delta
     * @return array{after: array<string, int>, effective: array<string, int>}
     */
    public static function applyDelta(array $vector, array $delta): array
    {
        $after = $vector;
        $effective = [];
        foreach ($delta as $dimension => $change) {
            if (!array_key_exists($dimension, $after) || $change === 0) {
                continue;
            }
            $next = max(0, min(100, $after[$dimension] + $change));
            if ($next !== $after[$dimension]) {
                $effective[$dimension] = $next - $after[$dimension];
                $after[$dimension] = $next;
            }
        }
        ksort($effective, SORT_STRING);

        return ['after' => $after, 'effective' => $effective];
    }

    /**
     * Persists evaluated judgments while Core holds the owner's sentiments lock so paid LLM work is never lost.
     *
     * @param list<array{target_kind: string, target_character_id: int|null, mentioned: bool, delta: array<string, int>}> $judgments
     * @return array{status: string, applied: int, recorded: int, skipped: int}
     */
    private function deferJudgments(
        string $playthroughId,
        int $ownerId,
        int $sourceEventId,
        int $gamets,
        int $gametm,
        string $route,
        array $judgments,
    ): array {
        $result = $this->context->database()->transactional(function () use (
            $playthroughId, $ownerId, $sourceEventId, $gamets, $gametm, $route, $judgments
        ): array {
            $exists = $this->context->database()->fetchOne(
                'SELECT 1 FROM core_context_event WHERE id = ? AND playthrough_id = ?',
                [$sourceEventId, $playthroughId]
            );
            if ($exists === null) {
                return ['status' => 'source_missing', 'applied' => 0, 'recorded' => 0, 'skipped' => count($judgments), 'wake' => false];
            }

            $recorded = 0;
            $skipped = 0;
            $wake = false;
            foreach ($judgments as $judgment) {
                $targetKind = (string) $judgment['target_kind'];
                $targetId = $targetKind === 'player' ? null : (int) $judgment['target_character_id'];
                $mentioned = (bool) $judgment['mentioned'];
                $rawDelta = [];
                foreach ($judgment['delta'] as $dim => $change) {
                    if (is_string($dim) && is_int($change) && $change !== 0) {
                        $rawDelta[$dim] = $change;
                    }
                }
                ksort($rawDelta, SORT_STRING);

                $already = $this->context->database()->fetchOne(
                    'SELECT id FROM mp_judgments '
                    . 'WHERE playthrough_id = ? AND owner_id = ? AND source_event_id = ? '
                    . 'AND target_kind = ? AND COALESCE(target_character_id, 0) = ?',
                    [$playthroughId, $ownerId, $sourceEventId, $targetKind, $targetId ?? 0]
                );
                if ($already !== null) {
                    $skipped++;
                    continue;
                }

                $pendingApply = $mentioned && $rawDelta !== [];
                $this->context->database()->execute(
                    'INSERT INTO mp_judgments '
                    . '(playthrough_id, owner_id, source_event_id, source_gamets, source_gametm, route, '
                    . 'target_kind, target_character_id, mentioned, applied, delta) '
                    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb))',
                    [
                        $playthroughId,
                        $ownerId,
                        $sourceEventId,
                        $gamets,
                        $gametm,
                        $route,
                        $targetKind,
                        $targetId,
                        $mentioned ? 'true' : 'false',
                        $pendingApply ? 'true' : 'false',
                        json_encode($pendingApply ? (object) $rawDelta : new \stdClass(), JSON_THROW_ON_ERROR),
                    ]
                );
                $recorded++;
                if ($pendingApply) {
                    $wake = true;
                }
            }

            return ['status' => 'deferred', 'applied' => 0, 'recorded' => $recorded, 'skipped' => $skipped, 'wake' => $wake];
        });

        if ($result['wake']) {
            try {
                $this->context->wakeWorker(NativeReconcileWorker::NAME);
            } catch (Throwable) {
                // Worker interval will pick up pending rows even if wake fails.
            }
        }
        unset($result['wake']);

        return $result;
    }

    private function markJudgmentNoop(int $judgmentId): void
    {
        $this->context->database()->execute(
            "UPDATE mp_judgments SET applied = FALSE, delta = '{}'::jsonb WHERE id = ?",
            [$judgmentId]
        );
    }

    private function ownerNeedsReconcile(string $playthroughId, int $ownerId): bool
    {
        $orphan = $this->context->database()->fetchOne(
            'SELECT 1 FROM mp_judgments j WHERE j.playthrough_id = ? AND j.owner_id = ? '
            . 'AND NOT EXISTS (SELECT 1 FROM core_context_event e WHERE e.id = j.source_event_id AND e.playthrough_id = j.playthrough_id) LIMIT 1',
            [$playthroughId, $ownerId]
        );
        if ($orphan !== null) {
            return true;
        }

        $surviving = $this->survivingAppliedByPair($playthroughId, $ownerId);

        // Check NPC pairs.
        $npcRows = NpcSentiment::latestTowardNpcs($playthroughId, $ownerId);
        $seenTargets = [];
        foreach ($npcRows as $row) {
            $targetId = (int) $row['target_character_id'];
            $seenTargets[$targetId] = true;
            $expectedIds = self::normalizeIds(array_column($surviving['npc:' . $targetId] ?? [], 'id'));
            $actualIds = self::appliedIdsOf($row['state']);
            if ($actualIds !== $expectedIds) {
                return true;
            }
        }
        foreach (array_keys($surviving) as $key) {
            if (str_starts_with($key, 'npc:')) {
                $targetId = (int) substr($key, 4);
                if (!isset($seenTargets[$targetId])) {
                    return true;
                }
            }
        }

        // Check Player pair.
        $expectedPlayerIds = self::normalizeIds(array_column($surviving['player'] ?? [], 'id'));
        $latestPlayer = NpcSentiment::latestTowardPlayer($playthroughId, $ownerId);
        $actualPlayerIds = $latestPlayer === null ? [] : self::appliedIdsOf($latestPlayer['state']);
        if ($actualPlayerIds !== $expectedPlayerIds) {
            // Skip while Core recalculation is already running.
            if (SentimentRecalculation::status($playthroughId, $ownerId) !== null) {
                return false;
            }
            return true;
        }

        return false;
    }

    private function reconcileNpcPairs(string $playthroughId, int $ownerId, ConfigManager $config, SentimentParameters $parameters): bool
    {
        $surviving = $this->survivingAppliedByPair($playthroughId, $ownerId);
        $existingByTarget = [];
        foreach (NpcSentiment::latestTowardNpcs($playthroughId, $ownerId) as $row) {
            $existingByTarget[(int) $row['target_character_id']] = $row;
        }

        $targets = array_keys($existingByTarget);
        foreach (array_keys($surviving) as $key) {
            if (str_starts_with($key, 'npc:')) {
                $targets[] = (int) substr($key, 4);
            }
        }
        $targets = array_values(array_unique($targets));
        sort($targets, SORT_NUMERIC);

        $seedTargets = $this->validatedSeedTargets($ownerId);
        $changed = false;

        foreach ($targets as $targetId) {
            $rows = $surviving['npc:' . $targetId] ?? [];
            $expectedIds = self::normalizeIds(array_column($rows, 'id'));
            $existing = $existingByTarget[$targetId] ?? null;
            $actualIds = $existing === null ? [] : self::appliedIdsOf($existing['state']);
            if ($existing !== null && $actualIds === $expectedIds) {
                continue;
            }

            // Mixed/external snapshot (e.g. bgl-sentiments-bridge): never replace or delete.
            if ($existing !== null && self::hasNonMpHistory($existing['state'])) {
                if ($this->reconcileMixedNpcPair($playthroughId, $ownerId, $targetId, $existing, $rows, $actualIds, $expectedIds, $parameters)) {
                    $changed = true;
                }
                continue;
            }

            $seed = $seedTargets[$targetId] ?? null;
            if ($rows === [] && $seed === null) {
                if ($existing !== null) {
                    NpcSentimentDAO::deleteTowardNpc($playthroughId, $ownerId, $targetId);
                    $changed = true;
                }
                continue;
            }

            $state = null;
            $lastCursor = null;
            if ($seed !== null) {
                $earliest = ContextEventDAO::findEarliestEvent($playthroughId);
                if ($earliest !== null) {
                    $vector = [];
                    foreach (SentimentClassifier::DIMENSIONS as $dim) {
                        $vector[$dim] = (int) $seed['target']['vector'][$dim];
                    }
                    $state = SentimentEngine::initialState($earliest);
                    $state['anchor'] = ['vector' => $vector, 'gamets' => (int) $earliest['gamets']];
                    $state['evidence'] = array_values($seed['target']['evidence']);
                    $state['seed'] = [
                        'name' => $seed['name'],
                        'relation' => is_string($seed['target']['relation'] ?? null) ? $seed['target']['relation'] : null,
                        'digest' => hash('sha256', json_encode($seed['target'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                    ];
                    $lastCursor = ['id' => (int) $earliest['id'], 'gamets' => (int) $earliest['gamets'], 'gametm' => (int) $earliest['gametm']];
                }
            }

            $mpIds = [];
            $mpDeltas = [];
            $appliedAny = false;
            foreach ($rows as $row) {
                if ($state === null) {
                    $state = SentimentEngine::initialState(SentimentManager::backfillStart($config, $playthroughId));
                }
                $atGamets = max($row['source_gamets'], (int) ($state['anchor']['gamets'] ?? 0));
                $before = SentimentEngine::vectorAt($state, $atGamets, $parameters);
                $applied = self::applyDelta($before, $row['delta']);
                if ($applied['effective'] === []) {
                    $this->markJudgmentNoop($row['id']);
                    continue;
                }
                $state['anchor'] = ['vector' => $applied['after'], 'gamets' => $atGamets];
                $state['interactions'] = (int) ($state['interactions'] ?? 0) + 1;
                $mpIds[] = $row['id'];
                $mpDeltas[$row['id']] = $applied['effective'];
                $appliedAny = true;
                $lastCursor = ['id' => $row['source_event_id'], 'gamets' => $atGamets, 'gametm' => $row['source_gametm']];
            }
            if (!$appliedAny && $seed === null) {
                if ($existing !== null) {
                    NpcSentimentDAO::deleteTowardNpc($playthroughId, $ownerId, $targetId);
                    $changed = true;
                }
                continue;
            }
            if ($state === null || $lastCursor === null) {
                continue;
            }
            $mpIds = self::normalizeIds($mpIds);
            if ($mpIds !== []) {
                $state['mp_applied_ids'] = $mpIds;
                $state['mp_applied_deltas'] = self::pruneDeltasToIds($mpDeltas, $mpIds);
            }

            NpcSentiment::replace([
                'playthrough_id' => $playthroughId,
                'source_character_id' => $ownerId,
                'target_character_id' => $targetId,
                'cursor_gamets' => $lastCursor['gamets'],
                'cursor_gametm' => $lastCursor['gametm'],
                'cursor_event_id' => $lastCursor['id'],
                'cursor_diary_id' => null,
                'state' => $state,
                'vector' => SentimentEngine::vectorAt($state, $lastCursor['gamets'], $parameters),
                'labels' => SentimentEngine::labelsAt($state, $lastCursor['gamets'], $lastCursor['gametm'], $parameters),
                'evaluations' => (int) $state['interactions'],
            ]);
            $changed = true;
        }

        return $changed;
    }

    /**
     * Reconciles a mixed/external NPC snapshot incrementally without deleting or resetting non-MP history.
     *
     * @param array<string, mixed> $existing
     * @param list<array{id: int, source_event_id: int, source_gamets: int, source_gametm: int, delta: array<string, int>}> $rows
     * @param list<int> $actualIds
     * @param list<int> $expectedIds
     */
    private function reconcileMixedNpcPair(
        string $playthroughId,
        int $ownerId,
        int $targetId,
        array $existing,
        array $rows,
        array $actualIds,
        array $expectedIds,
        SentimentParameters $parameters,
    ): bool {
        $prunedIds = array_values(array_diff($actualIds, $expectedIds));
        $missingRows = array_values(array_filter(
            $rows,
            static fn (array $r): bool => !in_array($r['id'], $actualIds, true)
        ));

        $state = $existing['state'];
        $mpIds = $actualIds;
        $mpDeltas = self::appliedDeltasOf($state);
        $cursorGamets = (int) $existing['cursor_gamets'];
        $cursorGametm = (int) $existing['cursor_gametm'];
        $cursorEventId = $existing['cursor_event_id'] ?? null;
        $cursorDiaryId = $existing['cursor_diary_id'] ?? null;

        if ($prunedIds !== []) {
            $prunedSet = array_fill_keys($prunedIds, true);
            $mpIds = array_values(array_filter($mpIds, static fn (int $id): bool => !isset($prunedSet[$id])));
            $negDelta = [];
            foreach ($prunedIds as $pid) {
                foreach ($mpDeltas[$pid] ?? [] as $dim => $val) {
                    $negDelta[$dim] = ($negDelta[$dim] ?? 0) - $val;
                }
                unset($mpDeltas[$pid]);
            }
            if ($negDelta !== [] && is_array($state['anchor'] ?? null)) {
                $atPrune = max($cursorGamets, (int) ($state['anchor']['gamets'] ?? 0));
                $current = SentimentEngine::vectorAt($state, $atPrune, $parameters);
                $reverted = self::applyDelta($current, $negDelta);
                $state['anchor'] = ['vector' => $reverted['after'], 'gamets' => $atPrune];
            }
            $state['interactions'] = max(0, (int) ($state['interactions'] ?? 0) - count($prunedIds));
        }

        $appliedAny = false;
        foreach ($missingRows as $row) {
            $atGamets = max($row['source_gamets'], (int) ($state['anchor']['gamets'] ?? 0), $cursorGamets);
            $before = SentimentEngine::vectorAt($state, $atGamets, $parameters);
            $applied = self::applyDelta($before, $row['delta']);
            if ($applied['effective'] === []) {
                $this->markJudgmentNoop($row['id']);
                continue;
            }
            $state['anchor'] = ['vector' => $applied['after'], 'gamets' => $atGamets];
            $state['interactions'] = (int) ($state['interactions'] ?? 0) + 1;
            $mpIds[] = $row['id'];
            $mpDeltas[$row['id']] = $applied['effective'];
            $appliedAny = true;
            $cursorEventId = $row['source_event_id'];
            $cursorGamets = $atGamets;
            $cursorGametm = $row['source_gametm'];
        }

        if ($prunedIds === [] && !$appliedAny) {
            return false;
        }

        $mpIds = self::normalizeIds($mpIds);
        if ($mpIds === []) {
            unset($state['mp_applied_ids'], $state['mp_applied_deltas']);
        } else {
            $state['mp_applied_ids'] = $mpIds;
            $state['mp_applied_deltas'] = self::pruneDeltasToIds($mpDeltas, $mpIds);
        }

        NpcSentiment::append([
            'playthrough_id' => $playthroughId,
            'source_character_id' => $ownerId,
            'target_character_id' => $targetId,
            'cursor_gamets' => $cursorGamets,
            'cursor_gametm' => $cursorGametm,
            'cursor_event_id' => $cursorEventId,
            'cursor_diary_id' => $cursorDiaryId,
            'state' => $state,
            'vector' => SentimentEngine::vectorAt($state, $cursorGamets, $parameters),
            'labels' => SentimentEngine::labelsAt($state, $cursorGamets, $cursorGametm, $parameters),
            'evaluations' => (int) $state['interactions'],
        ]);

        return true;
    }

    private function reconcilePlayerPair(string $playthroughId, int $ownerId, ConfigManager $config, SentimentParameters $parameters): bool
    {
        if (SentimentRecalculation::status($playthroughId, $ownerId) !== null) {
            return false;
        }
        $rows = $this->survivingAppliedByPair($playthroughId, $ownerId)['player'] ?? [];
        $expectedIds = self::normalizeIds(array_column($rows, 'id'));
        $latest = NpcSentiment::latestTowardPlayer($playthroughId, $ownerId);
        $actualIds = $latest === null ? [] : self::appliedIdsOf($latest['state']);
        if ($actualIds === $expectedIds) {
            return false;
        }

        $prunedIds = array_values(array_diff($actualIds, $expectedIds));
        if ($prunedIds !== []) {
            $state = $latest['state'] ?? [];
            $isPureMp = empty($state['evidence'])
                && empty($state['combat_offsets'])
                && (int) ($state['interactions'] ?? 0) === count($actualIds);

            if ($isPureMp && $rows !== []) {
                $rebuilt = SentimentEngine::initialState(SentimentManager::backfillStart($config, $playthroughId));
                $lastCursor = null;
                $mpIds = [];
                $mpDeltas = [];
                foreach ($rows as $row) {
                    $atGamets = max($row['source_gamets'], (int) ($rebuilt['anchor']['gamets'] ?? 0));
                    $before = SentimentEngine::vectorAt($rebuilt, $atGamets, $parameters);
                    $applied = self::applyDelta($before, $row['delta']);
                    if ($applied['effective'] === []) {
                        $this->markJudgmentNoop($row['id']);
                        continue;
                    }
                    $rebuilt['anchor'] = ['vector' => $applied['after'], 'gamets' => $atGamets];
                    $rebuilt['interactions'] = (int) ($rebuilt['interactions'] ?? 0) + 1;
                    $mpIds[] = $row['id'];
                    $mpDeltas[$row['id']] = $applied['effective'];
                    $lastCursor = ['id' => $row['source_event_id'], 'gamets' => $atGamets, 'gametm' => $row['source_gametm']];
                }
                if ($lastCursor !== null) {
                    $mpIds = self::normalizeIds($mpIds);
                    $rebuilt['mp_applied_ids'] = $mpIds;
                    $rebuilt['mp_applied_deltas'] = self::pruneDeltasToIds($mpDeltas, $mpIds);
                    NpcSentiment::replace([
                        'playthrough_id' => $playthroughId,
                        'source_character_id' => $ownerId,
                        'target_character_id' => null,
                        'cursor_gamets' => $lastCursor['gamets'],
                        'cursor_gametm' => $lastCursor['gametm'],
                        'cursor_event_id' => $lastCursor['id'],
                        'cursor_diary_id' => null,
                        'state' => $rebuilt,
                        'vector' => SentimentEngine::vectorAt($rebuilt, $lastCursor['gamets'], $parameters),
                        'labels' => SentimentEngine::labelsAt($rebuilt, $lastCursor['gamets'], $lastCursor['gametm'], $parameters),
                        'evaluations' => (int) $rebuilt['interactions'],
                    ]);
                    return true;
                }
            }

            // Mixed Core+MP history or zero surviving MP rows: let Core cleanly recalculate surviving history.
            SentimentRecalculation::queue($playthroughId, $ownerId);
            return true;
        }

        // Surviving MP judgments are missing from the latest Player snapshot (e.g., after Core recalculation).
        $missing = array_values(array_filter(
            $rows,
            static fn (array $row): bool => !in_array($row['id'], $actualIds, true)
        ));
        if ($missing === []) {
            return false;
        }
        $state = $latest !== null
            ? $latest['state']
            : SentimentEngine::initialState(SentimentManager::backfillStart($config, $playthroughId));
        $mpIds = $actualIds;
        $mpDeltas = self::appliedDeltasOf($state);
        $lastCursor = null;
        $appliedAny = false;
        foreach ($missing as $row) {
            $atGamets = max($row['source_gamets'], (int) ($state['anchor']['gamets'] ?? 0), (int) ($latest['cursor_gamets'] ?? 0));
            $before = SentimentEngine::vectorAt($state, $atGamets, $parameters);
            $applied = self::applyDelta($before, $row['delta']);
            if ($applied['effective'] === []) {
                $this->markJudgmentNoop($row['id']);
                continue;
            }
            $state['anchor'] = ['vector' => $applied['after'], 'gamets' => $atGamets];
            $state['interactions'] = (int) ($state['interactions'] ?? 0) + 1;
            $mpIds[] = $row['id'];
            $mpDeltas[$row['id']] = $applied['effective'];
            $appliedAny = true;
            $lastCursor = ['id' => $row['source_event_id'], 'gamets' => $atGamets, 'gametm' => $row['source_gametm']];
        }
        if (!$appliedAny || $lastCursor === null) {
            return false;
        }
        $mpIds = self::normalizeIds($mpIds);
        $state['mp_applied_ids'] = $mpIds;
        $state['mp_applied_deltas'] = self::pruneDeltasToIds($mpDeltas, $mpIds);
        NpcSentiment::append([
            'playthrough_id' => $playthroughId,
            'source_character_id' => $ownerId,
            'target_character_id' => null,
            'cursor_gamets' => $lastCursor['gamets'],
            'cursor_gametm' => $lastCursor['gametm'],
            'cursor_event_id' => $lastCursor['id'],
            'cursor_diary_id' => $latest['cursor_diary_id'] ?? null,
            'state' => $state,
            'vector' => SentimentEngine::vectorAt($state, $lastCursor['gamets'], $parameters),
            'labels' => SentimentEngine::labelsAt($state, $lastCursor['gamets'], $lastCursor['gametm'], $parameters),
            'evaluations' => (int) $state['interactions'],
        ]);

        return true;
    }

    /** @return array<string, list<array{id: int, source_event_id: int, source_gamets: int, source_gametm: int, delta: array<string, int>}>> */
    private function survivingAppliedByPair(string $playthroughId, int $ownerId): array
    {
        $rows = $this->context->database()->fetchAll(
            'SELECT j.id, j.source_event_id, j.source_gamets, j.source_gametm, j.target_kind, '
            . 'j.target_character_id, j.delta::text AS delta_raw '
            . 'FROM mp_judgments j '
            . 'WHERE j.playthrough_id = ? AND j.owner_id = ? AND j.applied = TRUE '
            . 'AND EXISTS (SELECT 1 FROM core_context_event e WHERE e.id = j.source_event_id AND e.playthrough_id = j.playthrough_id) '
            . 'ORDER BY j.source_gamets ASC, j.source_gametm ASC, j.source_event_id ASC, j.id ASC',
            [$playthroughId, $ownerId]
        );
        $grouped = [];
        foreach ($rows as $row) {
            $delta = json_decode((string) $row['delta_raw'], true);
            if (!is_array($delta)) {
                continue;
            }
            $normalizedDelta = [];
            foreach ($delta as $dim => $val) {
                if (is_string($dim) && is_int($val) && $val !== 0) {
                    $normalizedDelta[$dim] = $val;
                }
            }
            if ($normalizedDelta === []) {
                continue;
            }
            $key = self::pairKey((string) $row['target_kind'], $row['target_character_id'] === null ? null : (int) $row['target_character_id']);
            $grouped[$key][] = [
                'id' => (int) $row['id'],
                'source_event_id' => (int) $row['source_event_id'],
                'source_gamets' => (int) $row['source_gamets'],
                'source_gametm' => (int) $row['source_gametm'],
                'delta' => $normalizedDelta,
            ];
        }

        return $grouped;
    }

    /** @return array<int, array{name: string, target: array<string, mixed>}> */
    private function validatedSeedTargets(int $ownerId): array
    {
        try {
            $seed = NpcProfileValues::validateSentimentSeed(NpcSentimentDAO::findSeed($ownerId)['seed'] ?? null);
        } catch (InvalidArgumentException) {
            return [];
        }
        $targets = $seed['targets'] ?? [];
        if ($targets === []) {
            return [];
        }
        $ids = NpcSentimentDAO::findCharactersNamed(array_map('strval', array_keys($targets)));
        $resolved = [];
        foreach ($targets as $name => $target) {
            $matches = $ids[mb_strtolower((string) $name)] ?? [];
            if (count($matches) === 1 && $matches[0] !== $ownerId) {
                $resolved[$matches[0]] = ['name' => (string) $name, 'target' => $target];
            }
        }

        return $resolved;
    }

    /** @return array<string, mixed> */
    private function baseState(
        ConfigManager $config,
        string $playthroughId,
        ?array $latest,
    ): array {
        if ($latest !== null && is_array($latest['state'] ?? null)) {
            return $latest['state'];
        }

        return SentimentEngine::initialState(SentimentManager::backfillStart($config, $playthroughId));
    }

    /** @param array<string, mixed> $state @return list<int> */
    private static function appliedIdsOf(array $state): array
    {
        $raw = $state['mp_applied_ids'] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $value) {
            if (is_int($value) && $value > 0) {
                $ids[] = $value;
            }
        }

        return self::normalizeIds($ids);
    }

    /** @param list<int> $ids @return list<int> */
    private static function normalizeIds(array $ids): array
    {
        $set = [];
        foreach ($ids as $id) {
            if (is_int($id) && $id > 0) {
                $set[$id] = true;
            }
        }
        $normalized = array_keys($set);
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    /** @param array<string, mixed> $state @return array<int, array<string, int>> */
    private static function appliedDeltasOf(array $state): array
    {
        $raw = $state['mp_applied_deltas'] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $result = [];
        foreach ($raw as $rawId => $rawDelta) {
            $id = is_int($rawId) ? $rawId : (is_string($rawId) && ctype_digit($rawId) ? (int) $rawId : 0);
            if ($id < 1 || !is_array($rawDelta)) {
                continue;
            }
            $clean = [];
            foreach ($rawDelta as $dim => $val) {
                if (is_string($dim) && is_int($val) && $val !== 0) {
                    $clean[$dim] = $val;
                }
            }
            if ($clean !== []) {
                ksort($clean, SORT_STRING);
                $result[$id] = $clean;
            }
        }
        ksort($result, SORT_NUMERIC);

        return $result;
    }

    /**
     * @param array<int, array<string, int>> $deltas
     * @param list<int> $ids
     * @return array<int, array<string, int>>
     */
    private static function pruneDeltasToIds(array $deltas, array $ids): array
    {
        $keep = array_fill_keys($ids, true);
        $pruned = [];
        foreach ($deltas as $id => $delta) {
            if (isset($keep[$id]) && $delta !== []) {
                $pruned[$id] = $delta;
            }
        }
        ksort($pruned, SORT_NUMERIC);

        return $pruned;
    }

    private static function pairKey(string $targetKind, ?int $targetId): string
    {
        return $targetKind === 'player' ? 'player' : 'npc:' . (int) $targetId;
    }

    /** @param array<string, int> $vector @param list<string> $labels */
    private static function formatDetail(array $vector, array $labels): string
    {
        arsort($vector);
        $top = [];
        foreach ($vector as $dimension => $value) {
            if ($value > 0 && count($top) < 5) {
                $top[] = $dimension . ' ' . $value . '/100';
            }
        }
        $parts = [];
        if ($top !== []) {
            $parts[] = 'Current native feelings: ' . implode(', ', $top) . '.';
        }
        if ($labels !== []) {
            $parts[] = 'Native labels: ' . implode(', ', array_unique($labels)) . '.';
        }

        return $parts === []
            ? 'This native pair has no feelings above zero and no current labels.'
            : mb_substr(implode(' ', $parts), 0, 320, 'UTF-8');
    }
}
