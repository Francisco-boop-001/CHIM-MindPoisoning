<?php

declare(strict_types=1);

namespace DramaLlama\MindPoisoning4;

use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Throwable;

/** Coordinates speech admission, judgment inference, native writes, prompt context, and Department views. */
final class Engine
{
    private const ALLOWED_PROMPT_KINDS = ['player', 'rechat', 'plugin_turn', 'director'];
    private readonly SentimentStore $store;

    public function __construct(private readonly NativeBridge $bridge, ?SentimentStore $store = null)
    {
        $this->store = $store ?? new SentimentStore($bridge->context());
    }

    public function store(): SentimentStore
    {
        return $this->store;
    }

    public function observe(GameEventRecordedEvent $deferred): void
    {
        if ($deferred->eventType !== 'dialogue' || $deferred->eventId < 1) {
            return;
        }
        $controls = $this->bridge->controls();
        if ($controls === null || !$controls['enabled']) {
            $this->bridge->log('disabled', ['event' => $deferred->eventId]);
            return;
        }
        $source = $this->bridge->event($deferred->eventId);
        if ($source === null) {
            $this->bridge->log('source_missing', ['event' => $deferred->eventId]);
            return;
        }
        $scope = $this->bridge->scope();
        if ($scope === null || $scope['playthroughId'] !== $source['playthroughId']
            || $source['playthroughId'] !== $deferred->playthroughId) {
            $this->bridge->log('stale_scope', ['event' => $deferred->eventId]);
            return;
        }

        $reason = null;
        $admitted = SpeechAdmission::admit($source, $controls['overhearing'], $reason);
        if ($admitted === null) {
            $this->bridge->log($reason ?? 'source_shape_invalid', ['event' => $deferred->eventId]);
            return;
        }

        $catalog = $this->bridge->catalog();
        $catalogById = self::catalogById($catalog);
        $player = $this->bridge->player($admitted['playthroughId']);
        $playerNames = self::playerNames($player);
        $speakerId = $admitted['speakerId'];
        if ($speakerId !== null && !isset($catalogById[$speakerId])) {
            $this->bridge->log('speaker_listener_invalid', ['event' => $deferred->eventId]);
            return;
        }

        $speaker = [
            'character_id' => $speakerId,
            'name' => $speakerId === null ? $player['name'] : $catalogById[$speakerId]['name'],
            'kind' => $speakerId === null ? 'player' : 'npc',
        ];
        $allTargets = array_values(array_filter(
            Policy::subjectTargets($admitted['text'], $catalog, [], $playerNames),
            static fn (array $target): bool =>
                !(($target['targetKind'] === 'npc' && $target['targetCharacterId'] === $speakerId)
                    || ($target['targetKind'] === 'player' && $speakerId === null))
                && array_filter($target['spans'], static fn (array $span): bool => $span['length'] <= Policy::MAX_EVIDENCE_BYTES) !== []
        ));
        if ($allTargets === []) {
            $this->bridge->log('no_subjects', ['event' => $deferred->eventId]);
            return;
        }

        $listeners = [];
        $expectedPairs = [];
        $spansByPair = [];
        foreach ($admitted['recipients'] as $recipient) {
            $ownerId = $recipient['ownerId'];
            if (!$this->store->enabledFor($ownerId)) {
                continue;
            }
            $profile = $this->bridge->profile($ownerId);
            if ($profile === null) {
                continue;
            }
            $ownerTargets = array_values(array_filter($allTargets, static fn (array $target): bool =>
                $target['targetKind'] !== 'npc' || $target['targetCharacterId'] !== $ownerId
            ));
            $ownerTargets = $this->store->filterPendingTargets($admitted['playthroughId'], $ownerId, $admitted['eventId'], $ownerTargets);
            if ($ownerTargets === []) {
                continue;
            }
            if (count($ownerTargets) > Policy::MAX_CANDIDATES) {
                $ownerTargets = array_slice($ownerTargets, 0, Policy::MAX_CANDIDATES);
            }

            $candidates = [];
            foreach ($ownerTargets as $target) {
                $baseline = $this->store->readBaseline(
                    $admitted['playthroughId'],
                    $ownerId,
                    $target['targetKind'],
                    $target['targetCharacterId'],
                    $admitted['gamets']
                );
                $candidates[] = [
                    'targetKind' => $target['targetKind'],
                    'targetCharacterId' => $target['targetCharacterId'],
                    'name' => $target['name'],
                    'feelings' => $baseline['feelings'],
                    'labels' => $baseline['labels'],
                ];
                $expectedPairs[] = [
                    'ownerId' => $ownerId,
                    'targetKind' => $target['targetKind'],
                    'targetCharacterId' => $target['targetCharacterId'],
                ];
                $spansByPair[self::pairKey($ownerId, $target['targetKind'], $target['targetCharacterId'])] = $target['spans'];
            }

            $sourceFeelings = null;
            if ($speakerId === null) {
                $sourceFeelings = $this->store->readBaseline($admitted['playthroughId'], $ownerId, 'player', null, $admitted['gamets'])['feelings'];
            } elseif ($speakerId !== $ownerId) {
                $sourceFeelings = $this->store->readBaseline($admitted['playthroughId'], $ownerId, 'npc', $speakerId, $admitted['gamets'])['feelings'];
            }

            $listeners[] = [
                'ownerId' => $ownerId,
                'ownerName' => $profile['name'],
                'personality' => $profile['personality'],
                'route' => $recipient['route'],
                'sourceFeelings' => $sourceFeelings,
                'candidates' => $candidates,
            ];
        }

        if ($listeners === []) {
            $this->bridge->log('exact_replay', ['event' => $deferred->eventId]);
            return;
        }

        $this->runJudgmentAndStore(
            $admitted['playthroughId'],
            $admitted['eventId'],
            $admitted['gamets'],
            $admitted['gametm'],
            $admitted['text'],
            $speaker,
            $listeners,
            $expectedPairs,
            $spansByPair,
            array_column($listeners, 'route', 'ownerId'),
            false
        );
    }

