<?php

declare(strict_types=1);

namespace DramaLlama\MindPoisoning4;

/**
 * Resolves actor identities and original-text evidence spans for native judgment callers.
 */
final class Policy
{
    public const MAX_CANDIDATES = 8;
    public const MAX_EVIDENCE_BYTES = 600;

    private const PLAYER_RESERVATION_ID = 0;
    private const AMBIGUOUS_RESERVATION_ID = -1;

    private const TITLES = [
        'captain', 'chief', 'commander', 'count', 'doctor', 'general', 'guard', 'housecarl', 'jarl',
        'king', 'lady', 'lord', 'madam', 'master', 'miss', 'mister', 'mrs', 'priest', 'queen', 'sir', 'thane',
    ];
    private const ARTICLES = ['a', 'an', 'the'];

    /** @return list<array{subjectId: int, name: string}> */
    public static function subjects(string $text, array $catalog, array $excludedIds = [], array $playerNames = []): array
    {
        return array_map(
            static fn (array $row): array => ['subjectId' => $row['subjectId'], 'name' => $row['name']],
            self::subjectSpans($text, $catalog, $excludedIds, $playerNames)
        );
    }

    /** @return list<array{targetKind: 'npc'|'player', targetCharacterId: int|null, name: string, spans: list<array{offset: int, length: int}>}> */
    public static function subjectTargets(string $text, array $catalog, array $excludedIds = [], array $playerNames = []): array
    {
        $targets = [];
        foreach (self::subjectSpans($text, $catalog, $excludedIds, $playerNames) as $row) {
            $targets[] = [
                'targetKind' => 'npc',
                'targetCharacterId' => $row['subjectId'],
                'name' => $row['name'],
                'spans' => $row['spans'],
            ];
        }
        $player = self::playerSubjectSpans($text, $catalog, $playerNames);
        if ($player !== null) {
            $targets[] = $player;
        }
        usort($targets, static function (array $left, array $right): int {
            $leftStart = $left['spans'][0]['offset'];
            $rightStart = $right['spans'][0]['offset'];
            return ($leftStart <=> $rightStart)
                ?: (($left['targetCharacterId'] ?? PHP_INT_MAX) <=> ($right['targetCharacterId'] ?? PHP_INT_MAX));
        });

        return $targets;
    }

    /** @return array<int, string> Canonical display labels safe for private owner-only context. */
    public static function unambiguousDisplayNames(array $catalog, array $playerNames = [], int $maxBytes = 80): array
    {
        if ($maxBytes < 1 || count($catalog) > 4096) {
            return [];
        }

        $rows = [];
        $aliasOwners = [];
        $displayOwners = [];
        $playerKeys = self::playerNameKeys($playerNames);

        foreach ($catalog as $row) {
            if (!is_array($row) || !is_int($row['characterId'] ?? null) || $row['characterId'] < 1
                || !is_string($row['name'] ?? null) || trim($row['name']) === '' || !self::utf8($row['name'])) {
                continue;
            }
            $id = $row['characterId'];
            $name = trim(preg_replace('/\s+/u', ' ', $row['name']) ?? '');
            $display = self::cut($name, $maxBytes);
            if ($display === '') {
                continue;
            }
            $identity = self::identityKeys($name);
            $keys = $identity['keys'];
            $displayKey = self::nameKey($display);
            $rows[$id] = [
                'name' => $display,
                'keys' => $keys,
                'fullKey' => $identity['fullKey'],
                'firstKey' => $identity['firstKey'],
                'displayKey' => $displayKey,
            ];
            $displayOwners[$displayKey][$id] = true;
            foreach ($keys as $key) {
                $aliasOwners[$key][$id] = true;
            }
        }

        $safe = [];
        foreach ($rows as $id => $row) {
            $ambiguous = count($displayOwners[$row['displayKey']] ?? []) !== 1
                || (isset($aliasOwners[$row['displayKey']])
                    && count($aliasOwners[$row['displayKey']]) > (isset($aliasOwners[$row['displayKey']][$id]) ? 1 : 0))
                || count($aliasOwners[$row['fullKey']] ?? []) !== 1
                || isset($playerKeys[$row['displayKey']])
                || self::playerNameConflict($row['fullKey'], $row['firstKey'], $playerKeys);
            if (!$ambiguous) {
                $safe[$id] = $row['name'];
            }
        }
        return $safe;
    }

