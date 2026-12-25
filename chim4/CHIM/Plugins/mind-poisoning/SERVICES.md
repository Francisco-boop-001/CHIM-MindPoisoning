# Mind Poisoning services (CHIM plugin API 1.x)

Plugin `mind-poisoning` (CHIM port of Mind Poisoning 0.1.32). Contract revision **4**.

Mind Poisoning offers three plugin services. They replace the CHIM (Legacy) PHP functions
`mindPoisoningEvaluateReflection()` (reflection API v1), `mindPoisoningEvaluateReflectionReply()` (v2) and the
written-evidence API v1 (`writtenEvidenceCapability/Status/enqueue/evaluate`).

| Service | Version | For | Replaces |
|---|---|---|---|
| `reflection` | 2 | Private Conversation | Reflection API v1 (one line) and v2 (up to 24 lines) |
| `written_evidence` | 1 | Sealed Fates (producer) | Written-evidence API v1 |
| `opinions` | 1 | Anyone (read-only) | The core relationship map CHIM (Legacy) plugins read |

## How a consumer finds a service

1. In `plugin.json`, list Mind Poisoning as optional:

   ```json
   "suggests": {"mind-poisoning": "^0.1"}
   ```

   (Use `requires` only if your plugin cannot work without it.) Without the entry, `$context->service()` throws
   `\InvalidArgumentException`.
2. In a handler (never in `register()`):

   ```php
   $reflection = $context->service('mind-poisoning', 'reflection');
   if ($reflection === null || !method_exists($reflection, 'version') || $reflection->version() !== 2) {
       // Mind Poisoning is missing, off, auto-disabled, outside "^0.1", or too old: skip quietly.
   }
   ```

   `null` means absent, switched off, failed or out of the suggested range. The draft 0.1.0 without services also
   answers `null` (no such service name). Always check `version()` before calling anything else.
3. Do not type-hint Mind Poisoning's classes in your own code: the object is a `MindPoisoning\ReflectionService`,
   `MindPoisoning\WrittenEvidenceService` or `MindPoisoning\OpinionsService`, but your plugin must load without
   Mind Poisoning. Call the methods below only.

## Error behaviour (all services)

- Methods **never throw** for bad input or missing data. They return an array with a fixed `status` and a fixed
  snake_case `reason` code. Treat any status you do not know as a failure.
- A thrown `\Throwable` can still escape on a real server fault (for example a database outage). Wrap calls in
  `try { ... } catch (\Throwable) { ... }` so it does not count as a failure of **your** plugin.
- `submit()` is cheap and safe in any handler, including filters the game waits on: it validates the shape, writes
  one claim row and wakes Mind Poisoning's `evaluate` worker. It never calls a model. The model call and the opinion
  write happen later in that worker (usually within seconds).
- `submit()` is idempotent: the same registration or document returns the existing claim with its current status,
  also after the worker finished it or when two identical calls run at once. It never causes a second judgment.
  The one exception: when a loaded save removed the claim (`status()` answers `unknown`), a new `submit()` is a new
  claim.
- Results never contain dialogue, letter text, prompts or model prose; `changes` carries only ids, names and numbers.

Statuses used by `submit()` and `status()`:

| `status` | Meaning |
|---|---|
| `queued` | Accepted; the worker has not finished it yet (waiting or being judged) |
| `applied` | Judged; at least one opinion or type changed |
| `unchanged` | Judged; every judgment was zero or kept |
| `skipped` | Valid but nothing to judge (`no_subjects`, `plugin_paused`, `interaction_off`, `profile_locked`, `line_rewound`, ...) |
| `invalid` | Refused: bad shape, wrong scope, source mismatch, the model's answer was refused (`reason` says which) |
| `failed` | Model or storage failure; not retried automatically |
| `unknown` | `status()` only: no such claim (never submitted, or a loaded save removed it, see below) |

## `reflection` service (version 2)

The reflecting NPC's **own** opinions change from what it said in a private reflection. Private Conversation picks
the lines; Mind Poisoning checks them against chim's stored speech and judges them with one model call.

```php
interface ReflectionApi
{
    /** Always 2. */
    public function version(): int;

    /** @return array{version: int, max_lines: int, max_text_codepoints: int, max_text_bytes: int, max_subjects: int} */
    public function capability(): array;   // {2, 24, 2000, 8000, 8}

    /**
     * @param array{playthrough_id: string, actor_id: int, lines: list<array{event_id: int, text_sha256: string}>, ref?: string} $registration
     * @return array{status: string, reason: string|null, reflection_id: string|null}
     */
    public function submit(array $registration): array;

    /** @return array{status: string, reason: string|null, changes: list<array<string, mixed>>} */
    public function status(string $reflectionId): array;
}
```

