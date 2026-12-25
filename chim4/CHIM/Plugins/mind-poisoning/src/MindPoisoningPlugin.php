<?php
declare(strict_types=1);

namespace MindPoisoning;

use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\PluginRoute;

/**
 * Mind Poisoning for CHIM: heard gossip changes the listener's opinion of the person discussed.
 *
 * Opinions live in each NPC's plugin data (OpinionStore), so they follow saves. The evaluations table is the
 * read-only history the page shows; it is rewound on save.loaded.
 */
final class MindPoisoningPlugin implements PluginInterface
{
    /**
     * Attaches every handler. register() runs once per PHP process and must not read the database.
     */
    public function register(PluginRegistrar $registrar): void
    {
        $context = $registrar->context();

        $registrar->on(Hooks::DIALOGUE_LINE_SPOKEN, static fn (GameEventRecordedEvent $event) => (new GossipJudge($context))->handle($event));
        $registrar->promptSection('mind_poisoning_opinions', static fn (ContextSectionsPayload $turn): array => self::promptLines($context, $turn), after: 'character');
        $registrar->on(Hooks::SAVE_LOADED, static fn (SaveEvent $save) => self::forgetFuture($context, $save));
        $registrar->on(Hooks::PLAYTHROUGH_DELETED, static fn (PlaythroughDeletedEvent $deleted) => $context->database()->execute(
            'DELETE FROM ' . $context->database()->table('evaluations') . ' WHERE playthrough_id = ?',
            [$deleted->playthroughId],
        ));
        $registrar->route('GET', 'interactions', static fn (PluginRoute $route) => new ApiResponse(200, [
            'interactions' => self::recent($context, (int) ($route->query['limit'] ?? 50), (int) ($route->query['listener'] ?? 0)),
        ]));
        $registrar->route('GET', 'opinions/{characterId}', static fn (PluginRoute $route) => new ApiResponse(200, [
            'opinions' => (new OpinionStore($context))->opinionsOf((int) $route->parameters['characterId']),
        ]));
    }

    /**
     * Returns the answering NPC's strongest opinions for its prompt, or [] when it holds none.
     *
     * @return list<string>
     */
    private static function promptLines(PluginContext $context, ContextSectionsPayload $turn): array
    {
        if ($turn->npcCharacterId === null || $context->setting('show_in_prompts') !== true) {
            return [];
        }
        $opinions = array_filter(
            (new OpinionStore($context))->opinionsOf($turn->npcCharacterId),
            static fn (array $opinion): bool => OpinionStore::describe($opinion['affinity']) !== 'neutral' || $opinion['type'] !== 'neutral',
        );
        if ($opinions === []) {
            return [];
        }
        uasort($opinions, static fn (array $a, array $b): int => abs($b['affinity']) <=> abs($a['affinity']));
        $name = $turn->npcName ?? 'This character';
        $lines = ["How {$name} currently feels about these people, shaped partly by what they have heard (hearsay, not verified fact):"];
        foreach (array_slice($opinions, 0, (int) $context->setting('prompt_opinions'), true) as $token => $opinion) {
            $type = $opinion['type'] === 'neutral' ? '' : ", relationship: {$opinion['type']}";
            $who = $token === 'player' ? 'the player' : $opinion['name'];
            $lines[] = sprintf('- %s: %s (%+d of ±100)%s', $who, OpinionStore::describe($opinion['affinity']), $opinion['affinity'], $type);
        }

        return $lines;
    }

    /**
     * Deletes the evaluations a loaded save made untrue. The opinions themselves rewind with the NPC data.
     */
    private static function forgetFuture(PluginContext $context, SaveEvent $save): void
    {
        $database = $context->database();
        $database->execute(
            'DELETE FROM ' . $database->table('evaluations') . ' WHERE playthrough_id = ? AND gamets > ?',
            [$save->playthroughId, $save->gamets],
        );
    }

    /**
     * Returns the newest evaluations of the active playthrough, optionally of one listener, for the route and pages.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(PluginContext $context, int $limit, int $listenerId = 0): array
    {
        $playthrough = $context->core()->playthrough();
        if ($playthrough === null) {
            return [];
        }
        $database = $context->database();
        $rows = $database->fetchAll(
            'SELECT event_id, listener_id, gamets, source_kind, speaker_name, listener_name, listener_role, status, reason, judgments, created_at'
                . ' FROM ' . $database->table('evaluations')
                . ' WHERE playthrough_id = ?' . ($listenerId > 0 ? ' AND listener_id = ?' : '')
                . ' ORDER BY gamets DESC, event_id DESC LIMIT ' . max(1, min($limit, 200)),
            $listenerId > 0 ? [$playthrough['id'], $listenerId] : [$playthrough['id']],
        );

        return array_map(static function (array $row): array {
            $row['judgments'] = json_decode((string) $row['judgments'], true) ?: [];

            return $row;
        }, $rows);
    }
}
