<?php
/**
 * The Mind Poisoning page (Server Plugins > Open): the newest judged lines, reflections and letters of the active
 * playthrough and what each did to the owner's opinions, with search, auto-refresh and a JSON export. Read-only, like
 * the CHIM (Legacy) dashboard. Settings are drawn from plugin.json.
 */
declare(strict_types=1);

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginWebRequest;
use MindPoisoning\MindPoisoningPlugin;

/** @var PluginWebRequest $web */
/** @var PluginContext $context */

$filters = MindPoisoningPlugin::filters($_GET);
$rows = MindPoisoningPlugin::recent($context, 100, 0, $filters);
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$sources = ['player' => 'Player Gossip', 'npc' => 'NPC Gossip', 'reflection' => 'Reflection', 'written' => 'Letter'];
$roles = ['overheard' => ' (overheard)', 'reflecting' => ' (reflecting)', 'recipient' => ' (read a letter)'];
$exportUrl = rtrim($web->apiBase, '/') . '/export?' . http_build_query(array_filter($filters, static fn (string $value): bool => $value !== ''));
?>
<link rel="stylesheet" href="<?= $h($web->baseUrl) ?>style.css">
<section class="mind-poisoning">
    <p class="mind-poisoning__note">Each row is one heard line, reflection or letter and the NPC whose opinions it may
        change. <strong>Applied</strong> changed an opinion, <strong>Unchanged</strong> was judged with no change,
        <strong>Skipped</strong>, <strong>Invalid</strong> and <strong>Failed</strong> changed nothing.
        Opinions are hearsay the NPC believes, not facts.</p>
    <?php if ($context->setting('enabled') !== true): ?>
        <p class="mind-poisoning__paused">Evaluate Gossip is off: nothing new is judged.</p>
    <?php endif; ?>
    <form class="mind-poisoning__filters" method="get">
        <label>Search <input type="search" name="q" maxlength="64" value="<?= $h($filters['q']) ?>" placeholder="A name"></label>
        <label>Result <select name="status">
            <option value="">All</option>
            <?php foreach (MindPoisoningPlugin::STATUSES as $status): ?>
                <option value="<?= $h($status) ?>"<?= $filters['status'] === $status ? ' selected' : '' ?>><?= $h(ucfirst($status)) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>Source <select name="source">
            <option value="">All</option>
            <?php foreach ($sources as $source => $label): ?>
                <option value="<?= $h($source) ?>"<?= $filters['source'] === $source ? ' selected' : '' ?>><?= $h($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <button type="submit">Search</button>
        <label><input type="checkbox" id="mind-poisoning-refresh"> Auto-Refresh</label>
        <a href="<?= $h($exportUrl) ?>" download="mind-poisoning-interactions.json">Download Export</a>
    </form>
    <table>
        <thead><tr>
            <th scope="col">Game Time</th><th scope="col">Source</th><th scope="col">Speaker</th><th scope="col">Owner</th>
            <th scope="col">Result</th><th scope="col">Changes</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td><?= $h((string) $row['gamets']) ?></td>
                <td><?= $h($sources[$row['source_kind']] ?? (string) $row['source_kind']) ?></td>
                <td><?= $h((string) $row['speaker_name']) ?><?= $row['source_kind'] === 'player' ? ' (player)' : '' ?></td>
                <td><?= $h((string) $row['listener_name']) ?><?= $h($roles[$row['listener_role']] ?? '') ?></td>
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
            <tr><td colspan="6" class="mind-poisoning__empty">Nothing judged in this playthrough<?= $filters === ['q' => '', 'status' => '', 'source' => ''] ? ' yet' : ' matches the search' ?>.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</section>
<script>
(() => {
    const box = document.getElementById('mind-poisoning-refresh');
    let on = false;
    try { on = localStorage.getItem('mind-poisoning-refresh') === '1'; } catch (error) { on = false; }
    box.checked = on;
    box.addEventListener('change', () => {
        try { localStorage.setItem('mind-poisoning-refresh', box.checked ? '1' : '0'); } catch (error) { /* not kept */ }
        if (box.checked) { location.reload(); }
    });
    // Reloads every 15 seconds while the box is ticked and the page is visible.
    setInterval(() => { if (box.checked && document.visibilityState === 'visible') { location.reload(); } }, 15000);
})();
</script>