    /**
     * Finds unambiguous canonical names and aliases in the original speech.
     * Each span is a UTF-8 byte offset/length into this exact text, never a display-truncated copy.
     *
     * @return list<array{subjectId: int, name: string, spans: list<array{offset: int, length: int}>}>
     */
    public static function subjectSpans(string $text, array $catalog, array $excludedIds = [], array $playerNames = []): array
    {
        if ($text === '' || strlen($text) > 4096 || !self::utf8($text)) {
            return [];
        }

        $excluded = array_fill_keys(array_filter($excludedIds, static fn (mixed $id): bool => is_int($id) && $id > 0), true);
        $playerKeys = self::playerNameKeys($playerNames);
        $rows = [];
        $aliasCounts = [];
        foreach ($catalog as $row) {
            if (!is_array($row) || !is_int($row['characterId'] ?? null) || $row['characterId'] < 1
                || !is_string($row['name'] ?? null) || trim($row['name']) === '' || !self::utf8($row['name'])) {
                continue;
            }
            $name = trim($row['name']);
            $identity = self::identityKeys($name);
            $rows[] = [$row['characterId'], $name, $identity['first'], $identity['fullKey'], $identity['firstKey']];
            foreach ($identity['keys'] as $key) {
                $aliasCounts[$key] = ($aliasCounts[$key] ?? 0) + 1;
            }
        }

        $fullAtStart = [];
        foreach ($rows as [$id, $name]) {
            foreach (self::nameSpans($text, $name) as $span) {
                self::recordFullSpan($fullAtStart, $span, $id);
            }
        }
        foreach ($playerNames as $playerName) {
            if (!is_string($playerName) || trim($playerName) === '' || !self::utf8($playerName)) {
                continue;
            }
            $playerName = trim($playerName);
            foreach (self::nameSpans($text, $playerName) as $span) {
                self::recordFullSpan($fullAtStart, $span, self::PLAYER_RESERVATION_ID);
            }
        }
        $reservations = self::reservationIndex(strlen($text), self::fullNameRegions($fullAtStart));

        $found = [];
        foreach ($rows as [$id, $name, $first, $fullKey, $firstKey]) {
            if (isset($excluded[$id])) {
                continue;
            }
            if (self::playerNameConflict($fullKey, $firstKey, $playerKeys)) {
                continue;
            }

            $spans = [];
            if (($aliasCounts[$fullKey] ?? 0) === 1) {
                $spans = [...$spans, ...self::nameSpans($text, $name)];
            }
            if ($firstKey !== $fullKey && !self::isAliasStopword($firstKey)
                && self::nameLength($firstKey) >= 3 && ($aliasCounts[$firstKey] ?? 0) === 1) {
                $spans = [...$spans, ...self::nameSpans($text, $first)];
            }
            $spans = array_values(array_filter($spans, static fn (array $span): bool => self::spanIsOwned($reservations, $id, $span)));
            if ($spans !== []) {
                $unique = [];
                foreach ($spans as $span) {
                    $unique[$span['offset'] . ':' . $span['length']] = $span;
                }
                $spans = array_values($unique);
                usort($spans, static fn (array $a, array $b): int => ($a['offset'] <=> $b['offset']) ?: ($a['length'] <=> $b['length']));
                $found[$id] = ['subjectId' => $id, 'name' => $name, 'spans' => $spans];
            }
        }

        ksort($found, SORT_NUMERIC);
        return array_values($found);
    }

