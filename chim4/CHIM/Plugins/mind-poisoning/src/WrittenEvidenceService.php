<?php
declare(strict_types=1);

namespace MindPoisoning;

use Chim\Managers\PluginManager\Api\PluginContext;
use RuntimeException;

/**
 * The `written_evidence` service (version 1): one NPC read one letter, so its opinions of the claimed sender and of
 * the people the letter names may change. It replaces the CHIM (Legacy) written-evidence API v1, whose producer was
 * Sealed Fates; here the producer hands over the written_evidence_v1 envelope directly, since plugin PHP is trusted.
 *
 * submit() checks the envelope and claims it; the evaluate worker checks the exposure event and makes the model
 * call. The letter body is kept only until the worker finishes. The contract is SERVICES.md.
 */
final class WrittenEvidenceService
{
    public const VERSION = 1;
    public const ENVELOPE = 'written_evidence_v1';
    public const MAX_BODY_CODEPOINTS = 2000;
    public const MAX_BODY_BYTES = 8000;
    public const MAX_ATTACHMENTS = 16;
    // Sealed Fates' service and its gift check, as the Sealed Fates CHIM port defines them.
    public const GIFT_PROVIDER = 'chim-sealed-fates';
    public const GIFT_SERVICE = 'written_evidence';

    private const KEYS = ['attachments', 'body', 'document_id', 'event_id', 'playthrough_id', 'recipient_id', 'schema', 'sender'];

    public function __construct(private readonly PluginContext $context)
    {
    }

    public function version(): int
    {
        return self::VERSION;
    }

    /**
     * @return array{version: int, envelope: string, max_body_codepoints: int, max_body_bytes: int, max_attachments: int, recipient_only: bool, gift_proof: string}
     */
    public function capability(): array
    {
        return [
            'version' => self::VERSION,
            'envelope' => self::ENVELOPE,
            'max_body_codepoints' => self::MAX_BODY_CODEPOINTS,
            'max_body_bytes' => self::MAX_BODY_BYTES,
            'max_attachments' => self::MAX_ATTACHMENTS,
            'recipient_only' => true,
            'gift_proof' => self::GIFT_PROVIDER . ':' . self::GIFT_SERVICE . '.confirmedPlayerGift',
        ];
    }

    /**
     * Claims one letter exposure for judgment. Never throws for bad input; a repeat returns the existing claim.
     *
     * @param array<string, mixed> $envelope
     * @return array{status: string, reason: string|null, evidence_id: string|null}
     */
    public function submit(array $envelope): array
    {
        $reason = self::invalidReason($envelope);
        if ($reason !== null) {
            return self::answer('invalid', $reason, null);
        }
        $playthroughId = $envelope['playthrough_id'];
        $documentId = $envelope['document_id'];
        $id = "w:{$playthroughId}:{$documentId}";
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null || $playthrough['id'] !== $playthroughId) {
            return self::answer('invalid', 'scope_stale', null);
        }
        if ($this->context->setting('enabled') !== true) {
            return self::answer('skipped', 'plugin_paused', null);
        }
        $existing = $this->existingClaim($envelope, $id);
        if ($existing !== null) {
            return $existing;
        }
        $recipient = $this->context->core()->npcs()->get($envelope['recipient_id']);
        if ($recipient === null) {
            return self::answer('invalid', 'recipient_unmatched', null);
        }
        $sender = $envelope['sender'];
        $senderId = $sender['kind'] === 'npc' ? $sender['id'] : null;
        $senderName = match ($sender['kind']) {
            'player' => (string) $this->context->core()->player()->summary()['name'],
            'npc' => (string) ($this->context->core()->npcs()->get($sender['id'])['name'] ?? ''),
            default => $sender['name'],
        };
        if ($senderName === '' || $senderId === $envelope['recipient_id']) {
            return self::answer('invalid', 'sender_unmatched', null);
        }

        $database = $this->context->database();
        try {
            $database->transactional(function () use ($database, $envelope, $playthrough, $recipient, $senderId, $senderName): void {
                $bound = $database->execute(
                    'INSERT INTO ' . $database->table('written_documents')
                        . ' (playthrough_id, document_id, event_id, recipient_id, gamets) VALUES (?, ?, ?, ?, ?) ON CONFLICT DO NOTHING',
                    [$envelope['playthrough_id'], $envelope['document_id'], $envelope['event_id'], $envelope['recipient_id'], $playthrough['gamets']],
                );
                $claimed = $bound !== 1 ? 0 : $database->execute(
                    'INSERT INTO ' . $database->table('evaluations')
                        . ' (event_id, listener_id, playthrough_id, gamets, source_kind, speaker_id, speaker_name, listener_name, listener_role, ref, job)'
                        . " VALUES (?, ?, ?, ?, 'written', ?, ?, ?, 'recipient', ?, CAST(? AS jsonb)) ON CONFLICT (event_id, listener_id) DO NOTHING",
                    [
                        $envelope['event_id'], $envelope['recipient_id'], $envelope['playthrough_id'], $playthrough['gamets'],
                        $senderId, $senderName, $recipient['name'], $envelope['document_id'],
                        json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    ],
                );
                if ($claimed !== 1) {
                    throw new RuntimeException('document_identity_conflict');
                }
            });
        } catch (RuntimeException $refused) {
            if ($refused->getMessage() !== 'document_identity_conflict') {
                throw $refused;
            }

            // An identical submit running at the same time may have bound the document first.
            return $this->existingClaim($envelope, $id) ?? self::answer('invalid', 'document_identity_conflict', null);
        }
        $this->context->wakeWorker(EvaluateWorker::NAME);

