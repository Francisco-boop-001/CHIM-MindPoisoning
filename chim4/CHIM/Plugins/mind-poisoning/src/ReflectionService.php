<?php

declare(strict_types=1);

namespace DramaLlama\MindPoisoning4;

use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\GameNotConnectedException;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\PromptMessagesPayload;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\ReferenceResolver\RuntimeId;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

/** Manages registered NPC self-reflections across both scoped and fallback Director transports. */
final class ReflectionService
{
    private const TTL_SECONDS = 90;
    private const MAX_LINES = 5;
    private const NONCE_PATTERN = '/\s*\[mp-reflection:([0-9a-f]{32})\]/';
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const TERMINAL_STATUSES = [
        'accepted', 'plan_invalid', 'line_invalid', 'cancelled', 'stale_scope',
        'no_terminal_source', 'evaluation_failed', 'policy_paused', 'core_owned_only', 'no_native_subjects',
    ];

    public function __construct(
        private readonly PluginContext $context,
        private readonly NativeBridge $bridge,
        private readonly Engine $engine,
    ) {
    }

    /** @return array{registrationId: string, momentId: string, expiresAt: string} */
    public function requestReflection(array $request): array
    {
        if (($request['version'] ?? null) !== 1
            || !is_int($request['ownerId'] ?? null) || $request['ownerId'] < 1
            || !is_string($request['instruction'] ?? null)
            || !is_array($request['allowedNpcTargetIds'] ?? null) || !array_is_list($request['allowedNpcTargetIds'])) {
            throw new RuntimeException('reflection_request_invalid');
        }
        $instruction = trim($request['instruction']);
        if ($instruction === '' || mb_strlen($instruction, 'UTF-8') > 400
            || preg_match('//u', $instruction) !== 1 || preg_match('/\p{Cc}/u', $instruction) === 1
            || count($request['allowedNpcTargetIds']) > Policy::MAX_CANDIDATES) {
            throw new RuntimeException('reflection_request_invalid');
        }

        $scope = $this->bridge->scope();
        $controls = $this->bridge->controls();
        if ($scope === null || !is_string($scope['sessionId']) || $scope['sessionId'] === ''
            || $controls === null || !$controls['enabled']) {
            throw new RuntimeException('reflection_unavailable');
        }

        $ownerId = $request['ownerId'];
        $profile = $this->bridge->profile($ownerId);
        if ($profile === null) {
            throw new RuntimeException('reflection_actor_unavailable');
        }
        $catalogIds = [];
        foreach ($this->bridge->catalog() as $actor) {
            $catalogIds[$actor['characterId']] = true;
        }
        if (!isset($catalogIds[$ownerId])) {
            throw new RuntimeException('reflection_actor_unavailable');
        }

        $allowed = [];
        foreach ($request['allowedNpcTargetIds'] as $targetId) {
            if (!is_int($targetId) || $targetId < 1 || $targetId === $ownerId
                || !isset($catalogIds[$targetId]) || isset($allowed[$targetId])) {
                throw new RuntimeException('reflection_request_invalid');
            }
            $allowed[$targetId] = true;
        }
        $targetIds = array_keys($allowed);
        sort($targetIds, SORT_NUMERIC);

        $direction = 'Give a short first-person self-reflection as ' . $profile['name']
            . '. Speak only for yourself. State your own present view of the named people or topic; '
            . 'do not invent what anyone else thinks. Topic: ' . $instruction;
        $nonce = bin2hex(random_bytes(16));
        $nonceHash = hash('sha256', $nonce);
        $outgoing = $direction . ' [mp-reflection:' . $nonce . ']';
        if (mb_strlen($outgoing, 'UTF-8') > 1000 || preg_match('/\p{Cc}/u', $outgoing) === 1) {
            throw new RuntimeException('reflection_request_invalid');
        }

        $registrationId = self::uuid();
        $intentId = self::uuid();
        $expiresAt = (new DateTimeImmutable())->modify('+' . self::TTL_SECONDS . ' seconds');
        $this->context->database()->execute(
            'INSERT INTO reflection_registrations '
            . '(registration_id, intent_id, nonce_sha256, playthrough_id, session_id, control_revision, '
            . 'owner_id, direction_sha256, allowed_npc_target_ids, status, expires_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?)',
            [
                $registrationId,
                $intentId,
                $nonceHash,
                $scope['playthroughId'],
                $scope['sessionId'],
                $scope['controlRevision'],
                $ownerId,
                hash('sha256', $direction),
                json_encode($targetIds, JSON_THROW_ON_ERROR),
                'requesting',
                $expiresAt->format('Y-m-d H:i:s.uP'),
            ]
        );

        try {
            $momentId = $this->context->game()->director($outgoing, [$ownerId]);
        } catch (GameNotConnectedException) {
            $this->finish($registrationId, 'no_terminal_source');
            throw new RuntimeException('reflection_game_unavailable');
        } catch (Throwable) {
            $this->finish($registrationId, 'no_terminal_source');
            throw new RuntimeException('reflection_unavailable');
        }
        if (!is_string($momentId) || !self::isUuid($momentId)) {
            $this->finish($registrationId, 'no_terminal_source');
            throw new RuntimeException('reflection_director_unavailable');
        }

        $this->context->database()->execute(
            'UPDATE reflection_registrations SET moment_id = ?, status = ? '
            . 'WHERE registration_id = ? AND status = ?',
            [$momentId, 'pending', $registrationId, 'requesting']
        );

        return [
            'registrationId' => $registrationId,
            'momentId' => $momentId,
            'expiresAt' => $expiresAt->format(DATE_ATOM),
        ];
    }