    /**
     * Checks whether a reflection text names at least one eligible Player or allowed NPC subject.
     *
     * @param list<int>|null $allowedNpcTargetIds Null allows any catalog NPC other than $ownerId.
     */
    public function hasEligibleReflectionSubjects(
        string $playthroughId,
        int $ownerId,
        string $text,
        ?array $allowedNpcTargetIds,
        bool $allowPlayer,
    ): bool {
        return $this->resolveReflectionTargets($playthroughId, $ownerId, $text, $allowedNpcTargetIds, $allowPlayer)['targets'] !== [];
    }

    /**
     * Evaluates one completed registered reflection.
     *
     * @param list<int>|null $allowedNpcTargetIds Null allows any catalog NPC other than $ownerId.
     * @return 'accepted'|'core_owned_only'|'no_native_subjects'|'evaluation_failed'|'policy_paused'
     */
    public function evaluateReflection(
        string $playthroughId,
        int $ownerId,
        int $sourceEventId,
        int $gamets,
        int $gametm,
        string $text,
        ?array $allowedNpcTargetIds,
        bool $allowPlayer,
    ): string {
        if (!$this->store->enabledFor($ownerId)) {
            return 'policy_paused';
        }
        $profile = $this->bridge->profile($ownerId);
        if ($profile === null) {
            return 'evaluation_failed';
        }

        $resolved = $this->resolveReflectionTargets($playthroughId, $ownerId, $text, $allowedNpcTargetIds, $allowPlayer);
        $targets = $resolved['targets'];
        if ($targets === []) {
            return $resolved['coreOwnedOnly'] ? 'core_owned_only' : 'no_native_subjects';
        }

        $pending = $this->store->filterPendingTargets($playthroughId, $ownerId, $sourceEventId, $targets);
        if ($pending === []) {
            return 'accepted';
        }

        $candidates = [];
        $expectedPairs = [];
        $spansByPair = [];
        foreach (array_slice($pending, 0, Policy::MAX_CANDIDATES) as $target) {
            $baseline = $this->store->readBaseline($playthroughId, $ownerId, $target['targetKind'], $target['targetCharacterId'], $gamets);
            $candidates[] = [
                'targetKind' => $target['targetKind'],
                'targetCharacterId' => $target['targetCharacterId'],
                'name' => $target['name'],
                'feelings' => $baseline['feelings'],
                'labels' => $baseline['labels'],
            ];
            $expectedPairs[] = [
                'ownerId' => $ownerId,
                'targetKind' => $target['targetKind'],
                'targetCharacterId' => $target['targetCharacterId'],
            ];
            $spansByPair[self::pairKey($ownerId, $target['targetKind'], $target['targetCharacterId'])] = $target['spans'];
        }

        $speaker = ['character_id' => $ownerId, 'name' => $profile['name'], 'kind' => 'npc'];
        $listeners = [[
            'ownerId' => $ownerId,
            'ownerName' => $profile['name'],
            'personality' => $profile['personality'],
            'route' => 'reflection',
            'sourceFeelings' => null,
            'candidates' => $candidates,
        ]];

        return $this->runJudgmentAndStore(
            $playthroughId,
            $sourceEventId,
            $gamets,
            $gametm,
            $text,
            $speaker,
            $listeners,
            $expectedPairs,
            $spansByPair,
            [$ownerId => 'reflection'],
            true
        ) ? 'accepted' : 'evaluation_failed';
    }