    /** @return array{targetKind: 'player', targetCharacterId: null, name: string, spans: list<array{offset: int, length: int}>}|null */
    private static function playerSubjectSpans(string $text, array $catalog, array $playerNames): ?array
    {
        if ($text === '' || strlen($text) > 4096 || !self::utf8($text)) {
            return null;
        }

        $npcAliases = [];
        $fullAtStart = [];
        foreach ($catalog as $row) {
            if (!is_array($row) || !is_int($row['characterId'] ?? null) || $row['characterId'] < 1
                || !is_string($row['name'] ?? null) || trim($row['name']) === '' || !self::utf8($row['name'])) {
                continue;
            }
            $name = trim($row['name']);
            foreach (self::identityKeys($name)['keys'] as $key) {
                $npcAliases[$key] = true;
            }
            foreach (self::nameSpans($text, $name) as $span) {
                self::recordFullSpan($fullAtStart, $span, $row['characterId']);
            }
        }

        $seenNames = [];
        $playerMatches = [];
        foreach ($playerNames as $playerName) {
            if (!is_string($playerName) || trim($playerName) === '' || !self::utf8($playerName)) {
                continue;
            }
            $playerName = trim($playerName);
            $key = self::nameKey($playerName);
            if ($key === '' || isset($seenNames[$key]) || isset($npcAliases[$key])) {
                continue;
            }
            $seenNames[$key] = true;
            $matches = self::nameSpans($text, $playerName);
            if ($matches === []) {
                continue;
            }
            foreach ($matches as $span) {
                self::recordFullSpan($fullAtStart, $span, self::PLAYER_RESERVATION_ID);
            }
            $playerMatches[] = ['name' => $playerName, 'spans' => $matches];
        }

        if ($playerMatches === []) {
            return null;
        }

        $reservations = self::reservationIndex(strlen($text), self::fullNameRegions($fullAtStart));
        $displayName = null;
        $spans = [];
        foreach ($playerMatches as $match) {
            $owned = array_values(array_filter(
                $match['spans'],
                static fn (array $span): bool => self::spanIsOwned($reservations, self::PLAYER_RESERVATION_ID, $span)
            ));
            if ($owned === []) {
                continue;
            }
            $displayName ??= $match['name'];
            $spans = [...$spans, ...$owned];
        }
        if ($displayName === null || $spans === []) {
            return null;
        }

        $unique = [];
        foreach ($spans as $span) {
            $unique[$span['offset'] . ':' . $span['length']] = $span;
        }
        $spans = array_values($unique);
        usort($spans, static fn (array $left, array $right): int => ($left['offset'] <=> $right['offset']) ?: ($left['length'] <=> $right['length']));

        return ['targetKind' => 'player', 'targetCharacterId' => null, 'name' => $displayName, 'spans' => $spans];
    }

    /** Keep only the longest full-name claim at each byte start; an equal foreign ID makes that start ambiguous. */
    private static function recordFullSpan(array &$fullAtStart, array $span, int $ownerId): void
    {
        $start = $span['offset'];
        $length = $span['length'];
        $current = $fullAtStart[$start] ?? null;
        if (!is_array($current) || $length > $current['length']) {
            $fullAtStart[$start] = ['length' => $length, 'ownerId' => $ownerId, 'ambiguous' => false];
            return;
        }
        if ($length === $current['length'] && !$current['ambiguous'] && $current['ownerId'] !== $ownerId) {
            $fullAtStart[$start] = ['length' => $length, 'ownerId' => self::AMBIGUOUS_RESERVATION_ID, 'ambiguous' => true];
        }
    }

    /** @return list<array{start: int, end: int, ownerId: int, ambiguous: bool}> */
    private static function fullNameRegions(array $fullAtStart): array
    {
        if ($fullAtStart === []) {
            return [];
        }
        ksort($fullAtStart, SORT_NUMERIC);
        $regions = [];
        $current = null;
        foreach ($fullAtStart as $start => $span) {
            $next = [
                'start' => (int) $start,
                'end' => (int) $start + $span['length'],
                'ownerId' => $span['ownerId'],
                'ambiguous' => $span['ambiguous'],
            ];
            if (is_array($current) && $next['start'] < $current['end']) {
                if ($next['end'] <= $current['end']) {
                    continue;
                }
                if ($current['ambiguous'] || $next['ambiguous'] || $current['ownerId'] !== $next['ownerId']) {
                    $current['ownerId'] = self::AMBIGUOUS_RESERVATION_ID;
                    $current['ambiguous'] = true;
                }
                $current['end'] = $next['end'];
                continue;
            }
            if (is_array($current)) {
                $regions[] = $current;
            }
            $current = $next;
        }
        if (is_array($current)) {
            $regions[] = $current;
        }
        return $regions;
    }

