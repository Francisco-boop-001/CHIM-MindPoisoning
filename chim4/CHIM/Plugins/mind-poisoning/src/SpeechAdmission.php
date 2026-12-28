<?php

declare(strict_types=1);

namespace DramaLlama\MindPoisoning4;

/** Validates stored spoken dialogue events and resolves eligible opinion owners. */
final class SpeechAdmission
{
    private const MAX_TEXT_BYTES = 4096;
    private const MAX_OVERHEARERS = 4;
    private const PLAYER_RID = '00000014';

    /**
     * @param array<string, mixed> $source NativeBridge::event() output.
     * @param ?string $reason Fixed refusal code when admission returns null.
     * @return array{
     *   eventId: int,
     *   playthroughId: string,
     *   gamets: int,
     *   gametm: int,
     *   speakerId: int|null,
     *   speakerKind: 'npc'|'player',
     *   listenerId: int|null,
     *   listenerKind: 'npc'|'player'|'none',
     *   text: string,
     *   recipients: list<array{ownerId: int, route: 'direct'|'overheard'}>
     * }|null
     */
    public static function admit(array $source, bool $overhearing, ?string &$reason = null): ?array
    {
        $reason = null;
        $eventId = self::positiveInt($source['eventId'] ?? null);
        $playthroughId = $source['playthroughId'] ?? null;
        $gamets = self::nonNegativeInt($source['gamets'] ?? null);
        $gametm = self::nonNegativeInt($source['gametm'] ?? 0);
        $payload = $source['payload'] ?? null;
        $metadata = $source['metadata'] ?? null;
        $characters = $source['charactersPresent'] ?? null;

        if ($eventId === null || !is_string($playthroughId) || $playthroughId === ''
            || $gamets === null || $gametm === null
            || ($source['eventType'] ?? null) !== 'dialogue'
            || !is_array($payload) || !is_array($metadata) || !is_array($characters)) {
            return self::refuse($reason, 'source_shape_invalid');
        }

        if (($source['dialogueStatus'] ?? null) !== 'spoken'
            || ($metadata['speech_confirmation'] ?? null) !== 'confirmed') {
            return self::refuse($reason, 'interrupted_or_unconfirmed');
        }

        if (($metadata['reason'] ?? null) === 'partial' || array_key_exists('projected_speech', $metadata)) {
            return self::refuse($reason, 'projected_speech');
        }

        $text = $payload['text'] ?? null;
        if (!is_string($text) || trim($text) === '' || strlen($text) > self::MAX_TEXT_BYTES || preg_match('//u', $text) !== 1) {
            return self::refuse($reason, 'utterance_invalid');
        }

        $request = is_array($source['request'] ?? null) ? $source['request'] : null;
        $requestPayload = is_array($source['requestPayload'] ?? null) ? $source['requestPayload'] : null;
        $speakerRoles = self::parseRoles($characters);
        if ($speakerRoles === null) {
            return self::refuse($reason, 'speaker_listener_invalid');
        }
        [$speaker, $listener, $presentNpcIds] = $speakerRoles;

        // Exclude Player-origin plugin turns and compliance=obey inputs.
        if ($speaker['kind'] === 'player') {
            $inputMode = $request['inputMode'] ?? ($requestPayload['dialogue']['input_mode'] ?? null);
            $requestType = $request['type'] ?? ($requestPayload['type'] ?? null);
            $compliance = $requestPayload['compliance'] ?? ($metadata['compliance'] ?? null);
            if ($requestType === 'plugin_turn' || $inputMode === 'plugin_turn' || $compliance === 'obey') {
                return self::refuse($reason, 'turn_kind_excluded');
            }
        }

        // Core's SentimentWorker owns ordinary NPC-to-Player dialogue.
        if ($speaker['kind'] === 'npc' && $listener !== null && $listener['kind'] === 'player') {
            return self::refuse($reason, 'player_listener_out_of_scope');
        }

        $recipients = [];
        $seen = [];
        if ($listener !== null && $listener['kind'] === 'npc' && $listener['characterId'] !== $speaker['characterId']) {
            $recipients[] = ['ownerId' => $listener['characterId'], 'route' => 'direct'];
            $seen[$listener['characterId']] = true;
        }
        if ($overhearing) {
            $overheardCount = 0;
            foreach ($presentNpcIds as $npcId) {
                if ($npcId === $speaker['characterId'] || isset($seen[$npcId])) {
                    continue;
                }
                $recipients[] = ['ownerId' => $npcId, 'route' => 'overheard'];
                $seen[$npcId] = true;
                $overheardCount++;
                if ($overheardCount >= self::MAX_OVERHEARERS) {
                    break;
                }
            }
        }

        if ($recipients === []) {
            return self::refuse($reason, 'no_pairs');
        }

        return [
            'eventId' => $eventId,
            'playthroughId' => $playthroughId,
            'gamets' => $gamets,
            'gametm' => $gametm,
            'speakerId' => $speaker['characterId'],
            'speakerKind' => $speaker['kind'],
            'listenerId' => $listener['characterId'] ?? null,
            'listenerKind' => $listener['kind'] ?? 'none',
            'text' => $text,
            'recipients' => $recipients,
        ];
    }

    /**
     * @param list<mixed> $characters
     * @return array{
     *   0: array{kind: 'npc'|'player', characterId: int|null},
     *   1: array{kind: 'npc'|'player', characterId: int|null}|null,
     *   2: list<int>
     * }|null
     */
    private static function parseRoles(array $characters): ?array
    {
        $speakers = [];
        $listeners = [];
        $presentNpcIds = [];

        foreach ($characters as $entry) {
            if (!is_array($entry)) {
                return null;
            }
            $role = $entry['role'] ?? null;
            $isPlayer = !empty($entry['player']) || ($entry['rid'] ?? null) === self::PLAYER_RID;
            $characterId = self::positiveInt($entry['character_id'] ?? null);

            if ($role === 'speaker') {
                $actor = self::actorFromEntry($isPlayer, $characterId);
                if ($actor === null) {
                    return null;
                }
                $speakers[] = $actor;
            } elseif ($role === 'listener') {
                $actor = self::actorFromEntry($isPlayer, $characterId);
                if ($actor === null) {
                    return null;
                }
                $listeners[] = $actor;
            } elseif ($role === 'present' && !$isPlayer && $characterId !== null) {
                $presentNpcIds[$characterId] = true;
            }
        }

        if (count($speakers) !== 1 || count($listeners) > 1) {
            return null;
        }

        return [$speakers[0], $listeners[0] ?? null, array_keys($presentNpcIds)];
    }

    /** @return array{kind: 'npc'|'player', characterId: int|null}|null */
    private static function actorFromEntry(bool $isPlayer, ?int $characterId): ?array
    {
        if ($isPlayer) {
            return ['kind' => 'player', 'characterId' => null];
        }
        if ($characterId !== null) {
            return ['kind' => 'npc', 'characterId' => $characterId];
        }

        return null;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1) {
            $parsed = (int) $value;
            return $parsed > 0 ? $parsed : null;
        }

        return null;
    }

    private static function nonNegativeInt(mixed $value): ?int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /** @return null */
    private static function refuse(?string &$reason, string $code): mixed
    {
        $reason = $code;
        return null;
    }
}