    /**
     * Evaluates a completed direct solo reflection without Director Mode.
     *
     * Records a hidden plugin.mind-poisoning.solo_reflection anchor event unless sourceEventId is supplied
     * for exact-retry idempotency. Must be called outside synchronous hooks because LlmService::chat() requires
     * a route, worker, or deferred event context.
     *
     * @param array<string, mixed> $request
     * @return array{status: string, sourceEventId: ?int}
     */
    public function evaluateReflection(array $request): array
    {
        if (($request['version'] ?? null) !== 1
            || !is_int($request['ownerId'] ?? null) || $request['ownerId'] < 1
            || !is_string($request['text'] ?? null)) {
            return ['status' => 'invalid_request', 'sourceEventId' => null];
        }
        $rawText = trim($request['text']);
        if ($rawText === '' || preg_match('//u', $rawText) !== 1
            || preg_match('/[^\P{Cc}\r\n\t]/u', $rawText) === 1) {
            return ['status' => 'invalid_request', 'sourceEventId' => null];
        }
        $text = trim((string) preg_replace('/[\r\n\t]+/', ' ', $rawText));
        if ($text === '' || mb_strlen($text, 'UTF-8') > 2000) {
            return ['status' => 'invalid_request', 'sourceEventId' => null];
        }
        if (array_key_exists('direction', $request) && $request['direction'] !== null && !is_string($request['direction'])) {
            return ['status' => 'invalid_request', 'sourceEventId' => null];
        }

        $ownerId = $request['ownerId'];
        $requestedAllowed = null;
        if (array_key_exists('allowedNpcTargetIds', $request) && $request['allowedNpcTargetIds'] !== null) {
            if (!is_array($request['allowedNpcTargetIds']) || !array_is_list($request['allowedNpcTargetIds'])) {
                return ['status' => 'invalid_request', 'sourceEventId' => null];
            }
            if ($request['allowedNpcTargetIds'] !== []) {
                if (count($request['allowedNpcTargetIds']) > Policy::MAX_CANDIDATES) {
                    return ['status' => 'invalid_request', 'sourceEventId' => null];
                }
                $seen = [];
                foreach ($request['allowedNpcTargetIds'] as $targetId) {
                    if (!is_int($targetId) || $targetId < 1 || $targetId === $ownerId || isset($seen[$targetId])) {
                        return ['status' => 'invalid_request', 'sourceEventId' => null];
                    }
                    $seen[$targetId] = true;
                }
                $requestedAllowed = array_keys($seen);
                sort($requestedAllowed, SORT_NUMERIC);
            }
        }

        $sourceEventId = null;
        if (array_key_exists('sourceEventId', $request) && $request['sourceEventId'] !== null) {
            if (!is_int($request['sourceEventId']) || $request['sourceEventId'] < 1) {
                return ['status' => 'invalid_request', 'sourceEventId' => null];
            }
            $sourceEventId = $request['sourceEventId'];
        }

        $controls = $this->bridge->controls();
        if ($controls === null || !$controls['enabled']) {
            return ['status' => 'disabled', 'sourceEventId' => null];
        }

        $scope = $this->bridge->scope();
        if ($scope === null) {
            return ['status' => 'stale_scope', 'sourceEventId' => null];
        }

        if ($this->bridge->profile($ownerId) === null) {
            return ['status' => 'actor_unavailable', 'sourceEventId' => null];
        }
        $catalogIds = [];
        foreach ($this->bridge->catalog() as $actor) {
            $catalogIds[$actor['characterId']] = true;
        }
        if (!isset($catalogIds[$ownerId])) {
            return ['status' => 'actor_unavailable', 'sourceEventId' => null];
        }
        if ($requestedAllowed !== null) {
            foreach ($requestedAllowed as $targetId) {
                if (!isset($catalogIds[$targetId])) {
                    return ['status' => 'invalid_request', 'sourceEventId' => null];
                }
            }
        }

        if (!$this->engine->store()->enabledFor($ownerId)) {
            return ['status' => 'policy_paused', 'sourceEventId' => null];
        }

        $playthroughId = $scope['playthroughId'];
        if ($sourceEventId !== null) {
            $source = $this->bridge->event($sourceEventId);
            if ($source === null || $source['playthroughId'] !== $playthroughId) {
                return ['status' => 'invalid_request', 'sourceEventId' => null];
            }
            $gamets = $source['gamets'];
            $gametm = $source['gametm'];
        } else {
            if (!$this->engine->hasEligibleReflectionSubjects($playthroughId, $ownerId, $text, $requestedAllowed, true)) {
                return ['status' => 'no_native_subjects', 'sourceEventId' => null];
            }
            try {
                $sourceEventId = $this->context->core()->recordEvent('solo_reflection', [$ownerId], ['present'], ['text' => $text]);
            } catch (Throwable $error) {
                $this->bridge->log('solo_reflection_event_failed', ['owner' => $ownerId, 'error' => $error::class], Logger::WARN);
                return ['status' => 'evaluation_failed', 'sourceEventId' => null];
            }
            $recorded = $this->bridge->event($sourceEventId);
            if ($recorded !== null) {
                $gamets = $recorded['gamets'];
                $gametm = $recorded['gametm'];
            } else {
                $playthrough = $this->context->core()->playthrough();
                $gamets = is_int($playthrough['gamets'] ?? null) ? $playthrough['gamets'] : 0;
                $gametm = is_int($playthrough['gametm'] ?? null) ? $playthrough['gametm'] : 0;
            }
        }

        $status = $this->engine->evaluateReflection(
            $playthroughId,
            $ownerId,
            $sourceEventId,
            $gamets,
            $gametm,
            $text,
            $requestedAllowed,
            true
        );

        return ['status' => $status, 'sourceEventId' => $sourceEventId];
    }