Registration, exact keys (`ref` optional):

| Key | Rule |
|---|---|
| `playthrough_id` | The active playthrough id (`core()->playthrough()['id']`) |
| `actor_id` | The reflecting NPC's character id (> 0). The player cannot reflect. |
| `lines` | 1 to 24 tuples, in spoken order. v1 is the same call with one tuple. |
| `lines[].event_id` | The chim event id of a **spoken** dialogue line by `actor_id` (the `eventId` of `dialogue.line.spoken`). Strictly increasing, unique. |
| `lines[].text_sha256` | Lowercase hex SHA-256 of that line's `trim(payload.text)`, as your plugin saw it in `dialogue.line.spoken`. Binds the registration to the exact words. |
| `ref` | Optional correlation id of yours, 1 to 64 chars `[A-Za-z0-9_.:-]`, stored and echoed in `status()` |

`reflection_id` is `r:<playthrough_id>:<actor_id>:<final event_id>`.

What Mind Poisoning checks (the CHIM version of the legacy checks):

- In `submit()`: exact shape and limits (`registration_invalid`, `too_many_lines`), active playthrough
  (`scope_stale`), Evaluate Gossip on (`plugin_paused`, status `skipped`), and that no line was registered before
  (`line_already_registered`, status `invalid`; one line counts in one reflection only).
- In the worker, before the model: every line is among the 100 newest dialogue lines the actor was present for
  (from any speaker, so a busy scene shortens the window), spoken by the actor, with the same SHA-256
  (`source_unmatched`, `source_mismatch`); joined text (one space) at most 2,000 code points and 8,000 bytes
  (`too_large`); the actor is a registered, living NPC with AI on (`interaction_off`) and no profile lock
  (`profile_locked`); 1 to 8 people named (`no_subjects` skipped, `too_many_subjects` invalid).
