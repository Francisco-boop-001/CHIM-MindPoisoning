<?php
declare(strict_types=1);

namespace MindPoisoning;

use Chim\Managers\PluginManager\Api\PluginContext;

/**
 * The read-only `opinions` service (version 1): other plugins read an NPC's opinions here, since CHIM has no core
 * affinity map for them to read as CHIM (Legacy) plugins did.
 */
final class OpinionsService
{
    public const VERSION = 1;

    public function __construct(private readonly PluginContext $context)
    {
    }

    public function version(): int
    {
        return self::VERSION;
    }

    /**
     * @return array<string, array{name: string, affinity: int, type: string, updated_gamets: int, event_id: int}>
     */
    public function opinionsOf(int $ownerId): array
    {
        return $ownerId < 1 ? [] : (new OpinionStore($this->context))->opinionsOf($ownerId);
    }

    /**
     * Returns one opinion, or the neutral default when none is stored.
     *
     * @return array{affinity: int, type: string}
     */
    public function relation(int $ownerId, string $subject): array
    {
        $relation = OpinionStore::relation($this->opinionsOf($ownerId), $subject);

        return ['affinity' => $relation['aff'], 'type' => $relation['type']];
    }
}
