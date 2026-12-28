# Mind Poisoning for CHIM 4

Lean CHIM `v4.0.0-beta.1` plugin (`mind-poisoning` `0.2.0-beta.2`) that updates an NPC's native CHIM 4 sentiment snapshots from:

1. Eligible spoken gossip (NPC-to-NPC gossip about the Player or other NPCs, plus direct Player speech about NPCs; optional overhearing defaults off).
2. Registered NPC self-reflections (`ReflectionService`), supporting both standard scoped Director requests (`multichat` 1 or 2, `conversation_id`, `connection_epoch`, `generations`, `scene_line`) and fallback requests without scope fields, plus direct solo reflections (`ReflectionService::evaluateReflection()`) backed by the hidden `plugin.mind-poisoning.solo_reflection` anchor event.

## Boundaries and honest limitations

- Ordinary NPC-to-Player dialogue remains Core-owned (`SentimentWorker`) with zero Mind Poisoning model calls.
- Applied judgments are stored in `plugin_mind_poisoning.mp_judgments` with a unique index on `(playthrough_id, owner_id, source_event_id, target_kind, COALESCE(target_character_id, 0))` for exact-retry prevention and multi-NPC support in a single source.
- Native `NPC -> Player` writes preserve Core's `state.cursor` so Core continues evaluating normal player dialogue. Because CHIM 4's `SentimentReport` replays only Core's own sources, stock detailed reports cannot explain plugin-applied Player deltas without an upstream CHIM contribution seam.
- `native-reconcile` (60s interval) reconciles NPC pairs with fade consistency (`SentimentEngine::vectorAt`), preserves mixed/external NPC snapshots (such as `bgl-sentiments-bridge` evaluations) and `state.cursor` without rebuilding or deleting them, and re-applies surviving Player deltas after Core recalculation or queues recalculation when a pruned future contribution remains on a mixed snapshot.
- `save.loaded` and `playthrough.deleted` prune obsolete `mp_judgments` and stale pending reflections.
- Learning (`enabled`) and overhearing (`overhearing`) default off; `inject_prompt_section` defaults on and can be turned off if another plugin already injects native NPC sentiments.