- After the model: the answer passes the strict judgment parser (reason = the parser's code); Evaluate Gossip is
  still on; the same playthrough is still active and the lines still stand (`line_rewound`, skipped); every subject
  still has the same name (`subject_stale`); AI and lock are re-checked. Then the opinions are written to the
  actor's NPC data, with the same −5..+5 and type rules as gossip.

Timing: register after the **last** line of the reflection was spoken (for example in `dialogue.line.spoken` for
the final line, or `dialogue.reply.completed` once you have all the line events). Lines must be spoken before
`submit()`; a line still pending is `source_unmatched`.

Mind Poisoning's ordinary gossip judge never judges the reflecting NPC's own lines for the reflecting NPC (a speaker
never judges itself), so a registered reflection is not counted twice. A listener NPC who heard the lines is still
judged as ordinary gossip.

## `written_evidence` service (version 1)

One NPC read one letter. The recipient's opinions of the claimed sender and of people the letter names may change.
Mind Poisoning is a recipient-side judge only: it does not deliver, store or show letters.

```php
interface WrittenEvidenceApi
{
    /** Always 1. */
    public function version(): int;

    /** @return array{version: int, envelope: string, max_body_codepoints: int, max_body_bytes: int, max_attachments: int, recipient_only: bool, gift_proof: string} */
    public function capability(): array;   // {1, "written_evidence_v1", 2000, 8000, 16, true, "chim-sealed-fates:written_evidence.confirmedPlayerGift"}

    /**
     * @param array<string, mixed> $envelope The written_evidence_v1 envelope below.
     * @return array{status: string, reason: string|null, evidence_id: string|null}
     */
    public function submit(array $envelope): array;

    /** @return array{status: string, reason: string|null, changes: list<array<string, mixed>>} */
    public function status(string $playthroughId, string $documentId): array;
}
```

Envelope `written_evidence_v1`, exact keys:

| Key | Rule |
|---|---|
| `schema` | `"written_evidence_v1"` |
| `document_id` | Canonical lowercase UUID of this letter. One document is bound to one exposure event and one recipient per playthrough. |
| `playthrough_id` | The active playthrough |
| `event_id` | The chim event that records the exposure, from `core()->recordEvent()` (Sealed Fates: the `plugin.chim-sealed-fates.letter_read` event id). The recipient must be in its `charactersPresent`. Never a dialogue line: the claim key is (event, recipient). |
| `recipient_id` | The reading NPC's character id |
| `sender` | `{"kind": "player"}`, `{"kind": "npc", "id": <character id>}` or `{"kind": "unknown", "name": "<1-128 chars>"}`. A claim, not proof. |
| `body` | The letter text: 1 to 2,000 code points and 8,000 bytes of UTF-8 |
| `attachments` | 0 to 16 `{"form_id": "<1-300 chars>", "quantity": <1..1000000>}` confirmed enclosed, with an optional `"name": "<1-128 chars>"` shown to the model instead of the form id |

`evidence_id` is `w:<playthrough_id>:<document_id>`. A second `submit()` of the same document with the same event
and recipient returns the existing claim; with another event or recipient it is `invalid` /
`document_identity_conflict`. A new exposure needs a new `document_id`.

Checks in the worker: the exposure event is among the recipient's 100 newest events and lists the recipient
(`source_unmatched`); recipient AI on and no profile lock; the sender NPC exists (`sender_unmatched`); third parties
are found in the body by the same name rules as gossip; at most 8 subjects. After the model, the same re-checks as
for reflections, including `line_rewound`.

## Saves and loads (both services)

- A load to before the claim's submit removes the claim, with its lines or document binding: `status()` answers
  `unknown`. So a line or exposure that a load discarded before the worker ran ends as `unknown`, never as
  `line_rewound`.
- `line_rewound` (`skipped`) comes only after the model call, when the active playthrough changed while the model
  was answering.
- An `applied` claim whose opinion write the loaded save does not hold (the worker wrote it after the save was made)
  is removed on that load too, because the NPC's restored opinions no longer contain it. `status()` then answers
  `unknown`, and the same registration or document can be submitted again.

**Gift proof (Sealed Fates).** When a letter has attachments and `sender.kind` is `player`, Mind Poisoning asks the
producer, and only the producer, whether the gift is real. Mind Poisoning lists `chim-sealed-fates` (`"*"`) in its
own `suggests` and calls, in its worker, the method the Sealed Fates CHIM port defines:

```php
$evidence = $context->service('chim-sealed-fates', 'written_evidence');
$verified = $evidence !== null && $evidence->confirmedPlayerGift($documentId, $recipientId) === true;
```

- Verified (exact `true`): a non-negative judgment of the Player subject becomes a requested `+1` (the 0.1.31
  rule); a negative judgment stays; no type change is inferred.
- No proof (service missing, false, a throw, anything else): the claimed sender subject gets no positive delta and
  no type change. Other subjects are judged as usual. Text-only letters (no attachments) are not affected.

**Sealed Fates document to envelope**, after Sealed Fates recorded `letter_read`:

| Envelope | From the Sealed Fates document |
|---|---|
| `schema` | `"written_evidence_v1"` |
| `document_id`, `playthrough_id`, `body` | Same fields |
| `event_id` | `event_id` (the `letter_read` event); do not submit while it is null |
| `recipient_id` | `recipient.id` |
| `sender` | `claimed_sender`: kind `player` → `{"kind": "player"}`; kind `npc` with an id → `{"kind": "npc", "id": <id>}`; otherwise `{"kind": "unknown", "name": <name>}` |
| `attachments` | `attachments` as they are (`{form_id, quantity}`); add `name` if you have the item's name |

`gift`, `origin`, `receipt`, `delivered_gamets` and `exposed_gamets` are not sent: Mind Poisoning asks
`confirmedPlayerGift()` instead of trusting a flag.

**Other letter judges** (such as Sworn & Scorned): if your plugin also judges letters, offer your own `written_evidence` service with this same
envelope and methods, so a producer can hand the same envelope to every recipient plugin it finds.

## `opinions` service (version 1, read-only)

CHIM has no core affinity, so other plugins read Mind Poisoning's opinions here.

```php
interface OpinionsApi
{
    /** Always 1. */
    public function version(): int;

    /**
     * Every valid opinion the NPC holds, by subject token ("player" or "npc:<character id>").
     * @return array<string, array{name: string, affinity: int, type: string, updated_gamets: int, event_id: int}>
     */
    public function opinionsOf(int $ownerId): array;

    /** One opinion, or the neutral default {affinity: 0, type: "neutral"} when none is stored. */
    public function relation(int $ownerId, string $subject): array;
}
```

Affinity is −100..+100; type is one of the CHIM (Legacy) relationship types (`neutral` by default). Values follow
saves (they live in Mind Poisoning's NPC data). Reading never calls a model or writes anything.

## Not offered

- **Intimacy arrangement API** (legacy `mindPoisoningReadIntimacyArrangement`): not ported. Its only consumer is
  SHARMAT (out of scope), and CHIM's child signal is race-only (`isChild`, null when unknown), weaker than the
  legacy SHARMAT name-list check. See the plugin README.
- **Request observer / diagnostic JSONL** (`RequestLog::observe`, the PCV revision 2 importer): replaced by
  `status()`; there is no JSONL log in CHIM.