    /** @return list<string> */
    public function prompt(ContextSectionsPayload $turn): array
    {
        if (!in_array($turn->turnKind(), self::ALLOWED_PROMPT_KINDS, true)
            || !is_int($turn->npcCharacterId) || $turn->npcCharacterId < 1) {
            return [];
        }
        try {
            $controls = $this->bridge->controls();
            $scope = $this->bridge->scope();
            if ($controls === null || !$controls['enabled'] || !$controls['injectPromptSection']
                || $scope === null || $scope['playthroughId'] !== $turn->playthroughId) {
                return [];
            }

            return $this->store->npcPromptLines($turn->playthroughId, $turn->npcCharacterId, max(0, $turn->gamets));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array{playthroughId: string, sessionId: string, characterId: ?int} $requested
     * @return array{version: 1, title: string, summary: string, items: list<array<string, mixed>>}
     */
    public function overview(array $requested): array
    {
        $scope = $this->bridge->scope();
        if ($scope === null || $requested['playthroughId'] !== $scope['playthroughId']
            || $requested['sessionId'] !== $scope['sessionId']) {
            return [
                'version' => 1,
                'title' => 'Mind Poisoning',
                'summary' => 'Unavailable for this active playthrough.',
                'items' => [],
            ];
        }
        $controls = $this->bridge->controls();
        if ($controls === null) {
            return [
                'version' => 1,
                'title' => 'Mind Poisoning',
                'summary' => 'Learning status is unavailable for this active playthrough.',
                'items' => [],
            ];
        }
        if ($requested['characterId'] === null) {
            return [
                'version' => 1,
                'title' => 'Mind Poisoning',
                'summary' => $controls['enabled']
                    ? 'Mind Poisoning is enabled for this playthrough.'
                    : 'Mind Poisoning is disabled for this playthrough.',
                'items' => [],
            ];
        }
        $playthrough = $this->bridge->context()->core()->playthrough();
        $gamets = is_int($playthrough['gamets'] ?? null) ? $playthrough['gamets'] : 0;

        return $this->store->ownerOverview($scope['playthroughId'], $requested['characterId'], $gamets);
    }

    /**
     * @param array{character_id: int|null, name: string, kind: 'npc'|'player'} $speaker
     * @param list<array<string, mixed>> $listeners
     * @param list<array{ownerId: int, targetKind: 'npc'|'player', targetCharacterId: int|null}> $expectedPairs
     * @param array<string, list<array{offset: int, length: int}>> $spansByPair
     * @param array<int, 'direct'|'overheard'|'reflection'> $routeByOwner
     */
    private function runJudgmentAndStore(
        string $playthroughId,
        int $sourceEventId,
        int $gamets,
        int $gametm,
        string $text,
        array $speaker,
        array $listeners,
        array $expectedPairs,
        array $spansByPair,
        array $routeByOwner,
        bool $registeredReflection,
    ): bool {
        try {
            $messages = NativeJudgmentPolicy::messages($text, $listeners, $speaker, $registeredReflection);
            $raw = $this->bridge->judge($messages);
        } catch (Throwable) {
            $this->bridge->log('model_failed', ['event' => $sourceEventId], Logger::WARN);
            return false;
        }

        $parseReason = null;
        $parsed = NativeJudgmentPolicy::parse($raw, $expectedPairs, $text, $parseReason);
        if ($parsed === null) {
            $this->bridge->log($parseReason ?? 'model_schema_invalid', ['event' => $sourceEventId], Logger::WARN);
            return false;
        }

        $byOwner = [];
        foreach ($parsed as $row) {
            $ownerId = (int) $row['owner_id'];
            $targetKind = (string) $row['target_kind'];
            $targetId = $targetKind === 'player' ? null : (int) $row['target_character_id'];
            $mentioned = (bool) $row['mentioned'];
            $delta = $row['delta'];
            if ($mentioned) {
                $spans = $spansByPair[self::pairKey($ownerId, $targetKind, $targetId)] ?? [];
                if (!Policy::evidenceCoversSubject($text, (string) $row['evidence'], $spans)) {
                    $mentioned = false;
                    $delta = [];
                }
            }
            $byOwner[$ownerId][] = [
                'target_kind' => $targetKind,
                'target_character_id' => $targetId,
                'mentioned' => $mentioned,
                'delta' => $delta,
            ];
        }

        $ok = true;
        foreach ($byOwner as $ownerId => $judgments) {
            $route = $routeByOwner[$ownerId] ?? 'direct';
            $res = $this->store->recordAndApply($playthroughId, $ownerId, $sourceEventId, $gamets, $gametm, $route, $judgments);
            if ($res['status'] === 'deferred') {
                $this->bridge->log('deferred_native_busy', ['event' => $sourceEventId, 'owner' => $ownerId], Logger::INFO);
            } elseif ($res['status'] !== 'ok') {
                $this->bridge->log($res['status'], ['event' => $sourceEventId, 'owner' => $ownerId], Logger::WARN);
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * @param list<int>|null $allowedNpcTargetIds Null allows any catalog NPC other than $ownerId.
     * @return array{targets: list<array<string, mixed>>, coreOwnedOnly: bool}
     */
    private function resolveReflectionTargets(
        string $playthroughId,
        int $ownerId,
        string $text,
        ?array $allowedNpcTargetIds,
        bool $allowPlayer,
    ): array {
        $catalog = $this->bridge->catalog();
        $playerNames = self::playerNames($this->bridge->player($playthroughId));
        $all = Policy::subjectTargets($text, $catalog, [], $playerNames);
        $allowed = $allowedNpcTargetIds === null ? null : array_fill_keys($allowedNpcTargetIds, true);
        $targets = array_values(array_filter($all, static function (array $target) use ($ownerId, $allowed, $allowPlayer): bool {
            if ($target['targetKind'] === 'player') {
                return $allowPlayer;
            }
            $id = $target['targetCharacterId'] ?? null;
            if ($target['targetKind'] !== 'npc' || !is_int($id) || $id === $ownerId) {
                return false;
            }
            return $allowed === null || isset($allowed[$id]);
        }));
        $coreOwnedOnly = false;
        if ($targets === []) {
            foreach ($all as $target) {
                if ($target['targetKind'] === 'player' && !$allowPlayer) {
                    $coreOwnedOnly = true;
                    break;
                }
            }
        }

        return ['targets' => $targets, 'coreOwnedOnly' => $coreOwnedOnly];
    }

    /** @param list<array{characterId: int, name: string}> $catalog @return array<int, array{characterId: int, name: string}> */
    private static function catalogById(array $catalog): array
    {
        $byId = [];
        foreach ($catalog as $row) {
            $byId[$row['characterId']] = $row;
        }

        return $byId;
    }

    /** @param array{name: string, aliases: list<string>} $player @return list<string> */
    private static function playerNames(array $player): array
    {
        return array_values(array_unique(array_filter(
            [$player['name'], ...$player['aliases']],
            static fn (string $name): bool => trim($name) !== ''
        )));
    }

    private static function pairKey(int $ownerId, string $targetKind, ?int $targetId): string
    {
        return $ownerId . ':' . ($targetKind === 'player' ? 'player' : 'npc:' . (int) $targetId);
    }
}
