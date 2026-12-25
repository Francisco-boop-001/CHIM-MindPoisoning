<?php
/**
 * The Mind Poisoning page (Server Plugins > Open): the newest judged lines of the active playthrough and what each
 * did to the listener's opinions. Read-only, like the CHIM (Legacy) dashboard. Settings are drawn from plugin.json.
 */
declare(strict_types=1);

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;
use MindPoisoning\MindPoisoningPlugin;

/** @var PluginWebRequest $web */
/** @var PluginContext $context */

$rows = MindPoisoningPlugin::recent($context, 100);
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= $h($web->baseUrl) ?>style.css">
<section class="mind-poisoning">
    <p class="mind-poisoning__note">Each row is one heard line and one listener. <strong>Applied</strong> changed an
        opinion, <strong>Unchanged</strong> was judged with no change, <strong>Invalid</strong> and
        <strong>Failed</strong> changed nothing. Opinions are hearsay the listener believes, not facts.</p>
    <?php if ($context->setting('enabled') !== true): ?>
        <p class="mind-poisoning__paused">Evaluate Gossip is off: no new lines are judged.</p>
    <?php endif; ?>
    <table>
        <thead><tr>
            <th scope="col">Game Time</th><th scope="col">Speaker</th><th scope="col">Listener</th>
            <th scope="col">Result</th><th scope="col">Changes</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td><?= $h((string) $row['gamets']) ?></td>
                <td><?= $h((string) $row['speaker_name']) ?><?= $row['source_kind'] === 'player' ? ' (player)' : '' ?></td>
                <td><?= $h((string) $row['listener_name']) ?><?= $row['listener_role'] === 'overheard' ? ' (overheard)' : '' ?></td>
                <td><?= $h(ucfirst((string) $row['status'])) ?><?= $row['reason'] !== null ? '<br><small>' . $h((string) $row['reason']) . '</small>' : '' ?></td>
                <td>
                    <?php foreach ($row['judgments'] as $judgment): ?>
                        <div class="mind-poisoning__judgment">
                            <strong><?= $h((string) $judgment['subject_name']) ?></strong>
                            <?= $h(sprintf('%+d', (int) $judgment['delta'])) ?>
                            (<?= $h((string) $judgment['before']) ?> → <?= $h((string) $judgment['after']) ?>)
                            <?php if ($judgment['type_to'] !== $judgment['type_from']): ?>
                                · <?= $h((string) $judgment['type_from']) ?> → <?= $h((string) $judgment['type_to']) ?>
                            <?php elseif ($judgment['type_kept'] !== null): ?>
                                · kept <?= $h((string) $judgment['type_from']) ?>
                            <?php endif; ?>
                            <br><small><?= $h((string) $judgment['reason']) ?></small>
                        </div>
                    <?php endforeach; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($rows === []): ?>
            <tr><td colspan="5" class="mind-poisoning__empty">No judged lines in this playthrough yet.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</section>
