# Mind Poisoning for CHIM — BETA CANDIDATE

This folder is an optional port of Mind Poisoning 0.1.32 to the new CHIM plugin system (CHIM 4.0.0 Beta). The CHIM (Legacy) plugin in `server/` is unchanged; use that one with CHIM (Legacy) and HerikaServer.

Gossip can change how an NPC feels about the person being discussed. When the player or another NPC names someone in a line the listener really heard, one model call judges each named person: the listener may believe praise, resent a reported betrayal, doubt the speaker or change nothing. The llama still supervises; it now files its paperwork in a different drawer.

## Install

No release contains the CHIM build yet, so there is no CHIM download zip. Until one ships, install it from this repository's files:

1. Get the repository's files, for example with GitHub's **Code** > **Download ZIP**. Use only its `chim4` folder.
2. Put the `chim4` folder's contents (`CHIM/Plugins/mind-poisoning/`) into one MO2 or Vortex mod and enable it. There is no ESP, Papyrus or SKSE part.
3. Start Skyrim with CHIM connected. CHIM uploads the plugin, creates its tables and turns it on.
4. Change settings in game under CHIM menu > **Plugins**, or on the server's **Server Plugins** page.

Do not install the CHIM (Legacy) `mind_poisoning` package on a CHIM server; it is a different plugin system. Until a release ships the CHIM build, CHIM's **Server Plugins** page may show the newest CHIM (Legacy) release as this plugin's latest version. Those release files are for CHIM (Legacy); keep using the `chim4` folder.

## What it does