    /** Captures planner_request_id from the Director prompt and strips the nonce tag before LLM send. */
    public function capturePrompt(PromptMessagesPayload $prompt): PromptMessagesPayload
    {
        $foundNonce = null;
        $cleaned = [];
        foreach ($prompt->messages as $message) {
            $content = $message['content'];
            if (preg_match(self::NONCE_PATTERN, $content, $matches) === 1) {
                if ($foundNonce !== null && $foundNonce !== $matches[1]) {
                    return $prompt;
                }
                $foundNonce = $matches[1];
                $content = (string) preg_replace(self::NONCE_PATTERN, '', $content);
            }
            $cleaned[] = ['role' => $message['role'], 'content' => $content];
        }
        if ($foundNonce === null) {
            return $prompt;
        }

        $this->context->database()->execute(
            'UPDATE reflection_registrations SET planner_request_id = ? '
            . 'WHERE nonce_sha256 = ? AND planner_request_id IS NULL AND status IN (\'requesting\', \'pending\')',
            [$prompt->requestId, hash('sha256', $foundNonce)]
        );

        return $prompt->withMessages($cleaned);
    }

    /** Handles a spoken line if it belongs to a registered reflection; returns false for ordinary speech. */
    public function onLineSpoken(GameEventRecordedEvent $deferred): bool
    {
        if ($deferred->eventType !== 'dialogue' || $deferred->eventId < 1) {
            return false;
        }
        $source = $this->bridge->event($deferred->eventId);
        $requestId = $source['requestId'] ?? null;
        if (!is_string($requestId) || $requestId === '') {
            return false;
        }
        $row = $this->context->database()->fetchOne(
            'SELECT registration_id::text AS registration_id, status '
            . 'FROM reflection_registrations '
            . 'WHERE planner_request_id = ? AND playthrough_id = ? LIMIT 1',
            [$requestId, $deferred->playthroughId]
        );
        if ($row === null) {
            return false;
        }
        if (($row['status'] ?? null) === 'pending' || ($row['status'] ?? null) === 'requesting') {
            $this->tryFinalize((string) $row['registration_id']);
        }

        return true;
    }

