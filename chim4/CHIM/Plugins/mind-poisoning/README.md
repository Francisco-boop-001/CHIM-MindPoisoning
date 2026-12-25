# Mind Poisoning for CHIM — BETA CANDIDATE

This folder is an optional port of Mind Poisoning 0.1.32 to the new CHIM plugin system (CHIM 4.0.0 Beta). The CHIM (Legacy) plugin in `server/` is unchanged; use that one with CHIM (Legacy) and HerikaServer.

Gossip can change how an NPC feels about the person being discussed. When the player or another NPC names someone in a line the listener really heard, one model call judges each named person: the listener may believe praise, resent a reported betrayal, doubt the speaker or change nothing. The llama still supervises; it now files its paperwork in a different drawer.

## Install

1. Copy the `chim4` folder's contents (`CHIM/Plugins/mind-poisoning/`) into one MO2 or Vortex mod and enable it. There is no ESP, Papyrus or SKSE part.
2. Start Skyrim with CHIM connected. CHIM uploads the plugin, creates its tables and turns it on.
3. Change settings in game under CHIM menu > **Plugins**, or on the server's **Server Plugins** page.

Do not install the CHIM (Legacy) `mind_poisoning` package on a CHIM server; it is a different plugin system.

## What it does

- **Player gossip:** the NPC the player speaks to judges the people the player names.
- **NPC gossip:** when one NPC speaks to another, the listener judges the people named.
- **Overhearing (off by default):** up to four other NPCs present for an NPC-to-NPC line are judged in the same call. With more than four, only the addressed listener is judged.
- **Opinions:** affinity from −100 to +100, changed by −5 to +5 per judgment, plus an optional relationship type (the CHIM (Legacy) type list). Romantic, familial and professional types are not replaced by a passing feeling.
- **Prompts:** each NPC's prompt lists its strongest opinions, marked as hearsay.
- **Page:** Server Plugins > Mind Poisoning > **Open** shows the newest judged lines. The NPC editor has an **Opinions** tab per NPC. Both are read-only.
- **Routes:** `GET /api/v1/plugin/mind-poisoning/interactions?limit=50&listener=<id>` and `GET /api/v1/plugin/mind-poisoning/opinions/<character id>`.

The model gets the same strict rules as CHIM (Legacy): only names found in the line are candidates, every candidate gets a judgment, evidence must be an exact excerpt of the line, and any broken judgment refuses the whole answer. Repeated claims with no new evidence should earn zero.

## Settings

| Setting | Default | What it does |
|---|---|---|
| Evaluate Gossip | On | Off pauses new judgments (the CHIM (Legacy) pause file). Saved opinions stay. |
| Judgment Model | Global | The model that judges lines. Each judged line is one extra call. |
| Judge The Player's Words | On | Player-origin gossip. |
| Judge NPC Conversations | On | NPC-to-NPC gossip. |
| Include Overhearing NPCs | Off | Adds up to four present NPCs. |
| Allow Relationship Type Changes | On | Lets a judgment change the relationship type. |
| Show Opinions In NPC Prompts | On | Adds the opinions section to prompts. |
| Opinions Per Prompt | 8 | How many opinions one prompt lists. |

## How CHIM (Legacy) parts map

| CHIM (Legacy) | CHIM |
|---|---|
| `prerequest.php` `_speech` acknowledgement and `postrequest.php` Player input | `dialogue.line.spoken`, run in the plugin-events worker, so the game never waits on the model |
| Core relationship map (`aff`, `type`) | The plugin's own data on each NPC (`npcData`), which follows saves |
| Plugin ledger, INIT fence and restore policy | `npcData` rewinds with saves; the `evaluations` table is rewound on `save.loaded` and keyed by event and listener, so a line is never judged twice. A queued line that a load discarded is not applied |
| `openrouterjson` connector only | Any chat connector, through the **Judgment Model** setting |
| `data/mind_poisoning.json` pause file | **Evaluate Gossip** setting |
| `chimSetGeneralSetting` overhearing switch | **Include Overhearing NPCs** setting |
| Core prompt reads relationships | The `mind_poisoning_opinions` prompt section |
| Read-only dashboard | The plugin page and the NPC editor tab |
| `log/chim.log` request summaries | chim's log under `Plugin:mind-poisoning`, without dialogue text |

## Not ported yet

- **Intimacy arrangements** (`intimacy.php`, `intimacy_request.php`). This lane needs its own review of the child-signal checks against CHIM's NPC data before it ships.
- **Reflection APIs v1 and v2** (`reflection.php`) for Private Conversation. They need a CHIM version of Private Conversation; a CHIM plugin service is the place for them.
- **Written-evidence API v1** (`written_evidence.php`) and verified Sealed Fates gifts. Same reason: they belong in a CHIM plugin service once the producer has a CHIM version.
- **Diagnostic log export** and the dashboard's search and auto-refresh.
- **Mode check for Player input** (`STANDARD`, `WHISPER`, `CLOSE`): CHIM's heard-line event does not carry the speech mode.
- **Relationship locks** (`lock_profile`, manual relationship locks): CHIM has no matching lock for this data.

## Limits

- Opinions are this plugin's own. CHIM has no core affinity, so other plugins and core features do not read them unless they ask this plugin.
- The model may still mistake ordinary words for names, and its judgments are unverified.
- Uninstalling with **Delete data** removes the table and the opinions saved on NPCs.
