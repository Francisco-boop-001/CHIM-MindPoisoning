<?php
/**
 * The Opinions tab in the NPC editor: what the open NPC thinks of other people after what it has heard, and the
 * lines that changed it. Read-only; the opinions follow saves with the NPC's data.
 */
declare(strict_types=1);

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;
use MindPoisoning\MindPoisoningPlugin;
use MindPoisoning\OpinionStore;

/** @var PluginWebRequest $web */
/** @var PluginContext $context */

$characterId = (int) ($_GET['character_id'] ?? 0);
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$npc = $characterId > 0 ? $context->core()->npcs()->get($characterId) : null;
if ($npc === null) {
    echo '<p class="muted">Open an NPC in the NPC editor to see its opinions.</p>';
    return;
}
$opinions = (new OpinionStore($context))->opinionsOf($characterId);
uasort($opinions, static fn (array $a, array $b): int => abs($b['affinity']) <=> abs($a['affinity']));
$rows = MindPoisoningPlugin::recent($context, 20, $characterId);
?>
<link rel="stylesheet" href="<?= $h($web->baseUrl) ?>style.css">
<section class="mind-poisoning">
    <table>
        <thead><tr><th scope="col">Person</th><th scope="col">Feeling</th><th scope="col">Affinity</th><th scope="col">Type</th></tr></thead>
        <tbody>
        <?php foreach ($opinions as $token => $opinion): ?>
            <tr>
                <td><?= $h($token === 'player' ? 'The player' : $opinion['name']) ?></td>
                <td><?= $h(OpinionStore::describe($opinion['affinity'])) ?></td>
                <td><?= $h(sprintf('%+d', $opinion['affinity'])) ?></td>
                <td><?= $h($opinion['type']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($opinions === []): ?>
            <tr><td colspan="4" class="mind-poisoning__empty"><?= $h($npc['name']) ?> has formed no opinions from gossip yet.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    <?php if ($rows !== []): ?>
        <h3>Recent Lines Heard</h3>
        <ul>
        <?php foreach ($rows as $row): ?>
            <li><?= $h((string) $row['speaker_name']) ?>, <?= $h((string) $row['status']) ?>:
                <?= $h(implode('; ', array_map(
                    static fn (array $j): string => sprintf('%s %+d', (string) $j['subject_name'], (int) $j['delta']),
                    $row['judgments'],
                ))) ?></li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