- **Player gossip:** the NPC the player speaks to judges the people the player names. Only the player's own direct lines count (typed or spoken), not a book summary, an inspection or a line said for the player.
- **NPC gossip:** when one NPC speaks to another, the listener judges the people named.
- **Overhearing (off by default):** up to four other NPCs present for an NPC-to-NPC line are judged in the same call. With more than four, only the addressed listener is judged.
- **Private Conversation reflections:** a compatible plugin can hand over an NPC's private reflection (1 to 24 spoken lines). The reflecting NPC's own opinions of the people it names may change.
- **Letters:** a compatible letter plugin (Sealed Fates) can hand over a letter an NPC read. The recipient's opinions of the claimed sender and the people named may change. A gift helps the sender only when Sealed Fates confirms it was the player's own delivered gift, and then by +1 at most.
- **Opinions:** affinity from −100 to +100, changed by −5 to +5 per judgment, plus an optional relationship type (the CHIM (Legacy) type list). Romantic, familial and professional types are not replaced by a passing feeling.
- **Who keeps their opinions:** an NPC whose AI is off or whose profile is locked in the NPC editor is not judged, as in CHIM (Legacy). The NPC, its AI switch, its lock and each named person's name are checked again just before the write.
- **Prompts:** each NPC's prompt lists its strongest opinions, marked as hearsay. The judgment model also sees the relation, note, best and worst texts the NPC's author wrote for a named person (the NPC's sentiment seed).
- **Page:** Server Plugins > Mind Poisoning > **Open** shows the newest judgments, with search by name, result and source filters, **Auto-Refresh** and **Download Export** (JSON). The NPC editor has an **Opinions** tab per NPC. Both are read-only.
- **Routes:** `GET /api/v1/plugin/mind-poisoning/interactions?limit=50&listener=<id>&q=<name>&status=<result>&source=<player|npc|reflection|written>`, `GET .../export` with the same filters (up to 1,000 rows), and `GET .../opinions/<character id>`.

The model gets the same strict rules as CHIM (Legacy): only names found in the text are candidates, every candidate gets a judgment, evidence must be an exact excerpt of the text, and any broken judgment refuses the whole answer. Repeated claims with no new evidence should earn zero.

## For plugin authors: services

Other plugins list `"suggests": {"mind-poisoning": "^0.1"}` and call `$context->service('mind-poisoning', '<name>')`, which is null when Mind Poisoning is missing or off. The full contract (payloads, statuses, reason codes) is in [SERVICES.md](SERVICES.md).

| Service | Version | Methods |
|---|---|---|
| `reflection` | 2 | `version()`, `capability()`, `submit(['playthrough_id', 'actor_id', 'lines' => [['event_id', 'text_sha256']], 'ref'?])`, `status($reflectionId)` |
| `written_evidence` | 1 | `version()`, `capability()`, `submit($envelope)` (`written_evidence_v1`), `status($playthroughId, $documentId)` |
| `opinions` | 1 | `version()`, `opinionsOf($npcId)`, `relation($npcId, 'player' or 'npc:<id>')` |

`submit()` never calls a model and is safe in any hook: it checks the shape, claims the work once and wakes the **evaluate** worker, which checks the source against chim's stored lines or events and makes the model call. Results hold ids, names and numbers, never dialogue or letter text. A letter body is kept only until the worker finishes; up to 160 bytes of evidence per judgment stay, as for gossip. The page, the routes and the export leave that evidence out.

## Settings

| Setting | Default | What it does |
|---|---|---|
| Evaluate Gossip | On | Off pauses new judgments of every kind (the CHIM (Legacy) pause file). Saved opinions stay. |
| Judgment Model | Global | The model that judges. Each judged line, reflection or letter is one extra call. |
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
| Player input modes (`inputtext` family) | The heard line's `input_mode`: `standard` or `voice` |
| Core relationship map (`aff`, `type`) | The plugin's own data on each NPC (`npcData`), which follows saves; other plugins read it through the `opinions` service |
| Relationship `relation`, `note`, `best`, `worst` | The NPC's sentiment seed texts for that person |
| `chimInteractionState()` (AI interaction on) | The NPC's own AI switch |
| `lock_profile` | The same NPC profile lock |
| Plugin ledger, INIT fence and restore policy | `npcData` rewinds with saves; the plugin's tables are rewound on `save.loaded` and keyed by event and owner, so nothing is judged twice. Work a load discarded is not applied, and a judgment written after the loaded save was made leaves the history on that load, because the restored opinions do not hold it |
| `mindPoisoningEvaluateReflection()` (v1) and `mindPoisoningEvaluateReflectionReply()` (v2) | The `reflection` service (version 2; one line is v1) |
| Written-evidence API v1 and the `eventlog` `written_evidence_v1` source | The `written_evidence` service, fed by Sealed Fates' `letter_read` event |
| Sealed Fates gift helper | Sealed Fates' `written_evidence` service, `confirmedPlayerGift()` |
| `openrouterjson` connector only | Any chat connector, through the **Judgment Model** setting |
| `data/mind_poisoning.json` pause file | **Evaluate Gossip** setting |
| `chimSetGeneralSetting` overhearing switch | **Include Overhearing NPCs** setting |
| Core prompt reads relationships | The `mind_poisoning_opinions` prompt section |
| Read-only dashboard and **Download filtered plugin log** | The plugin page (search, filters, auto-refresh), the NPC editor tab and the JSON export |
| `log/chim.log` request summaries | chim's log under `Plugin:mind-poisoning`, without dialogue text |

## Not ported

- **Intimacy arrangements** (`intimacy.php`, `intimacy_request.php` and the arrangement read API). Their one consumer is SHARMAT, which is not part of this port. CHIM's child signal is `isChild`, read only from the race the game sent and null when unknown. CHIM (Legacy) also used SHARMAT's list of recognized child names, which catches child NPCs on adult races. Without it the child check would be weaker than the one this feature was reviewed with, so the feature stays out rather than ship a weaker safeguard.
- **Manual relationship locks** (`relationships_locked`): CHIM has no such per-NPC flag. The profile lock is respected.
- **The JSONL request log and its observer** (`RequestLog::observe`, Private Conversation's revision 2 importer): the services' `status()` replaces them.
- **Restore-policy switches** (`NEVER_CLEAR_RELATIONSHIP_DATA`): opinions always follow saves in CHIM.

## Limits

- Opinions are this plugin's own. CHIM's core features do not read them; other plugins can, through the `opinions` service.
- The AI switch, profile lock and sentiment seed are read from chim's NPC table, because the plugin API has no reader for them. A future chim that renames those columns makes the check fail closed (nothing is judged) and the notes empty.
- A reflection's lines must be among the 100 newest dialogue lines the reflecting NPC was present for (from any speaker) when the worker runs, and a letter's exposure event among the recipient's 100 newest events.
- A gossip judgment the worker wrote after a save was made is lost when that save is loaded, as the NPC's opinions rewind. The line is not judged again; its row leaves the history. A reflection or letter can be submitted again.
- The model may still mistake ordinary words for names, and its judgments are unverified.
- Uninstalling with **Delete data** removes the tables and the opinions saved on NPCs.