    /** @return array{status: string, acceptedEventIds: list<int>} */
    public function status(string $registrationId): array
    {
        if (!self::isUuid($registrationId)) {
            return ['status' => 'no_terminal_source', 'acceptedEventIds' => []];
        }
        $row = $this->ticket($registrationId);
        if ($row === null) {
            return ['status' => 'no_terminal_source', 'acceptedEventIds' => []];
        }
        if (in_array($row['status'], ['requesting', 'pending'], true)) {
            $this->tryFinalize($registrationId);
            $row = $this->ticket($registrationId) ?? $row;
            if (in_array($row['status'], ['requesting', 'pending'], true) && self::expired($row['expires_at'] ?? null)) {
                $this->finish($registrationId, 'no_terminal_source');
                $row = $this->ticket($registrationId) ?? $row;
            }
        }
        $status = (string) $row['status'];
        $ids = [];
        if ($status === 'accepted') {
            foreach (self::decodeIntList($row['accepted_event_ids_raw'] ?? null) as $id) {
                $ids[] = $id;
            }
        }

        return [
            'status' => in_array($status, self::TERMINAL_STATUSES, true) ? $status : 'pending',
            'acceptedEventIds' => $ids,
        ];
    }

    /** @return array{status: string, acceptedEventIds: list<int>} */
    public function cancel(string $registrationId): array
    {
        if (!self::isUuid($registrationId)) {
            return ['status' => 'no_terminal_source', 'acceptedEventIds' => []];
        }
        $this->context->database()->execute(
            'UPDATE reflection_registrations SET status = \'cancelled\' '
            . 'WHERE registration_id = ? AND status IN (\'requesting\', \'pending\')',
            [$registrationId]
        );

        return $this->status($registrationId);
    }

    public function onSaveLoaded(SaveEvent $save): void
    {
        $this->context->database()->execute(
            'UPDATE reflection_registrations SET status = \'stale_scope\' '
            . 'WHERE status IN (\'requesting\', \'pending\') '
            . 'AND (playthrough_id <> ? OR ?)',
            [$save->playthroughId, $save->playthroughSwitched ? 'true' : 'false']
        );
    }

