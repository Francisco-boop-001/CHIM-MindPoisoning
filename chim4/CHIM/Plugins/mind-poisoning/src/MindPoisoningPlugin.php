<?php
declare(strict_types=1);

namespace MindPoisoning;

use Chim\Lib\Logger;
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
use Throwable;

/**
 * Mind Poisoning for CHIM: heard gossip changes the listener's opinion of the person discussed.
 *
 * Opinions live in each NPC's plugin data (OpinionStore), so they follow saves. The evaluations table is the
 * read-only history the page shows; it is rewound on save.loaded. Other plugins use the reflection, written_evidence
 * and opinions services (SERVICES.md); the evaluate worker judges what they submit.
 */
final class MindPoisoningPlugin implements PluginInterface
{
    // The plugin's tables that hold rows of one playthrough.
    private const TABLES = ['evaluations', 'reflection_lines', 'written_documents'];
    public const SOURCES = ['player', 'npc', 'reflection', 'written'];
    public const STATUSES = ['pending', 'running', 'applied', 'unchanged', 'skipped', 'invalid', 'failed'];

    /**
     * Attaches every handler. register() runs once per PHP process and must not read the database.
     */
    public function register(PluginRegistrar $registrar): void
    {
        $context = $registrar->context();

        $registrar->on(Hooks::DIALOGUE_LINE_SPOKEN, static fn (GameEventRecordedEvent $event) => (new GossipJudge($context))->handle($event));
        $registrar->service('reflection', new ReflectionService($context));
        $registrar->service('written_evidence', new WrittenEvidenceService($context));
        $registrar->service('opinions', new OpinionsService($context));
        $registrar->worker(new EvaluateWorker($context));
        $registrar->promptSection('mind_poisoning_opinions', static fn (ContextSectionsPayload $turn): array => self::promptLines($context, $turn), after: 'character');
        $registrar->on(Hooks::SAVE_LOADED, static fn (SaveEvent $save) => self::forgetFuture($context, $save));
        $registrar->on(Hooks::PLAYTHROUGH_DELETED, static function (PlaythroughDeletedEvent $deleted) use ($context): void {
            $database = $context->database();
            foreach (self::TABLES as $table) {
                $database->execute('DELETE FROM ' . $database->table($table) . ' WHERE playthrough_id = ?', [$deleted->playthroughId]);
            }
        });
        $registrar->route('GET', 'interactions', static fn (PluginRoute $route) => new ApiResponse(200, [
            'interactions' => self::recent($context, (int) ($route->query['limit'] ?? 50), (int) ($route->query['listener'] ?? 0), self::filters($route->query)),
        ]));
        // The diagnostic export: the page's fixed fields for up to 1,000 rows, without dialogue or letter text or
        // excerpts of them. Judgments keep the model's short reason, as the page shows it.
        $registrar->route('GET', 'export', static fn (PluginRoute $route) => new ApiResponse(200, [
            'plugin' => 'mind-poisoning',
            'version' => $context->version(),
            'playthrough_id' => $context->core()->playthrough()['id'] ?? null,
            'filters' => self::filters($route->query),
            'interactions' => self::recent($context, 1000, (int) ($route->query['listener'] ?? 0), self::filters($route->query)),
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
     *
     * Two kinds go: rows after the save's game time, and applied rows whose opinion write the loaded save does not
     * hold. The second kind is a judgment a worker wrote after the save was made, although its line or submit came
     * before it. Each NPC's data keeps the numbers of its newest writes (OpinionStore::apply()), so such a row's
     * number is missing from the restored data. Without its row the page, the export and later judgments no longer
     * count a change the NPC does not hold, and the reflection or letter can be submitted again.
     */
    private static function forgetFuture(PluginContext $context, SaveEvent $save): void
    {
        $database = $context->database();
        foreach (self::TABLES as $table) {
            $database->execute(
                'DELETE FROM ' . $database->table($table) . ' WHERE playthrough_id = ? AND gamets > ?',
                [$save->playthroughId, $save->gamets],
            );
        }

        $evaluations = $database->table('evaluations');
        try {
            // core_npc.plugins_data holds each plugin's npcData entry; plugin SQL may read it. One statement keeps
            // this quick, because the game waits on save.loaded.
            $lost = $database->fetchAll(
                'WITH ledger AS (SELECT n.character_id, CASE WHEN jsonb_typeof(n.plugins_data -> CAST(? AS text) -> \'writes\') = \'array\''
                    . ' THEN n.plugins_data -> CAST(? AS text) -> \'writes\' ELSE CAST(\'[]\' AS jsonb) END AS writes FROM core_npc n'
                    . " WHERE n.character_id IN (SELECT listener_id FROM {$evaluations} WHERE playthrough_id = ? AND status = 'applied' AND write_seq IS NOT NULL))"
                    . " DELETE FROM {$evaluations} e USING ledger l"
                    . " WHERE e.playthrough_id = ? AND e.status = 'applied' AND e.write_seq IS NOT NULL AND l.character_id = e.listener_id"
                    . ' AND NOT l.writes @> jsonb_build_array(e.write_seq)'
                    . ' AND (jsonb_array_length(l.writes) < ' . OpinionStore::WRITE_LEDGER
                    . ' OR e.write_seq > (SELECT min(CAST(w AS bigint)) FROM jsonb_array_elements_text(l.writes) w))'
                    . ' RETURNING e.event_id, e.listener_id, e.source_kind',
                [$context->id(), $context->id(), $save->playthroughId, $save->playthroughId],
            );
        } catch (Throwable $error) {
            $context->log(Logger::WARN, 'Could not compare the opinion writes with the loaded save (' . $error::class . ').');
            return;
        }
        foreach ($lost as $row) {
            if ($row['source_kind'] === 'reflection') {
                $database->execute(
                    'DELETE FROM ' . $database->table('reflection_lines') . ' WHERE playthrough_id = ? AND actor_id = ? AND final_event_id = ?',
                    [$save->playthroughId, $row['listener_id'], $row['event_id']],
                );
            } elseif ($row['source_kind'] === 'written') {
                $database->execute(
                    'DELETE FROM ' . $database->table('written_documents') . ' WHERE playthrough_id = ? AND event_id = ? AND recipient_id = ?',
                    [$save->playthroughId, $row['event_id'], $row['listener_id']],
                );
            }
        }
        if ($lost !== []) {
            $context->log(Logger::INFO, count($lost) . ' judgment(s) written after the loaded save was made were removed from the history.');
        }
    }

    /**
     * Reads the page and export filters from a query: q (a name), status and source, each checked against its list.
     *
     * @param array<string, mixed> $query
     * @return array{q: string, status: string, source: string}
     */
    public static function filters(array $query): array
    {
        $q = is_string($query['q'] ?? null) && preg_match('//u', $query['q']) === 1 ? mb_substr(trim($query['q']), 0, 64, 'UTF-8') : '';
        $status = in_array($query['status'] ?? null, self::STATUSES, true) ? $query['status'] : '';
        $source = in_array($query['source'] ?? null, self::SOURCES, true) ? $query['source'] : '';

        return ['q' => $q, 'status' => $status, 'source' => $source];
    }

    /**
     * Returns the newest evaluations of the active playthrough, optionally of one listener and filtered, for the
     * routes and pages. q matches the speaker, the listener or a judged person by name, without case. The stored
     * evidence excerpts (exact words of the line or letter) are left out.
     *
     * @param array{q: string, status: string, source: string}|null $filters
     * @return list<array<string, mixed>>
     */
    public static function recent(PluginContext $context, int $limit, int $listenerId = 0, ?array $filters = null): array
    {
        $playthrough = $context->core()->playthrough();
        if ($playthrough === null) {
            return [];
        }
        $where = ['playthrough_id = ?'];
        $parameters = [$playthrough['id']];
        if ($listenerId > 0) {
            $where[] = 'listener_id = ?';
            $parameters[] = $listenerId;
        }
        if (($filters['status'] ?? '') !== '') {
            $where[] = 'status = ?';
            $parameters[] = $filters['status'];
        }
        if (($filters['source'] ?? '') !== '') {
            $where[] = 'source_kind = ?';
            $parameters[] = $filters['source'];
        }
        if (($filters['q'] ?? '') !== '') {
            $where[] = "(speaker_name ILIKE ? OR listener_name ILIKE ? OR EXISTS (SELECT 1 FROM jsonb_array_elements(judgments) j WHERE j->>'subject_name' ILIKE ?))";
            $like = '%' . addcslashes($filters['q'], '%_\\') . '%';
            array_push($parameters, $like, $like, $like);
        }
        $database = $context->database();
        $rows = $database->fetchAll(
            'SELECT event_id, listener_id, gamets, source_kind, speaker_name, listener_name, listener_role, status, reason, ref, judgments, created_at'
                . ' FROM ' . $database->table('evaluations')
                . ' WHERE ' . implode(' AND ', $where)
                . ' ORDER BY gamets DESC, event_id DESC LIMIT ' . max(1, min($limit, 1000)),
            $parameters,
        );

        return array_map(static function (array $row): array {
            $row['judgments'] = array_map(
                static fn (mixed $judgment): mixed => is_array($judgment) ? array_diff_key($judgment, ['evidence' => true]) : $judgment,
                json_decode((string) $row['judgments'], true) ?: [],
            );

            return $row;
        }, $rows);
    }
}