        return self::answer('queued', null, $id);
    }

    /**
     * Returns how a submitted letter ended, or status unknown.
     *
     * @return array{status: string, reason: string|null, changes: list<array<string, mixed>>}
     */
    public function status(string $playthroughId, string $documentId): array
    {
        $database = $this->context->database();
        $bound = $database->fetchOne(
            'SELECT event_id, recipient_id FROM ' . $database->table('written_documents') . ' WHERE playthrough_id = ? AND document_id = ?',
            [$playthroughId, $documentId],
        );
        $row = $bound === null ? null : $this->row($playthroughId, (int) $bound['event_id'], (int) $bound['recipient_id']);
        if ($row === null) {
            return ['status' => 'unknown', 'reason' => null, 'changes' => []];
        }

        return [
            'status' => ReflectionService::contractStatus((string) $row['status']),
            'reason' => $row['reason'],
            'changes' => ReflectionService::changes((string) $row['judgments']),
        ];
    }

    /**
     * Returns the answer for a document already bound: the same event and recipient get the existing claim, another
     * one document_identity_conflict. Null when the document is not bound yet.
     *
     * @param array<string, mixed> $envelope
     * @return array{status: string, reason: string|null, evidence_id: string|null}|null
     */
    private function existingClaim(array $envelope, string $id): ?array
    {
        $database = $this->context->database();
        $bound = $database->fetchOne(
            'SELECT event_id, recipient_id FROM ' . $database->table('written_documents') . ' WHERE playthrough_id = ? AND document_id = ?',
            [$envelope['playthrough_id'], $envelope['document_id']],
        );
        if ($bound === null) {
            return null;
        }
        if ((int) $bound['event_id'] !== $envelope['event_id'] || (int) $bound['recipient_id'] !== $envelope['recipient_id']) {
            return self::answer('invalid', 'document_identity_conflict', null);
        }
        $row = $this->row($envelope['playthrough_id'], $envelope['event_id'], $envelope['recipient_id']);

        return self::answer(ReflectionService::contractStatus((string) ($row['status'] ?? 'unknown')), $row['reason'] ?? null, $id);
    }

    /**
     * @return array{status: string, reason: string|null, evidence_id: string|null}
     */
    private static function answer(string $status, ?string $reason, ?string $id): array
    {
        return ['status' => $status, 'reason' => $reason, 'evidence_id' => $id];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(string $playthroughId, int $eventId, int $recipientId): ?array
    {
        $database = $this->context->database();

        return $database->fetchOne(
            'SELECT status, reason, judgments FROM ' . $database->table('evaluations')
                . " WHERE event_id = ? AND listener_id = ? AND playthrough_id = ? AND source_kind = 'written'",
            [$eventId, $recipientId, $playthroughId],
        );
    }

    /**
     * Returns the fixed reason an envelope is refused, or null when its shape is exact.
     *
     * @param array<string, mixed> $envelope
     */
    private static function invalidReason(array $envelope): ?string
    {
        $keys = array_keys($envelope);
        sort($keys);
        if ($keys !== self::KEYS || $envelope['schema'] !== self::ENVELOPE) {
            return 'envelope_invalid';
        }
        if (
            !is_string($envelope['document_id'])
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $envelope['document_id']) !== 1
        ) {
            return 'document_id_invalid';
        }
        if (
            !is_string($envelope['playthrough_id']) || preg_match('/\A[A-Za-z0-9-]{1,128}\z/', $envelope['playthrough_id']) !== 1
            || !is_int($envelope['event_id']) || $envelope['event_id'] < 1
            || !is_int($envelope['recipient_id']) || $envelope['recipient_id'] < 1
        ) {
            return 'envelope_invalid';
        }
        $sender = $envelope['sender'];
        $senderValid = is_array($sender) && match ($sender['kind'] ?? null) {
            'player' => array_keys($sender) === ['kind'],
            'npc' => count($sender) === 2 && is_int($sender['id'] ?? null) && $sender['id'] > 0,
            'unknown' => count($sender) === 2 && self::validName($sender['name'] ?? null),
            default => false,
        };
        if (!$senderValid) {
            return 'sender_invalid';
        }
        $body = $envelope['body'];
        if (
            !is_string($body) || trim($body) === '' || preg_match('//u', $body) !== 1 || str_contains($body, "\0")
            || strlen($body) > self::MAX_BODY_BYTES || mb_strlen($body, 'UTF-8') > self::MAX_BODY_CODEPOINTS
        ) {
            return 'body_invalid';
        }
        $attachments = $envelope['attachments'];
        if (!is_array($attachments) || !array_is_list($attachments) || count($attachments) > self::MAX_ATTACHMENTS) {
            return 'attachments_invalid';
        }
        // Sealed Fates' attachment shape: {form_id, quantity}, plus an optional display name.
        foreach ($attachments as $attachment) {
            $keys = is_array($attachment) ? array_keys($attachment) : [];
            sort($keys);
            if (
                ($keys !== ['form_id', 'quantity'] && $keys !== ['form_id', 'name', 'quantity'])
                || !self::validName($attachment['form_id'], 300)
                || (isset($attachment['name']) && !self::validName($attachment['name']))
                || !is_int($attachment['quantity']) || $attachment['quantity'] < 1 || $attachment['quantity'] > 1000000
            ) {
                return 'attachments_invalid';
            }
        }

        return null;
    }

    private static function validName(mixed $name, int $maxLength = 128): bool
    {
        return is_string($name) && trim($name) === $name && $name !== '' && preg_match('//u', $name) === 1
            && mb_strlen($name, 'UTF-8') <= $maxLength && preg_match('/\p{Cc}/u', $name) !== 1;
    }
}