    public function onPlaythroughDeleted(PlaythroughDeletedEvent $event): void
    {
        $this->context->database()->execute(
            'DELETE FROM reflection_registrations WHERE playthrough_id = ?',
            [$event->playthroughId]
        );
    }

    private function tryFinalize(string $registrationId): void
    {
        $row = $this->ticket($registrationId);
        if ($row === null || !in_array($row['status'], ['requesting', 'pending'], true)) {
            return;
        }
        $scope = $this->bridge->scope();
        if ($scope === null || $scope['playthroughId'] !== $row['playthrough_id']
            || $scope['sessionId'] !== $row['session_id']
            || $scope['controlRevision'] !== (int) $row['control_revision']) {
            $this->finish($registrationId, 'stale_scope');
            return;
        }
        $plannerRequestId = $row['planner_request_id'] ?? null;
        if (!is_string($plannerRequestId) || $plannerRequestId === '') {
            return;
        }

        $planRow = $this->context->database()->fetchOne(
            'SELECT plan_id, playthrough_id::text AS playthrough_id, session_id::text AS session_id, '
            . 'status, document::text AS document_raw '
            . 'FROM core_director_scene_plan WHERE request_id = ? LIMIT 1',
            [$plannerRequestId]
        );
        if ($planRow === null) {
            return;
        }
        if ($planRow['status'] !== 'published'
            || $planRow['playthrough_id'] !== $row['playthrough_id']
            || $planRow['session_id'] !== $row['session_id']) {
            if ($planRow['status'] === 'cancelled' || $planRow['status'] === 'superseded') {
                $this->finish($registrationId, 'cancelled');
            }
            return;
        }

        $document = json_decode((string) $planRow['document_raw'], true);
        $ownerId = (int) $row['owner_id'];
        $planMeta = self::validatePlan($document, $ownerId, (string) $planRow['plan_id']);
        if ($planMeta === null) {
            $this->finish($registrationId, 'plan_invalid');
            return;
        }

        // If scoped, verify joined request row agrees when still present (survives pruning).
        if ($planMeta['scoped']) {
            $requestRow = $this->context->database()->fetchOne(
                'SELECT request_payload::text AS request_payload_raw '
                . 'FROM core_dialogue_request WHERE request_id = ? LIMIT 1',
                [$plannerRequestId]
            );
            if ($requestRow !== null) {
                $reqPayload = json_decode((string) $requestRow['request_payload_raw'], true);
                if (!is_array($reqPayload)
                    || ($reqPayload['conversation_id'] ?? null) !== $planMeta['conversationId']
                    || ($reqPayload['multichat'] ?? null) !== $planMeta['multichat']
                    || !in_array($reqPayload['generations'] ?? null, [1, 2], true)) {
                    $this->finish($registrationId, 'plan_invalid');
                    return;
                }
            }
        }

        $expectedCount = count($planMeta['lines']);
        $events = $this->context->database()->fetchAll(
            'SELECT id, gamets, gametm, dialogue_status, '
            . 'characters_present::text AS characters_present_raw, '
            . 'payload::text AS payload_raw, context_metadata::text AS metadata_raw '
            . 'FROM core_context_event '
            . 'WHERE request_id = ? AND playthrough_id = ? AND event_type = \'dialogue\' '
            . 'ORDER BY id ASC',
            [$plannerRequestId, $row['playthrough_id']]
        );
        if (count($events) < $expectedCount) {
            return;
        }
        if (count($events) > $expectedCount) {
            $this->finish($registrationId, 'line_invalid');
            return;
        }

        $ordered = self::matchEventsToLines($events, $planMeta, $ownerId, $hasPlayerListener);
        if ($ordered === null) {
            $this->finish($registrationId, 'line_invalid');
            return;
        }

        $controls = $this->bridge->controls();
        if ($controls === null || !$controls['enabled']) {
            $this->finish($registrationId, 'policy_paused');
            return;
        }

        $combinedText = implode("\n", array_column($ordered, 'text'));
        $last = $ordered[count($ordered) - 1];
        $eventIds = array_column($ordered, 'eventId');
        $allowedTargets = self::decodeIntList($row['allowed_npc_target_ids_raw'] ?? null);

        $result = $this->engine->evaluateReflection(
            $row['playthrough_id'],
            $ownerId,
            $last['eventId'],
            $last['gamets'],
            $last['gametm'],
            $combinedText,
            $allowedTargets,
            !$hasPlayerListener
        );
        if ($result === 'accepted') {
            $this->context->database()->execute(
                'UPDATE reflection_registrations SET status = \'accepted\', director_plan_id = ?, '
                . 'observed_event_ids = CAST(? AS jsonb), accepted_event_ids = CAST(? AS jsonb) '
                . 'WHERE registration_id = ? AND status IN (\'requesting\', \'pending\')',
                [
                    (string) $planRow['plan_id'],
                    json_encode($eventIds, JSON_THROW_ON_ERROR),
                    json_encode($eventIds, JSON_THROW_ON_ERROR),
                    $registrationId,
                ]
            );
            return;
        }
        $this->finish($registrationId, in_array($result, self::TERMINAL_STATUSES, true) ? $result : 'evaluation_failed');
    }

