<?php

/**
 * Registers the CHIM 4 Mind Poisoning hooks, worker, services, and Department routes.
 */
declare(strict_types=1);

namespace DramaLlama\MindPoisoning4;

use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\PromptMessagesPayload;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\PluginRoute;

final class MindPoisoningPlugin implements PluginInterface
{
    /**
     * Registers handlers without reading state, settings, or services.
     */
    public function register(PluginRegistrar $registrar): void
    {
        $context = $registrar->context();
        $bridge = new NativeBridge($context);
        $store = new SentimentStore($context);
        $engine = new Engine($bridge, $store);
        $department = new DepartmentService($bridge, $engine);
        $reflection = new ReflectionService($context, $bridge, $engine);

        $registrar->worker(new NativeReconcileWorker($context, $store));

        $registrar->on(
            Hooks::DIALOGUE_LINE_SPOKEN,
            static function (GameEventRecordedEvent $event) use ($engine, $reflection): void {
                if (!$reflection->onLineSpoken($event)) {
                    $engine->observe($event);
                }
            }
        );
        $registrar->filter(
            Hooks::DIALOGUE_PROMPT_MESSAGES,
            static fn (PromptMessagesPayload $prompt): PromptMessagesPayload => $reflection->capturePrompt($prompt),
            turnKinds: ['director']
        );
        $registrar->promptSection(
            'mind_poisoning',
            static fn (ContextSectionsPayload $turn): array => $engine->prompt($turn),
            after: 'character',
            turnKinds: ['player', 'rechat', 'plugin_turn', 'director']
        );
        $registrar->on(
            Hooks::SAVE_LOADED,
            static function (SaveEvent $save) use ($store, $reflection): void {
                $store->onSaveLoaded($save);
                $reflection->onSaveLoaded($save);
            }
        );
        $registrar->on(
            Hooks::PLAYTHROUGH_DELETED,
            static function (PlaythroughDeletedEvent $event) use ($store, $reflection): void {
                $store->onPlaythroughDeleted($event);
                $reflection->onPlaythroughDeleted($event);
            }
        );

        $registrar->service('department', $department);
        $registrar->service('reflection', $reflection);

        $registrar->route(
            'GET',
            'overview',
            static function (PluginRoute $route) use ($department, $bridge): ApiResponse {
                try {
                    $scope = $bridge->scope();
                } catch (\Throwable) {
                    return self::statusResponse(503, 'Mind Poisoning is temporarily unavailable.');
                }

                return self::overviewResponse($department, $bridge, $scope, null);
            }
        );
        $registrar->route(
            'GET',
            'overview/{characterId}',
            static function (PluginRoute $route) use ($department, $bridge): ApiResponse {
                if (!$route->fromGame() || !is_array($route->game)) {
                    return self::statusResponse(403, 'Selected-owner views are available from the game interface.');
                }
                $rawCharacterId = $route->parameters['characterId'] ?? null;
                if (!is_string($rawCharacterId) || preg_match('/\A[1-9][0-9]{0,9}\z/', $rawCharacterId) !== 1) {
                    return self::statusResponse(400, 'The selected character id is invalid.');
                }
                $characterId = filter_var($rawCharacterId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!is_int($characterId)) {
                    return self::statusResponse(400, 'The selected character id is invalid.');
                }

                try {
                    $active = $bridge->scope();
                } catch (\Throwable) {
                    return self::statusResponse(503, 'Mind Poisoning is temporarily unavailable.');
                }
                if ($active === null || !is_string($active['sessionId']) || $active['sessionId'] === ''
                    || ($route->game['playthrough_id'] ?? null) !== $active['playthroughId']
                    || ($route->game['session_id'] ?? null) !== $active['sessionId']) {
                    return self::statusResponse(409, 'The save changed. Open this page again.');
                }

                return self::overviewResponse($department, $bridge, $active, $characterId);
            }
        );
    }

    /**
     * @param array{playthroughId: string, sessionId: ?string, controlRevision: int}|null $scope
     */
    private static function overviewResponse(DepartmentService $department, NativeBridge $bridge, ?array $scope, ?int $characterId): ApiResponse
    {
        if ($scope === null || !is_string($scope['sessionId']) || $scope['sessionId'] === '') {
            return self::statusResponse(409, 'No active save session is available.');
        }
        $request = [
            'playthroughId' => $scope['playthroughId'],
            'sessionId' => $scope['sessionId'],
            'characterId' => $characterId,
        ];
        try {
            $answer = $department->overview($request);
        } catch (\Throwable) {
            return self::statusResponse(503, 'Mind Poisoning is temporarily unavailable.');
        }
        if (in_array($answer['summary'] ?? null, [
            'Unavailable for this active playthrough.',
            'Learning status is unavailable for this active playthrough.',
            'Owner state is unavailable.',
            'The opinion view is unavailable.',
        ], true)) {
            try {
                $current = $bridge->scope();
            } catch (\Throwable) {
                return self::statusResponse(503, 'Mind Poisoning is temporarily unavailable.');
            }
            if ($current === null || !is_string($current['sessionId'] ?? null) || $current['sessionId'] === ''
                || $current['playthroughId'] !== $scope['playthroughId'] || $current['sessionId'] !== $scope['sessionId']) {
                return self::statusResponse(409, 'The save changed. Open this page again.');
            }

            return self::statusResponse(503, 'Mind Poisoning is temporarily unavailable.');
        }

        return new ApiResponse(200, $answer);
    }

    private static function statusResponse(int $httpStatus, string $summary): ApiResponse
    {
        return new ApiResponse($httpStatus, [
            'version' => 1,
            'title' => 'Mind Poisoning',
            'summary' => $summary,
            'items' => [],
        ]);
    }
}
