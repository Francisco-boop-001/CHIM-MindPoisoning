<?php
declare(strict_types=1);

namespace MindPoisoning;

use JsonException;
use UnexpectedValueException;

/**
 * Checks the model's answer strictly, as CHIM (Legacy) parseJudgments() did: one judgment for every listener and
 * candidate, a delta from -5 to +5, zero for a person the line does not mention, and evidence quoted exactly from
 * the line. Any broken judgment refuses the whole answer, so nothing half-valid is applied.
 */
final class JudgmentParser
{
    /**
     * Returns the judgments by listener id, then subject token.
     *
     * @param array<int, array{subjects: array<string, array{name: string, id: int|null}>, types: array<string, string>}> $recipients
     * @return array<int, array<string, array{delta: int, reason: string, evidence: string, type_to: string|null}>>
     * @throws UnexpectedValueException With a fixed reason code as its message.
     */
    public static function parse(string $response, array $recipients, string $utterance, bool $typeChanges): array
    {
        if (strlen($response) > 32768) {
            throw new UnexpectedValueException('response_too_large');
        }
        $response = trim($response);
        if (preg_match('/\A```(?:json)?\r?\n([\s\S]*?)\r?\n```\z/', $response, $fenced) === 1) {
            $response = $fenced[1];
        }
        try {
            $decoded = json_decode($response, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new UnexpectedValueException('response_json_invalid');
        }
        $expected = array_sum(array_map(static fn (array $recipient): int => count($recipient['subjects']), $recipients));
        if (
            !is_array($decoded) || array_is_list($decoded) || array_keys($decoded) !== ['judgments']
            || !is_array($decoded['judgments']) || !array_is_list($decoded['judgments'])
            || count($decoded['judgments']) !== $expected
        ) {
            throw new UnexpectedValueException('response_schema_invalid');
        }

        $parsed = [];
        foreach ($decoded['judgments'] as $judgment) {
            $keys = is_array($judgment) ? array_keys($judgment) : [];
            sort($keys, SORT_STRING);
            $base = ['delta', 'evidence', 'listener_id', 'reason', 'subject', 'subject_mentioned'];
            $withType = ['delta', 'evidence', 'listener_id', 'reason', 'subject', 'subject_mentioned', 'type_change'];
            if ($keys !== $base && $keys !== $withType) {
                throw new UnexpectedValueException('judgment_schema_invalid');
            }
            $listenerId = $judgment['listener_id'];
            $token = $judgment['subject'];
            if (
                !is_int($listenerId) || !isset($recipients[$listenerId])
                || !is_string($token) || !isset($recipients[$listenerId]['subjects'][$token])
                || isset($parsed[$listenerId][$token])
            ) {
                throw new UnexpectedValueException('judgment_subject_invalid');
            }
            $delta = $judgment['delta'];
            $mentioned = $judgment['subject_mentioned'];
            $reason = $judgment['reason'];
            $evidence = $judgment['evidence'];
            $typeChange = $judgment['type_change'] ?? null;
            if (!is_int($delta) || $delta < -5 || $delta > 5) {
                throw new UnexpectedValueException('judgment_delta_invalid');
            }
            if (!is_bool($mentioned) || (!$mentioned && $delta !== 0)) {
                throw new UnexpectedValueException('judgment_mention_invalid');
            }
            if (!is_string($reason) || trim($reason) === '' || strlen($reason) > 600 || preg_match('//u', $reason) !== 1) {
                throw new UnexpectedValueException('judgment_reason_invalid');
            }
            // An unmentioned name with no change may leave evidence empty, so one stray match keeps the rest valid.
            $blankNoOp = $evidence === '' && !$mentioned && $delta === 0 && $typeChange === null;
            if (
                !$blankNoOp
                && (!is_string($evidence) || trim($evidence) === '' || strlen($evidence) > 600
                    || preg_match('//u', $evidence) !== 1 || !str_contains($utterance, $evidence))
            ) {
                throw new UnexpectedValueException('judgment_evidence_invalid');
            }
            $parsed[$listenerId][$token] = [
                'delta' => $delta,
                'reason' => $reason,
                'evidence' => (string) $evidence,
                'type_to' => $typeChanges && $typeChange !== null
                    ? self::typeChange($typeChange, $mentioned, $recipients[$listenerId]['types'][$token] ?? 'neutral')
                    : null,
            ];
        }

        return $parsed;
    }

    /**
     * Returns the new type of a valid type change, or null when it keeps the current type.
     */
    private static function typeChange(mixed $change, bool $mentioned, string $current): ?string
    {
        if (
            !is_array($change) || array_is_list($change)
            || (array_keys($change) !== ['from', 'to'] && array_keys($change) !== ['to', 'from'])
            || !is_string($change['from']) || !is_string($change['to']) || !$mentioned
        ) {
            throw new UnexpectedValueException('judgment_type_change_invalid');
        }
        $from = strtolower(trim($change['from']));
        $to = strtolower(trim($change['to']));
        if ($from !== $current || !in_array($to, OpinionStore::TYPES, true)) {
            throw new UnexpectedValueException('judgment_type_change_invalid');
        }

        return $to === $current ? null : $to;
    }
}
