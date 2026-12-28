<?php

declare(strict_types=1);

namespace DramaLlama\MindPoisoning4;

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Throwable;

/** Reconciles Mind Poisoning judgments with CHIM 4 native snapshots after pruning or recalculation. */
final class NativeReconcileWorker implements WorkerInterface
{
    public const NAME = 'native-reconcile';

    private readonly SentimentStore $store;

    public function __construct(private readonly PluginContext $context, ?SentimentStore $store = null)
    {
        $this->store = $store ?? new SentimentStore($context);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Reconciles Mind Poisoning judgments with CHIM 4 native sentiment snapshots.';
    }

    public function pendingUnits(): int
    {
        try {
            if ($this->context->setting('enabled') !== true) {
                return 0;
            }
            $playthrough = $this->context->core()->playthrough();
            if ($playthrough === null || !is_string($playthrough['id'] ?? null) || $playthrough['id'] === '') {
                return 0;
            }

            return count($this->store->pendingReconcileOwners($playthrough['id']));
        } catch (Throwable) {
            return 0;
        }
    }

    public function run(WorkerLimits $limits): WorkerReport
    {
        try {
            if ($this->context->setting('enabled') !== true) {
                return WorkerReport::idle(self::NAME, 'disabled');
            }
            $playthrough = $this->context->core()->playthrough();
            $playthroughId = $playthrough['id'] ?? null;
            if (!is_string($playthroughId) || $playthroughId === '') {
                return WorkerReport::idle(self::NAME, 'no_active_playthrough');
            }
            $pending = $this->store->pendingReconcileOwners($playthroughId);
            if ($pending === []) {
                return (new WorkerReport(self::NAME))->finish(0);
            }

            $report = new WorkerReport(self::NAME);
            $attempted = 0;
            foreach ($pending as $ownerId) {
                if ($limits->reached($attempted) || $limits->stopRequested()) {
                    break;
                }
                $attempted++;
                try {
                    if ($this->store->reconcileOwner($playthroughId, $ownerId)) {
                        $report->unitsDone++;
                    } else {
                        $report->unitsSkipped++;
                    }
                } catch (Throwable $error) {
                    $report->addFailure('npc #' . $ownerId, $error::class);
                }
            }

            return $report->finish(count($this->store->pendingReconcileOwners($playthroughId)));
        } catch (Throwable $error) {
            return WorkerReport::failed(self::NAME, $error::class);
        }
    }
}