    /**
     * @return array{
     *   scoped: bool,
     *   conversationId: string|null,
     *   multichat: int|null,
     *   lines: list<array{line: int, text: string}>
     * }|null
     */
    private static function validatePlan(mixed $document, int $ownerId, string $planId): ?array
    {
        if (!is_array($document) || ($document['plan_id'] ?? null) !== $planId) {
            return null;
        }
        $cast = $document['cast'] ?? null;
        $lines = $document['lines'] ?? null;
        if (!is_array($cast) || !array_is_list($cast) || count($cast) !== 1
            || ($cast[0]['character_id'] ?? null) !== $ownerId
            || !is_array($lines) || !array_is_list($lines) || $lines === [] || count($lines) > self::MAX_LINES) {
            return null;
        }

        $hasAnyScope = array_key_exists('multichat', $document)
            || array_key_exists('conversation_id', $document)
            || array_key_exists('connection_epoch', $document)
            || array_key_exists('nearby', $document);
        $conversationId = null;
        $multichat = null;
        if ($hasAnyScope) {
            $multichat = $document['multichat'] ?? null;
            $conversationId = $document['conversation_id'] ?? null;
            $epoch = $document['connection_epoch'] ?? 0;
            $nearby = $document['nearby'] ?? [];
            if (!in_array($multichat, [1, 2], true)
                || !is_string($conversationId) || !self::isUuid($conversationId)
                || !is_int($epoch) || $epoch < 0
                || !is_array($nearby) || count($nearby) > 40) {
                return null;
            }
        }

        $normalizedLines = [];
        foreach ($lines as $index => $line) {
            if (!is_array($line) || ($line['line'] ?? null) !== $index + 1
                || ($line['speaker_character_id'] ?? null) !== $ownerId
                || !is_string($line['text'] ?? null) || trim($line['text']) === '') {
                return null;
            }
            $normalizedLines[] = ['line' => $index + 1, 'text' => trim($line['text'])];
        }

        return [
            'scoped' => $hasAnyScope,
            'conversationId' => $conversationId,
            'multichat' => $multichat,
            'lines' => $normalizedLines,
        ];
    }

