<?php
declare(strict_types=1);

namespace MindPoisoning;

use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\WorkerInterface;
use Chim\Managers\PluginManager\Api\WorkerLimits;
use Chim\Managers\PluginManager\Api\WorkerReport;
use Throwable;

/**
 * The evaluate worker: judges the reflections and letters other plugins handed to the reflection and
 * written_evidence services, oldest first. submit() wakes it; it also runs on its interval.
 */
final class EvaluateWorker implements WorkerInterface
{
    public const NAME = 'evaluate';
    // A claim left running this long (a crashed run) is taken again.
    private const STALE_RUNNING = "interval '10 minutes'";

    public function __construct(private readonly PluginContext $context)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Judges the reflections and letters other plugins submitted.';
    }

    public function pendingUnits(): int
    {
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null) {
            return 0;
        }
        $database = $this->context->database();
        $row = $database->fetchOne(
            'SELECT count(*) AS pending FROM ' . $database->table('evaluations')
                . ' WHERE job IS NOT NULL AND playthrough_id = ? AND ' . self::due(),
            [$playthrough['id']],
        );

        return (int) ($row['pending'] ?? 0);
    }

    public function run(WorkerLimits $limits): WorkerReport
    {
        $playthrough = $this->context->core()->playthrough();
        if ($playthrough === null) {
            return WorkerReport::idle(self::NAME, 'no_playthrough');
        }
        $database = $this->context->database();
        $judge = new OwnerJudge($this->context);
        $report = new WorkerReport(self::NAME);
        $attempted = 0;
        while (!$limits->reached($attempted) && !$limits->stopRequested()) {
            $row = $database->fetchOne(
                'UPDATE ' . $database->table('evaluations') . " SET status = 'running', updated_at = now()"
                    . ' WHERE id = (SELECT id FROM ' . $database->table('evaluations')
                    . ' WHERE job IS NOT NULL AND playthrough_id = ? AND ' . self::due()
                    . ' ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED)'
                    . ' RETURNING id, event_id, listener_id, playthrough_id, gamets, source_kind, speaker_id, speaker_name, job',
                [$playthrough['id']],
            );
            if ($row === null) {
                break;
            }
            $attempted++;
            try {
                $judge->run($row);
                $report->unitsDone++;
            } catch (Throwable $error) {
                // Never rethrow: the claim is ended, so the same job is not judged twice.
                $judge->finish((int) $row['id'], 'failed', 'runtime_failed', []);
                $this->context->log(Logger::WARN, "Job {$row['id']}: judgment failed (" . $error::class . ').');
                $report->addFailure((string) $row['id'], 'runtime_failed');
            }
        }

        return $report->finish($this->pendingUnits());
    }

    private static function due(): string
    {
        return "(status = 'pending' OR (status = 'running' AND updated_at < now() - " . self::STALE_RUNNING . '))';
    }
}
