<?php
declare(strict_types=1);

namespace MindPoisoning;

/**
 * Finds the known people a line names, by whole-word name matching, as in CHIM (Legacy) findSubjects().
 *
 * A match is only a candidate: the model still decides whether the line refers to that person. Names
 * that two NPCs share, and matches that overlap another person's name, are left out.
 */
final class SubjectFinder
{
    private const ALIAS_STOPLIST = [
        'The', 'Jarl', 'Sir', 'Lady', 'Lord', 'Captain', 'Commander', 'General', 'Guard', 'King',
        'Queen', 'Prince', 'Princess', 'Master', 'Mistress', 'Doctor', 'Dr', 'Sergeant', 'Vampire', 'Black',
    ];
    private const PLAYER_ALIASES = ['Player', 'the Player', 'player character', 'the player character', 'Dragonborn', 'the Dragonborn'];

    /**
     * Returns the candidate subjects by token ("player" or "npc:<id>"), as {name, id}.
     *
     * @param list<array{characterId: int, name: string}> $npcs
     * @return array<string, array{name: string, id: int|null}>
     */
    public static function find(string $text, array $npcs, string $playerName, bool $speakerIsPlayer): array
    {
        if (preg_match('//u', $text) !== 1) {
            return [];
        }

        $entries = [];
        $details = ['player' => ['name' => 'Player', 'id' => null]];
        foreach ($npcs as $npc) {
            $name = trim($npc['name']);
            if ($npc['characterId'] < 1 || $name === '' || preg_match('//u', $name) !== 1) {
                continue;
            }
            $token = 'npc:' . $npc['characterId'];
            $details[$token] ??= ['name' => $name, 'id' => $npc['characterId']];
            foreach (self::namesOf($name) as $candidate) {
                $entries[] = ['name' => $candidate, 'token' => $token];
            }
        }
        foreach (self::PLAYER_ALIASES as $alias) {
            $entries[] = ['name' => $alias, 'token' => 'player'];
        }
        $playerName = trim($playerName);
        if ($playerName !== '' && preg_match('//u', $playerName) === 1) {
            $entries[] = ['name' => $playerName, 'token' => 'player'];
        }

        // One group per spelling; a spelling two people share has no single owner.
        $groups = [];
        $index = [];
        foreach ($entries as $entry) {
            $key = mb_strtolower($entry['name'], 'UTF-8');
            if (!isset($index[$key])) {
                $index[$key] = count($groups);
                $groups[] = ['name' => $entry['name'], 'tokens' => [$entry['token']]];
                continue;
            }
            $group = &$groups[$index[$key]];
            if (!in_array($entry['token'], $group['tokens'], true)) {
                $group['tokens'][] = $entry['token'];
            }
            unset($group);
        }

        $matches = [];
        foreach ($groups as $group) {
            $pattern = '/(?<![\p{L}\p{N}\p{M}_])' . preg_quote($group['name'], '/') . '(?![\p{L}\p{N}\p{M}_])/iu';
            if (preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }
            $token = count($group['tokens']) === 1 ? $group['tokens'][0] : null;
            foreach ($found[0] as [$mention, $start]) {
                $matches[] = ['start' => $start, 'end' => $start + strlen($mention), 'token' => $token];
            }
        }

        $subjects = [];
        foreach ($matches as $i => $match) {
            if ($match['token'] === null || self::blocked($i, $match, $matches)) {
                continue;
            }
            if ($match['token'] === 'player' && $speakerIsPlayer) {
                continue;
            }
            $subjects[$match['token']] = $details[$match['token']];
        }

        return $subjects;
    }

    /**
     * Returns an NPC's full name plus the short forms people use: "Lydia" for "Lydia the Housecarl", the
     * name without a "[tag]" suffix, and a first name of three or more letters.
     *
     * @return list<string>
     */
    private static function namesOf(string $name): array
    {
        $aliases = [];
        if (preg_match('/\A(.+?)\s+the\s+.+\z/iu', $name, $parts) === 1) {
            $aliases[] = trim($parts[1]);
        }
        $withoutSuffix = preg_replace('/\s+\[[^\]]*\]\s*\z/u', '', $name);
        if (is_string($withoutSuffix) && $withoutSuffix !== $name) {
            $aliases[] = trim($withoutSuffix);
        }
        $nameParts = preg_split('/\s+/u', $name, 2);
        if (is_array($nameParts) && count($nameParts) === 2 && preg_match_all('/\p{L}/u', $nameParts[0]) >= 3) {
            $aliases[] = $nameParts[0];
        }

        $names = [$name];
        foreach ($aliases as $alias) {
            $normalized = rtrim($alias, '.');
            if ($alias === '' || preg_match('//u', $alias) !== 1) {
                continue;
            }
            foreach ([...self::ALIAS_STOPLIST, ...$names] as $taken) {
                if (mb_strtolower($taken, 'UTF-8') === mb_strtolower($normalized, 'UTF-8')
                    || mb_strtolower($taken, 'UTF-8') === mb_strtolower($alias, 'UTF-8')) {
                    continue 2;
                }
            }
            $names[] = $alias;
        }

        return $names;
    }

    /**
     * Tells whether a match overlaps another person's match without fully containing it.
     *
     * @param array{start: int, end: int, token: string|null} $match
     * @param list<array{start: int, end: int, token: string|null}> $matches
     */
    private static function blocked(int $i, array $match, array $matches): bool
    {
        foreach ($matches as $j => $other) {
            if ($i === $j || $match['end'] <= $other['start'] || $other['end'] <= $match['start']) {
                continue;
            }
            if ($match['token'] !== null && $match['token'] === $other['token']) {
                continue;
            }
            $containsOther = $match['start'] <= $other['start'] && $match['end'] >= $other['end'];
            $containedByOther = $other['start'] <= $match['start'] && $other['end'] >= $match['end'];
            if ($containedByOther || !$containsOther) {
                return true;
            }
        }

        return false;
    }
}
