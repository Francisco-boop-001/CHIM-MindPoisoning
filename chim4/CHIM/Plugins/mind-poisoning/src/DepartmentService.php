<?php

/**
 * The narrow, current-scope read contract offered to CHIM's Department interface.
 */
declare(strict_types=1);

namespace DramaLlama\MindPoisoning4;

class DepartmentService
{
    public function __construct(
        private readonly NativeBridge $bridge,
        private readonly Engine $engine,
    ) {
    }

    /**
     * Returns the Department v1 view for exactly the active game load and selected owner.
     *
     * @param array{playthroughId: string, sessionId: string, characterId: ?int} $scope
     * @return array{version: 1, title: string, summary: string, items: list<array<string, mixed>>}
     */
    public function overview(array $scope): array
    {
        if (!is_string($scope['playthroughId'] ?? null) || !is_string($scope['sessionId'] ?? null)
            || !array_key_exists('characterId', $scope)
            || array_diff(array_keys($scope), ['playthroughId', 'sessionId', 'characterId']) !== []
            || ($scope['characterId'] !== null && (!is_int($scope['characterId']) || $scope['characterId'] < 1))) {
            return self::statusView('This Mind Poisoning request is invalid.');
        }
        try {
            $answer = $this->engine->overview($scope);
        } catch (\Throwable) {
            return self::statusView('The opinion view is unavailable.');
        }
        if (!self::validAnswer($answer)) {
            return self::statusView('The opinion view is unavailable.');
        }

        return $answer;
    }

    /**
     * Returns the fixed Department response for a status-only request or rejected scope.
     *
     * @return array{version: 1, title: string, summary: string, items: list<array<string, mixed>>}
     */
    private static function statusView(string $summary): array
    {
        return [
            'version' => 1,
            'title' => 'Mind Poisoning',
            'summary' => $summary,
            'items' => [],
        ];
    }

    /**
     * Accepts only the bounded public Department v1 shape returned by the engine.
     *
     * @param array<string, mixed> $answer
     */
    private static function validAnswer(array $answer): bool
    {
        if (array_diff(array_keys($answer), ['version', 'title', 'summary', 'items']) !== []
            || ($answer['version'] ?? null) !== 1 || ($answer['title'] ?? null) !== 'Mind Poisoning'
            || !self::boundedText($answer['summary'] ?? null, 240)
            || !is_array($answer['items'] ?? null) || !array_is_list($answer['items']) || count($answer['items']) > 12) {
            return false;
        }

        foreach ($answer['items'] as $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['title', 'detail', 'characterId', 'gamets']) !== []
                || !self::boundedText($item['title'] ?? null, 80)
                || !self::boundedText($item['detail'] ?? null, 320)
                || (array_key_exists('characterId', $item) && (!is_int($item['characterId']) || $item['characterId'] < 1))
                || (array_key_exists('gamets', $item) && (!is_int($item['gamets']) || $item['gamets'] < 0))) {
                return false;
            }
        }

        return true;
    }

    private static function boundedText(mixed $value, int $maximum): bool
    {
        return is_string($value) && trim($value) !== '' && preg_match('//u', $value) === 1
            && mb_strlen($value, 'UTF-8') <= $maximum;
    }
}