    /**
     * @param list<array<string, mixed>> $events
     * @param array{scoped: bool, conversationId: string|null, multichat: int|null, lines: list<array{line: int, text: string}>} $planMeta
     * @return list<array{eventId: int, gamets: int, gametm: int, text: string}>|null
     */
    private static function matchEventsToLines(array $events, array $planMeta, int $ownerId, ?bool &$hasPlayerListener): ?array
    {
        $hasPlayerListener = false;
        $byOrdinal = [];
        $expectedCount = count($planMeta['lines']);

        foreach ($events as $index => $event) {
            if (($event['dialogue_status'] ?? null) !== 'spoken') {
                return null;
            }
            $metadata = json_decode((string) $event['metadata_raw'], true);
            $payload = json_decode((string) $event['payload_raw'], true);
            $characters = json_decode((string) $event['characters_present_raw'], true);
            if (!is_array($metadata) || !is_array($payload) || !is_array($characters)
                || ($metadata['speech_confirmation'] ?? null) !== 'confirmed') {
                return null;
            }

            if ($planMeta['scoped']) {
                $ordinal = $metadata['scene_line'] ?? null;
                if (($metadata['conversation_id'] ?? null) !== $planMeta['conversationId']
                    || ($metadata['multichat'] ?? null) !== true
                    || !is_int($ordinal) || $ordinal < 1 || $ordinal > $expectedCount
                    || isset($byOrdinal[$ordinal])) {
                    return null;
                }
            } else {
                if (array_key_exists('conversation_id', $metadata)
                    || array_key_exists('multichat', $metadata)
                    || array_key_exists('scene_line', $metadata)) {
                    return null;
                }
                $ordinal = $index + 1;
            }

            $text = is_string($payload['text'] ?? null) ? trim($payload['text']) : '';
            if ($text !== $planMeta['lines'][$ordinal - 1]['text']) {
                return null;
            }

            $speakerFound = false;
            foreach ($characters as $actor) {
                if (!is_array($actor)) {
                    return null;
                }
                $role = $actor['role'] ?? null;
                $isPlayer = !empty($actor['player']) || ($actor['rid'] ?? null) === RuntimeId::PLAYER;
                if ($isPlayer) {
                    if ($role === 'listener') {
                        $hasPlayerListener = true;
                    }
                    continue;
                }
                $actorId = $actor['character_id'] ?? null;
                if (!is_int($actorId) || $actorId !== $ownerId) {
                    return null;
                }
                if ($role === 'speaker') {
                    $speakerFound = true;
                }
            }
            if (!$speakerFound) {
                return null;
            }

            $byOrdinal[$ordinal] = [
                'eventId' => (int) $event['id'],
                'gamets' => (int) $event['gamets'],
                'gametm' => (int) $event['gametm'],
                'text' => $text,
            ];
        }

        if (count($byOrdinal) !== $expectedCount) {
            return null;
        }
        ksort($byOrdinal, SORT_NUMERIC);

        return array_values($byOrdinal);
    }

    /** @return array<string, mixed>|null */
    private function ticket(string $registrationId): ?array
    {
        return $this->context->database()->fetchOne(
            'SELECT registration_id::text AS registration_id, intent_id::text AS intent_id, '
            . 'playthrough_id::text AS playthrough_id, session_id::text AS session_id, '
            . 'control_revision, owner_id, allowed_npc_target_ids::text AS allowed_npc_target_ids_raw, '
            . 'moment_id::text AS moment_id, planner_request_id, director_plan_id::text AS director_plan_id, '
            . 'status, accepted_event_ids::text AS accepted_event_ids_raw, expires_at '
            . 'FROM reflection_registrations WHERE registration_id = ? LIMIT 1',
            [$registrationId]
        );
    }

    private function finish(string $registrationId, string $status): void
    {
        $this->context->database()->execute(
            'UPDATE reflection_registrations SET status = ? '
            . 'WHERE registration_id = ? AND status IN (\'requesting\', \'pending\')',
            [$status, $registrationId]
        );
    }

    /** @return list<int> */
    private static function decodeIntList(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $result = [];
        foreach ($decoded as $item) {
            if (is_int($item) && $item > 0) {
                $result[] = $item;
            }
        }

        return $result;
    }

    private static function expired(mixed $expiresAt): bool
    {
        if (!is_string($expiresAt) || $expiresAt === '') {
            return false;
        }
        try {
            return new DateTimeImmutable($expiresAt) <= new DateTimeImmutable();
        } catch (Throwable) {
            return false;
        }
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID_PATTERN, $value) === 1;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }
}