    /**
     * Build a byte-position segment tree. Uncovered bytes use neutral extrema; a range query detects any
     * foreign or ambiguous reservation when its covered minimum/maximum cannot both equal the candidate ID.
     *
     * @param list<array{start: int, end: int, ownerId: int, ambiguous: bool}> $regions
     * @return array{size: int, minimum: list<int>, maximum: list<int>}
     */
    private static function reservationIndex(int $textBytes, array $regions): array
    {
        $size = 1;
        while ($size < max(1, $textBytes)) {
            $size <<= 1;
        }
        $minimum = array_fill(0, $size * 2, PHP_INT_MAX);
        $maximum = array_fill(0, $size * 2, PHP_INT_MIN);
        foreach ($regions as $region) {
            $owner = $region['ambiguous'] ? self::AMBIGUOUS_RESERVATION_ID : $region['ownerId'];
            for ($position = $region['start']; $position < $region['end']; $position++) {
                $minimum[$size + $position] = $owner;
                $maximum[$size + $position] = $owner;
            }
        }
        for ($node = $size - 1; $node > 0; $node--) {
            $minimum[$node] = min($minimum[$node * 2], $minimum[$node * 2 + 1]);
            $maximum[$node] = max($maximum[$node * 2], $maximum[$node * 2 + 1]);
        }
        return ['size' => $size, 'minimum' => $minimum, 'maximum' => $maximum];
    }

    /** Query the candidate's half-open byte range without comparing it to every catalog interval. */
    private static function spanIsOwned(array $index, int $ownerId, array $span): bool
    {
        $start = $span['offset'];
        $end = $start + $span['length'];
        $left = $index['size'] + $start;
        $right = $index['size'] + $end;
        $minimum = PHP_INT_MAX;
        $maximum = PHP_INT_MIN;
        while ($left < $right) {
            if (($left & 1) === 1) {
                $minimum = min($minimum, $index['minimum'][$left]);
                $maximum = max($maximum, $index['maximum'][$left]);
                $left++;
            }
            if (($right & 1) === 1) {
                $right--;
                $minimum = min($minimum, $index['minimum'][$right]);
                $maximum = max($maximum, $index['maximum'][$right]);
            }
            $left >>= 1;
            $right >>= 1;
        }
        return $minimum === PHP_INT_MAX || ($minimum === $ownerId && $maximum === $ownerId);
    }

    /**
     * Confirms that every exact occurrence of the quote contains a complete subject span from the original text.
     * This refuses a quote that is complete in one place but cropped from a different name elsewhere.
     *
     * @param list<array{offset: int, length: int}> $spans From subjectSpans() for one subject.
     */
    public static function evidenceCoversSubject(string $speech, string $evidence, array $spans): bool
    {
        if ($speech === '' || $evidence === '' || strlen($speech) > 4096 || strlen($evidence) > self::MAX_EVIDENCE_BYTES
            || !self::utf8($speech) || !self::utf8($evidence) || $spans === []) {
            return false;
        }

        $validSpans = [];
        foreach ($spans as $span) {
            if (!is_array($span) || !is_int($span['offset'] ?? null) || !is_int($span['length'] ?? null)
                || $span['offset'] < 0 || $span['length'] < 1 || $span['offset'] + $span['length'] > strlen($speech)) {
                return false;
            }
            $nameSpan = substr($speech, $span['offset'], $span['length']);
            $before = substr($speech, 0, $span['offset']);
            $after = substr($speech, $span['offset'] + $span['length']);
            if (!self::utf8($nameSpan) || !self::utf8($before) || !self::utf8($after)
                || preg_match('/[\p{L}\p{M}\p{N}]\z/u', $before) === 1
                || preg_match('/\A[\p{L}\p{M}\p{N}]/u', $after) === 1) {
                return false;
            }
            $validSpans[] = [$span['offset'], $span['offset'] + $span['length']];
        }

        $found = false;
        $offset = 0;
        $quoteLength = strlen($evidence);
        while (($start = strpos($speech, $evidence, $offset)) !== false) {
            $found = true;
            $end = $start + $quoteLength;
            $covered = false;
            foreach ($validSpans as [$spanStart, $spanEnd]) {
                if ($spanStart >= $start && $spanEnd <= $end) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                return false;
            }
            $offset = $start + 1;
        }

        return $found;
    }

    /** @return list<array{offset: int, length: int}> */
    private static function nameSpans(string $text, string $name): array
    {
        if ($name === '' || !self::utf8($name)) {
            return [];
        }
        $tokens = preg_split('/\s+/u', trim($name));
        if (!is_array($tokens)) {
            return [];
        }
        $tokens = array_values(array_filter($tokens, static fn (string $token): bool => $token !== ''));
        if ($tokens === [] || self::nameLength(implode(' ', $tokens)) > self::nameLength($text)) {
            return [];
        }
        $literalPattern = implode('\\s+', array_map(static fn (string $token): string => preg_quote($token, '/'), $tokens));
        $pattern = '/(?=(?<![\p{L}\p{M}\p{N}])(' . $literalPattern . ')(?![\p{L}\p{M}\p{N}]))/iu';
        $count = preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
        if (!is_int($count) || $count < 1 || !isset($matches[1])) {
            return [];
        }

        $spans = [];
        foreach ($matches[1] as [$matchedText, $offset]) {
            if (is_string($matchedText) && is_int($offset)) {
                $spans[] = ['offset' => $offset, 'length' => strlen($matchedText)];
            }
        }
        return $spans;
    }

    private static function nameKey(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        return mb_convert_case($name, MB_CASE_FOLD_SIMPLE, 'UTF-8');
    }

    /** @return array{first: string, fullKey: string, firstKey: string, keys: list<string>} */
    private static function identityKeys(string $name): array
    {
        $parts = preg_split('/\s+/u', $name) ?: [];
        while (count($parts) > 1 && self::isAliasStopword(self::nameKey($parts[0]))) {
            array_shift($parts);
        }
        $first = $parts[0] ?? '';
        $fullKey = self::nameKey($name);
        $firstKey = self::nameKey($first);
        $keys = [$fullKey];
        if ($firstKey !== $fullKey && !self::isAliasStopword($firstKey) && self::nameLength($firstKey) >= 3) {
            $keys[] = $firstKey;
        }
        return ['first' => $first, 'fullKey' => $fullKey, 'firstKey' => $firstKey, 'keys' => array_values(array_unique($keys))];
    }

    /** @return array<string, true> */
    private static function playerNameKeys(array $playerNames): array
    {
        $keys = [];
        foreach ($playerNames as $name) {
            if (!is_string($name) || trim($name) === '' || !self::utf8($name)) {
                continue;
            }
            $key = self::nameKey($name);
            if ($key !== '') {
                $keys[$key] = true;
            }
        }
        return $keys;
    }

    /** Keeps the supplied Player name predicate aligned between admission and private display. */
    private static function playerNameConflict(string $fullKey, string $firstKey, array $playerKeys): bool
    {
        return isset($playerKeys[$fullKey])
            || ($firstKey !== '' && !self::isAliasStopword($firstKey) && isset($playerKeys[$firstKey]));
    }

    private static function nameLength(string $name): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($name, 'UTF-8');
        }
        $count = preg_match_all('/./us', $name);
        return is_int($count) ? $count : strlen($name);
    }

    private static function isAliasStopword(string $key): bool
    {
        return in_array($key, self::TITLES, true) || in_array($key, self::ARTICLES, true);
    }

    private static function utf8(string $value): bool
    {
        return preg_match('//u', $value) === 1;
    }

    public static function cut(string $value, int $bytes): string
    {
        if ($bytes <= 0 || $value === '') {
            return '';
        }
        if (!self::utf8($value)) {
            return '';
        }
        return function_exists('mb_strcut') ? mb_strcut($value, 0, $bytes, 'UTF-8') : substr($value, 0, $bytes);
    }
}
