# schoolaid/assistant

The panel assistant engine shared by SAID apps: an agent loop that calls the app's own MCP tools
in process, as the person using the panel and with their permissions. Every write ends in a
preview; only that person's click on Confirm runs it.

**Status: generated from MarketAid.** The engine still lives in MarketAid
(`app/Modules/Assistant`) and this package is produced from it. SchoolAid requires it (on a
branch, as `panel_assistant`); MarketAid does not yet.

## How the source gets here

MarketAid is the source of truth until it switches to this package. Regenerate after every change
there:

```bash
php bin/sync-from-marketaid.php /path/to/marketaid          # copy and rewrite the namespace
php bin/sync-from-marketaid.php /path/to/marketaid --check  # write nothing; exit 1 on blockers
vendor/bin/pest
```

- `src/` and `database/factories/` are generated: do not edit them here, the next sync overwrites
  them. Change the code in MarketAid.
- `overrides/` holds the files this package owns (its service provider and `DenyAllAttachmentGate`).
  The sync copies them over the generated ones. `config/`, `database/migrations/` and `tests/` are also the package's own;
  `resources/lang/` is copied from MarketAid.
- What stays in MarketAid is listed in its `tests/Unit/Assistant/AssistantBoundaryTest.php`
  (`ASSISTANT_HOST_FILES`, plus the module's `Host/` folder). The sync reads that list.
  [`docs/left-in-marketaid.md`](docs/left-in-marketaid.md) says why each group stays.
- A blocker is a reference from the engine to a class that is not in this package. The package is
  usable only with none.

## What an app has to provide

The engine talks to the app only through `SchoolAid\Assistant\Contracts`. The app binds each one
in its own service provider:

| Contract | What the engine asks the app |
|---|---|
| `Workspace` | Which workspace it runs in, which exist, how to enter one, where platform tables live |
| `ToolSource` | The MCP server's tools and instructions, which tools write |
| `WritePreviews` | Whether a preview can be offered, how to discard its token, how long it lives |
| `ToolCallLog` | Where each tool call is recorded |
| `PanelScope` + `PanelSnapshot` | Run code as the person in the panel, with their scope; `principalKey()` is who sent the message as `{table}:{id}` |
| `Instructions` | The fixed prompt and the context of each message |
| `AccessGate` | Who may use it, who may configure it, the platform's monthly budget |
| `BudgetAlerts` | Who is warned when usage crosses its threshold |
| `EntityLabels` | How the records a conversation touched are shown, and whether the person can see each one |
| `EntitySearch` | The records a person can attach to a message with `@`, found by text, grouped. Give `model_key` only to a type that uses it: a ref whose key changes nothing is dropped |
| `PreviewDetails` | A preview as staff reads it on the Confirm card |
| `PlatformGrant` | The platform's switch and budget for a workspace, by id |
| `GuideScreens` | The panel screens a guide page talks about, as a given person sees them |
| `Letterhead` | The name and logo on the PDFs the assistant builds |
| `LinkReading` | Whether this API call declares `web_fetch` (reading the links the person pasted), and what to do when Anthropic rejects it. The engine's `AssistantLinks` answers it from the platform table, per workspace: bind it as it is, or wrap it to warn someone |
| `TurnBudget` | Which budget a turn spends against. The package binds the engine's `AssistantBudget` (the workspace's cap and the one per person) |
| `OutputRequests` | Whether the model sees and may ask for charts and files. The package binds the engine's `AssistantExportRequester` (all of them) |
| `AttachmentGate` | Who is the platform's (attaches with the `extended` profile, without the workspace's switch), who has the permission to attach, and which of a list of user ids are the platform's (in one query). The package binds `DenyAllAttachmentGate`: nobody attaches until the app binds its own |

MarketAid's implementations are the reference: `app/Modules/Assistant/Host/` there. The package
binds `TurnBudget`, `OutputRequests` and `AttachmentGate` itself; an app may bind its own over them. An app that
registers an audience of its own (`AudienceContracts::register()`) gives it `links` and `budget`
too, or the runner of that audience throws `LogicException`.

## Installing it in an app

The assistant has one name in the app: its config key, its translation file, the prefix of its
tables and its rate limiter. The default is `assistant`. An app that already has something called
"assistant" registers another name, in the `register()` of its own provider, and binds the
contracts there:

```php
AssistantNaming::use('panel_assistant');   // config('panel_assistant.*'), tables panel_assistant_*
```

```bash
php artisan vendor:publish --tag=assistant-config       # config/<name>.php, with the engine defaults
php artisan vendor:publish --tag=assistant-lang         # lang/<locale>/<name>.php
php artisan vendor:publish --tag=assistant-migrations   # the workspace and platform tables, and their later changes
```

Then, in the app:

- **Routes**: call `AssistantRoutes::panel($prefix, $namePrefix)` inside the route group where the
  session, the person and the workspace are already resolved. The package registers the rate
  limiter (per workspace and person) under the assistant's name. To let the staff read a shared
  conversation, also call `AssistantRoutes::shared($prefix, $namePrefix)`, with the same prefix and
  names, behind the panel's session and workspace (see «Sharing a conversation»).
- **Policy**: register the app's policy for the five workspace models; a conversation and what
  hangs from it belong to their author.
- **Queue**: a connection and a queue both named `assistant`, with their own worker.
- **Schedule**: `assistant:resume-stale-turns` every minute (it picks up a step whose worker
  died) and `assistant:prune` daily.
- **Config**: fill in what is the app's own in the published file: `core_tools`, `tool_groups`,
  `panel_only`, `undo`, `entities`, `suggestions`, and `tool_descriptions`: the engine describes
  its own four tools (`offer-choices`, `show-chart`, `export-file`, `export-document`) to the model
  with MarketAid's records and tool names, so another app writes its own. `exports.creator` signs
  the files it builds. The published translations carry MarketAid's
  texts for those sections; replace them.
- **Anthropic**: `anthropic.api_key`, `anthropic.url` and `anthropic.version` in the published
  config (`ANTHROPIC_API_KEY`…). Meilisearch comes from `scout.meilisearch.*`.
- **Texts of attached records and the `@` search**: `errors.assistant_mention_not_available`,
  `validation.mentions_*` and `validation.search_*` come with the published translations;
  `search_groups` is the app's own (the group names its `EntitySearch` returns).

### One database per workspace, or a single one

- **One database per workspace** (MarketAid): leave `workspace_column` null and run the workspace
  migrations in each workspace database; the platform migration runs on `Workspace::sharedConnection()`.
- **A single database** (SchoolAid): set `workspace_column` (for example `school_id`) before
  migrating, and `workspace_column_type` to `integer` when the ids are numeric. Conversations, turns, messages, confirmations and exports then store the workspace
  where they were created and are read only from it; outside a workspace they return no rows.
  A command that must read across workspaces asks with `withoutGlobalScope(WorkspaceScope::class)`.
- Queued jobs remember the workspace where they were dispatched and re-enter it with
  `Workspace::run()`.

`tests/SingleDatabase/` installs the package as a single-database app with another name: it runs
the migrations and checks that rows do not cross between workspaces, and that config,
translations, routes and the limiter follow the name.

### Long conversations

A conversation is closed when its last request reached `max_conversation_input_tokens`. Set
`summarize_at_input_tokens` (null by default: off) and a conversation past that size is summarized
when its next turn starts instead: the engine asks the model for the summary itself, stores it as
a `summary` message that the panel never lists, and builds the history from the latest one.

- `summary.max_tokens` caps the summary call; `summary.instructions` replaces the engine's
  instructions (`ConversationSummary::DEFAULT_INSTRUCTIONS`).
- No migration: `kind` is a string column.
- **Switch it on in a later release than the one that brings this version.** A version without the
  `summary` kind cannot read a summarized conversation, so no image older than this version may be
  left to roll back to.
- A summary that fails never stops the turn; with summaries on, the size cap closes a conversation
  only after a failed attempt.

`tests/SingleDatabase/ConversationSummaryTest.php` runs whole turns against a scripted Messages
API (`tests/Fixtures/ScriptedTurn.php`).

## Attached records and the `@` search

A message may carry up to 10 records (`mentions: [{type, id, model_key?}]` with `content`). The
engine labels each one again with `EntityLabels`, as the person: one that does not come back is
refused with 422 `assistant_mention_not_available`. They are stored in `messages.payload`, shown in
the history and given to the model as one line each (type, id, label).

`GET {prefix}/entities/search?q=&conversation=` feeds the panel's `@` picker: with two characters or
more it asks the app's `EntitySearch` for at most five per group; with less and a conversation, it
offers that conversation's records, newest first. Everything goes through `EntityLabels`, so only
what the person can see comes out. `GET {prefix}/entities/label` (`refs`, shaped like `mentions`)
labels the records the panel opens the assistant with.

## Reading links

The assistant can read the links a person pastes with Anthropic's `web_fetch` server tool: Anthropic
downloads the page inside the same API call (never the app's servers) and the answer brings the
read and its citations, stored and sent back like any other block.

- **Off by default, per workspace.** The switch is `links_enabled` on the platform table
  `<name>_tenant_settings`, a row per workspace id. `AssistantLinks::setEnabled($workspaceId, true)`
  turns it on (and clears a rejection), `false` turns it off; `AssistantLinks::state()` says
  `{enabled, available, unavailable_at, last_error}` for the current workspace.
- **What goes in the request.** While `LinkReading::offered()` says yes, every call declares the tool
  (`links.*` in the config: `web_fetch_20250910`, 3 uses per call, 20,000 tokens of a page's text,
  citations on) and ends the system prompt with `WebFetchTool::INSTRUCTIONS`, which
  `tool_descriptions.web_fetch` replaces. `url_sources` lets it open only what the person wrote:
  neither the URLs in tool results nor those in a page it read. A PDF comes in whole
  (`max_content_tokens` cuts only text): the monthly cap and the conversation size cap bound it.
- **The step.** A read is a step of the turn, `steps.web_fetch` in the translations: `error` when
  the API could not open the link, `pending` while the call is paused.
- **When Anthropic rejects it** (a 400 that names web fetch: the key's organization turned it off in
  its console), the call is repeated once without the tool, its instructions and the read blocks
  of the history, so the turn still answers. `LinkReading::rejected()` is called: `AssistantLinks`
  marks the row (`links_unavailable_at`, `links_last_error`) and stops offering the tool for
  `links.retry_after_hours` (24), then tries again. Turning the switch on again clears the mark.
  The error is kept cut to the 500 characters of `links_last_error` (by character, never splitting
  UTF-8), so a long 400 still leaves the mark on a strict MySQL.
- **Switching it off** keeps what was read in the history; the API accepts it without the tool.

## Files and images in the chat

A person can attach files to a message: images (jpg, jpeg, png, webp, gif), PDF, Word (.docx),
spreadsheets (.xlsx, .csv) and text (.txt, .md). Each one is uploaded first, checked and prepared,
and stored once; the message carries a reference and the transcript puts the real block (an image
or a document) in every step of the turn, so the history is never stored in base64.

- **Upload:** `POST {prefix}/attachments` (multipart `file`, rate limited) checks the type (extension,
  MIME and magic bytes), the size and the pages or rows of the person's profile, prepares it (an
  image re-encoded with GD under `image_max_edge`, without EXIF; a .docx, sheet or text as text; a
  PDF as it is), counts its tokens with Anthropic's free `count_tokens` and stores the original
  and what the model reads on the private `attachments.disk`, under
  `{directory}/{workspace}/{Y}/{m}/{id}/`. It answers 201 with the chip, or 403
  `assistant_attachments_denied`, 409 `assistant_api_key_invalid`, 422 with a `code`
  (`assistant_attachment_type|too_large|unreadable|too_long`), 429 `assistant_attachments_per_hour`
  or 503 `assistant_attachment_count_failed`. `DELETE {prefix}/attachments/{id}` removes one that
  was never sent; `GET {prefix}/attachments/{id}/download` gives back the original. Only its owner
  reaches a file, and only in the workspace where it was uploaded (404 for everyone else).
- **Send:** `POST {prefix}/conversations/{id}/messages` takes `attachments: [id…]` (up to
  `max_files`; a message may be only files). The files go after the attached records and before
  the text, each after a label with its name, kind, pages and id. The sender refuses a file that is
  not the person's, expired, rejected or already sent (422 `assistant_attachment_not_available`),
  and a message or conversation over its profile's caps (422 `assistant_attachments_too_long`,
  `…_too_heavy`, `…_dont_fit`).
- **Quote:** the same endpoint takes `cited_attachments: [id…]`, files already sent in a message of
  this conversation (see «Imagen N» below).
- **History and panel:** each `user` message lists its `attachments` and its `cited_attachments`; `GET {prefix}/suggestions`
  carries `attachments` (`can_attach`, the profile, its caps, `accept`, `types`; or `can_attach:
  false` and `reason`), which is what the composer reads.
- **When the API rejects a new file** (a 400 on a request whose files it never accepted), they are
  marked `rejected`, the model reads a fixed text instead and the step is repeated once.

### «Imagen N» and quoting a file

- **Numbers per conversation, in two series** (`AssistantAttachmentKindEnum::series()`): images are
  «Imagen 1», «Imagen 2»…; everything else «Documento 1»… A file takes its number when it is sent,
  in the order of `attachments`, after the highest of its series, and keeps it in `number` (a column
  of the package's migration `2026_12_05_120000`). Files sent before 0.6.0, and files uploaded and
  not sent, have none.
- **The panel** reads the number in `number` and `label` of each file (`label` comes from the
  app's translations, `attachments.labels.image|document`, in the request's locale: «Imagen 2»,
  «Document 1»), and foresees the draft's numbers with `next_attachment_numbers` (`{image,
  document}`) of each conversation (on create, in the list and in `conversation` of `GET …/messages`).
- **The model** reads the same label, fixed in Spanish, before each block: `[Imagen 2
  («captura.png») · id …]`; `AssistantAttachments::INSTRUCTIONS` tells it to refer to files that way.
- **Quoting:** `cited_attachments: [id…]` on send (not with `choice_id`, never an id that is also
  in `attachments`, both together up to `max_files`; `content` may be missing) sends a file of an
  earlier message of the same conversation to the model again, with its number and «citada de un
  mensaje anterior», without uploading it. It must be the person's, in this workspace and
  conversation, sent, `ready` and not expired; otherwise 422 `assistant_cited_attachment_not_available`
  with `cited_attachments: [ids]` and a `message` that says which one and why (expired, rejected)
  only when it is the person's. It counts against the caps like a new file, and goes through the
  same three keys (403). The message keeps it in `payload.cited_attachments`; the history lists it
  in `cited_attachments`, with its number of origin and its status of today.

### Who attaches: three keys

1. **The global switch** (`AssistantGlobalSettings`, a row on the platform table
   `<name>_global_settings`). While nobody saves it, `attachments.enabled` rules (the env, off by
   default); once saved with `setAttachmentsEnabled($enabled, $updatedBy)`, the row rules, to switch
   on and to switch off, without a deploy. Off, nobody attaches and what conversations already sent
   reaches the model as a fixed text instead of the file. The package binds the service `scoped`:
   it reads the table once per Octane request or queued job, so a saved switch reaches every worker
   at its next step. `attachmentsState()` gives `{enabled, source: central|env, env_enabled,
   updated_by, updated_at}` for the app's platform screen.
2. **The workspace's switch:** `attachments_enabled` on the platform table `<name>_tenant_settings`,
   off by default; `AssistantSettingsUpdater::updateTenant(…, attachmentsEnabled: true)` writes it.
3. **The app's `AttachmentGate`:** its platform people attach anywhere with the `extended` profile;
   everyone else needs the workspace's switch and `hasAttachPermission()`, with the `standard`
   profile. The default gate denies both.

### Config, memory and pruning

- `attachments.*` (defaults in `config/assistant.php`): the disk (private, like `exports.disk`),
  `ttl_days` (30), `orphan_hours` (24), `per_hour` (30), the accepted types, and the two profiles:
  `standard` 10 MB per file, 20 PDF pages, 5 files, 90,000 tokens per message, 20/32 MiB of request
  body per message/conversation; `extended` 25 MB, 60 pages, 300,000 tokens, a conversation of
  400,000 input tokens and 40/64 MiB.
- Config merges only at its first level: an app that sets `attachments` in its published file
  replaces the whole block, so it copies all of it.
- `attachments.memory_limit` (384M, `ASSISTANT_ATTACHMENTS_MEMORY_LIMIT` in the package's file) is
  raised, never lowered, for a step of the turn and for an upload while the global switch is on: a
  step builds the whole history with every PDF and image in base64.
- `assistant:prune` deletes, in every workspace, what was uploaded and never sent after
  `orphan_hours`, marks `expired` what passed `ttl_days` (its objects go, its row stays for the
  history) and removes the objects of a pruned conversation before its cascade.
- GD, `ZipArchive` and `DOMDocument` are PHP extensions (`ext-gd`, `ext-zip`, `ext-dom`); xlsx is read
  with PhpSpreadsheet, which `maatwebsite/excel` brings. Without `exif` a phone photo may keep its
  rotation; it is still read.

### For the app's instructions and tools

- End the system prompt with `AssistantAttachments::INSTRUCTIONS` (what a file is and is not, and
  to pass its id to a tool that asks for one), always: it sits in the cached prefix.
- A tool of the app that uses a file (for example, attaching it to a record) takes the id from the
  label and resolves it with `AssistantAttachmentResolver::forCurrentUser($id)`, which checks again
  owner (`Auth::user()`: the tool must run authenticated as the person, as `PanelScope::run()`
  does), workspace, `ready` and expiry, and returns null otherwise; `readStream($attachment)` gives
  the original. The global switch does not stop it: the file was uploaded while it was on.

`tests/SingleDatabase/AttachmentsTest.php` runs it as a single-database app: the default gate, the
global switch, uploads and sends that stay in their workspace, the real block in the step, pruning
and the migrations. `tests/SingleDatabase/AttachmentNumbersTest.php` runs the numbers and quoting:
the migration of `number`, the labels from the published translations, and quotes that stay in
their workspace and conversation.

## The platform's keys in order, with rotation

The platform (`tenant_id` null on `<name>_api_keys`) may keep several Anthropic keys, in `position`
order. `AnthropicApiKeyResolver::candidates()` tries the available ones in that order and then
`anthropic.api_key` (the env); a workspace's own key, when the platform allows it, goes alone, as
before. When Anthropic answers a 400 saying the key reached its spend limit («usage limit», with
the date it comes back, or the first of next month) or its credit is too low (24 hours), the
engine marks the key `exhausted_until` (the env key in the cache), skips it until then and repeats
the same request with the next one. With none left, the turn ends with
`AssistantTurnRunner::KEYS_EXHAUSTED_MESSAGE` and is not reported. `AssistantApiKeys` gives the
app's platform screen `add()`, `deleteGeneral($id)` and `reorder($ids)` (422
`assistant_api_keys_order_invalid` unless it lists every platform key once); `state()` now carries
`position` and `exhausted_until`. The columns come with the package's migration
`2026_12_05_100000` (the existing platform key becomes the first). The engine sorts in PHP, so it
reads the keys before that migration runs, but it cannot save or mark a key without it: run it
before upgrading (see «Upgrading from 0.5.1»).
`tests/SingleDatabase/KeyRotationTest.php` runs it.

Since 0.7.0 `save($tenantId)` and `delete($tenantId)` take only a workspace's own key (a string); the
platform's keys go by `add()`, `deleteGeneral($id)` and `reorder($ids)`. `reactivateGeneral($id,
$updatedBy)` gives back an exhausted platform key before its date (the platform raised its limit in
Anthropic's console): it clears `exhausted_until` and the mark's `last_error`, in the same position;
it answers false for an id that is not a platform key, and throws 422
`assistant_api_key_not_reactivatable` (on `errors.id`) for a key Anthropic rejected (`invalid`).
`tests/SingleDatabase/KeyReactivationTest.php` runs it.

Since 0.8.0 `add()` refuses a key that is already on the platform's list, in any state, before it
asks Anthropic: 422 `assistant_api_key_duplicate` on `errors.api_key`, with the text of
`settings.assistant_api_key_duplicate` (`:last4` is the repeated key's). It compares with each
platform key decrypted; a row that does not decrypt (another `APP_KEY`) does not count.
`tests/SingleDatabase/KeyReactivationTest.php` runs it too.

## Sharing a conversation

The author of a conversation may share it by a read-only link with the staff of the same workspace.
The link carries only a token (40 random characters), never the conversation's id.

- **Share:** `POST {prefix}/conversations/{id}/share` (registered by `AssistantRoutes::panel()`, with
  the assistant's access and rate limiter; only the author: the app's policy, `update`) answers 200
  with `{token, shared_at, up_to_message_id, is_current}`. The link is frozen at the last visible
  message; sharing again keeps the token and moves the cut forward. 422 `assistant_share_empty` with
  no visible message.
- **Stop sharing:** `DELETE {prefix}/conversations/{id}/share` answers 204. The token is dead for
  good (410 `assistant_share_revoked`); sharing again makes another one.
- **The conversation** carries `share` (the active link or null) in the list, on create and in
  `conversation` of `GET …/messages`; `is_current` false means the link does not show the latest
  messages. The panel builds the URL with the token on its own host.
- **Read:** `GET {prefix}/shared/{token}` and `GET {prefix}/shared/{token}/attachments/{id}/download`
  come from `AssistantRoutes::shared()`, which the app mounts behind its panel's session and
  workspace but **outside** the assistant's access: whoever reads needs neither the assistant's
  permission nor to be the author, and the link is still read if the workspace switches the
  assistant off. It gives `{title, shared_by: {name}, shared_at, messages}` up to the cut, without
  what is internal or only the author's (no `helpful`; the Confirm card without its preview, result
  or undo; an export without its download). 404 `assistant_share_not_found` for a token that does not
  exist in the workspace. The records of each message are labelled as the person who reads.
- **Its table** is `<name>_conversation_shares`, a workspace table (`workspace_column` in a single
  database, so a token of another workspace is not found), from the package's migration
  `2026_12_07_120000`. The engine reads it to list conversations: on MySQL a missing table (`42S02`)
  reads as no link, on SQLite or PostgreSQL it throws.

`tests/SingleDatabase/ConversationSharingTest.php` runs it as a single-database app.

## Upgrading from 0.8.0

0.9.0 requires `laravel/mcp` `^1.4` (it was `^0.5.9`), as MarketAid does since `97ff2085defe`
(2026-12-15). 0.5.9 has two advisories: PKSA-5q4v «Insecure OAuth Redirect» (< 0.9.6, in the
package's client registration for the MCP's OAuth) and PKSA-dy2g, SSRF (< 1.2.1, in the package's
MCP client). The engine is the one of 0.8.0 (MarketAid `6030494a76fd`, no sync): the classes it uses
(`Request`, `Response`, `ResponseFactory`, `Tool`, `Support\ValidationMessages`) keep their API in
1.4. No migration, no contract, no route, no config key, no translation. It is a minor version
because the app has to move its own MCP server to 1.x with it: `^0.8` does not take it.

1. **Update both, and only them:** `composer update laravel/mcp schoolaid/assistant` with
   `"laravel/mcp": "^1.4"` and `"schoolaid/assistant": "^0.9.0"`. laravel/mcp 1.4 needs Laravel
   `^12.41.1|^13.0` and `symfony/mime`, `symfony/process` and `symfony/yaml` `^7.4|^8.0`.
2. **What the assistant's tools see:** `Request::get()` reads with dot notation (`data_get`), in the
   chat as over MCP: `get('filters.status')` is the nested value, and an argument whose name has a
   dot no longer reads by that name. The bridge still turns an exception into an error result with
   only its class, and sends the model only a tool's name, description and input schema (1.x adds
   `title` and `annotations` to `toArray()`). `tests/Engine/McpToolBridgeTest.php` runs real tools
   through the bridge.
3. **What changes in the app's own MCP server** (not in this package; MarketAid's
   `docs/modules/platform/dev/api/mcp/` has the details):
   - `Laravel\Mcp\Server\Transport\JsonRpcRequest|JsonRpcResponse` moved to `Laravel\Mcp\Transport\…`.
   - `Request::sessionId()`, `setSessionId()`, the `MCP-Session-Id` header and the
     `SessionInitialized` event are gone. An app that logs the session id issues its own (MarketAid's
     `IssueMcpSessionId` middleware puts a UUID on each successful `initialize`).
   - `Mcp::web()` adds `ValidateOrigin`: a POST with an `Origin` that is not loopback, `app.url` or
     `mcp.allowed_origins` gets a 403 before authentication. Web clients go in that list (MarketAid:
     `https://claude.ai` and `https://claude.com`); a request without `Origin` passes.
   - `Mcp::oauthRoutes(registration: false)` leaves out the package's client registration, for an
     app that registers clients with its own controller.
   - A tool that throws answers a tool result with `isError: true` and HTTP 200 (the text is
     «An internal server error occurred.» unless `APP_DEBUG`); JSON-RPC errors carry their HTTP code
     (`-32601` → 404, `-32603` → 500, the rest → 400; a hidden tool's «Tool [x] not found.» is a 400).
   - The OAuth discovery gives the root of the host as `issuer` and `authorization_servers`, and
     serves `/.well-known/oauth-authorization-server` without a suffix too.
   - `initialize` no longer accepts protocol `2024-11-05`.

## Upgrading from 0.7.0

0.8.0 is the sync of MarketAid `origin/master` `6030494a76fd` (2026-12-14). It removes a public
constant (`TaskEvalSet::PATH`), so it is a minor version: `^0.7` does not take it. No migration, no
contract, no route, no config key.

1. **The task eval set** (`Services/Evaluation/TaskEvalSet`): MarketAid keeps its cases one file per
   case, in `docs/modules/_qa-bank/assistant-task-eval/<id>.json`, so two tasks that add a case each
   merge without a conflict. `load($file)` reads only that file (`meta` + `items`), with the same
   cases and errors as in 0.7.0: an app that keeps its own set in one file changes nothing.
   `load($directory)` and `fromDirectory($directory, ?$legacyFile)` read a folder of cases (by file
   name; a case not named after its id, or an id twice, throws). `load()` with no path reads
   MarketAid's folder (`DIRECTORY`) and its old file (`LEGACY_PATH`) under `base_path()`, as it
   read MarketAid's file before: an app passes its own path. `TaskEvalSet::PATH` is gone; use your
   own path or `LEGACY_PATH`. `OutputEvalSet` is unchanged. `tests/Engine/TaskEvalSetTest.php` runs it.
2. **A repeated platform key** is refused by `AssistantApiKeys::add()` (see «The platform's keys in
   order, with rotation»). An app whose platform screen adds keys shows the new 422 like
   `assistant_api_key_invalid`.
3. **Translations:** add `settings.assistant_api_key_duplicate` to `lang/<locale>/<name>.php`, as in
   `resources/lang/{es,en}/assistant.php`; without it the 422 carries the key's name as its text. The
   new `preview_labels` (`parameter`, `routineState`, `exercises`, `affiliateNumber`, `routine`,
   `trainees`…), `preview_labels.subscriptionsStillActive|nextBillingDate` and
   `preview_values.training_routine_change.*` are MarketAid's (its `update-parameter`,
   `connect-zuma-affiliate`, `save-training-routine`, `assign-training-routine`,
   `create-change-request` and `update-customer` previews).

## Upgrading from 0.6.1

0.7.0 brings sharing a conversation, reactivating an exhausted platform key and the texts of
MarketAid's `save-item` preview. It changes two signatures, so it is a minor version: `^0.6` does
not take it.

1. **A migration:** `<name>_conversation_shares`, with the columns of the package's
   `database/migrations/2026_12_07_120000_create_assistant_conversation_shares_table.php` (a workspace
   table: it takes `workspace_column`), or publish them again with `--tag=assistant-migrations`. On
   MySQL the chat keeps working until it runs (listing and reading conversations read a missing
   table as no link), but sharing fails: run it right after the deploy. **An app whose tests run on
   SQLite adds it to its test schema**: without it every conversation list and read throws.
2. **`AssistantApiKeys::save()` and `delete()` no longer take null** (the first platform key): call
   `add()` and `deleteGeneral($id)` for the platform's keys. A call with null is a `TypeError`.
3. **Routes:** the share and stop-sharing endpoints come with `AssistantRoutes::panel()`, behind the
   app's policy (`update` on the conversation, the author). Reading a shared conversation needs
   `AssistantRoutes::shared()`; an app that does not mount it has links nobody can open, so its
   panel should not offer them yet.
4. **Translations:** add to `lang/<locale>/<name>.php` `errors.assistant_share_empty`,
   `errors.assistant_share_not_found`, `errors.assistant_share_revoked` and
   `settings.assistant_api_key_not_reactivatable`, as in `resources/lang/{es,en}/assistant.php`. The
   new `preview_labels` (`category`, `sku`, `barcode`, `availableForPurchase`, `similarItems`) and
   `preview_values.duplicate_match.sku|barcode` are MarketAid's (its `save-item`).
5. **The panel** may read `share` on each conversation; every field is additive.

## Upgrading from 0.6.0

0.6.1 changes texts only: the chat is called «Aidy» to the person who uses it. No migration, no
contract, no route, no config key.

- **What the engine says on its own** changes with the `require`: the message that closes a turn
  when the workspace's own key stops working (`AssistantTurnRunner::API_KEY_REJECTED_MESSAGE`) or
  when no key is left (`KEYS_EXHAUSTED_MESSAGE`), the footers of the PDFs it builds
  (`AssistantExportPdf::DOCUMENT_FOOTER`, `TABLE_FOOTER`) and the 410 of an expired file.
- **Who signs a file**: `AssistantNaming::DEFAULT_EXPORT_CREATOR` is «MarketAid · Aidy». An app
  that leaves `exports.creator` empty signs with it; set your own there.
- **Translations:** the published files are the app's, so the new words do not reach them on
  their own. Replace «el asistente» / «the assistant» with «Aidy» in `access.*`,
  `central_access.*`, `errors.*` (`assistant_turn_in_progress`, `assistant_api_key_invalid`,
  `assistant_attachments_denied`, `assistant_cited_attachment_rejected_*`),
  `attachments.rejections.api|request_bytes` and `validation.feedback_not_an_answer`, as in
  `resources/lang/{es,en}/assistant.php`. The new `preview_labels` (`requiresApproval`, `days`,
  `time`, `teacher`, `creates`, `existingAtThatTime`, `day`, `reference`) are MarketAid's.
- Class names, routes, permission keys, tables and the `assistant` role of a message keep their
  names. `tests/Engine/AidyTextsTest.php` checks the texts.

## Upgrading from 0.5.1

0.6.0 brings «Imagen N», quoting a file of an earlier message, and the platform's keys in order with
rotation. In the app:

1. **Two migrations, deployed and run before 0.6.0, while the app is still on 0.5.x.** Write them in
   the app with the columns of the package's
   `database/migrations/2026_12_05_120000_add_number_to_assistant_attachments_table.php` (`number`,
   `smallint unsigned` nullable after `message_id`, on `<name>_attachments`: a workspace table) and
   `2026_12_05_100000_add_rotation_to_assistant_api_keys.php` (`position` and `exhausted_until` on the
   platform table `<name>_api_keys`, and `position` 1 on the platform key that exists), or publish
   them again with `--tag=assistant-migrations`. **0.6.0 does not tolerate them missing:** without
   `number`, creating, listing and reading conversations and sending a message fail (500, with or
   without files, every switch off); without the rotation columns, saving a key (the platform's or a
   workspace's own) fails. Both only use what 0.5.1 already has (`AssistantNaming::table()`,
   `Workspace::sharedConnection()`) and add nullable columns that 0.5.x ignores (a key saved meanwhile
   keeps `position` null, which 0.6.0 sorts last). So an app whose migrations run by hand after the
   deploy ships in two steps: first the migrations with the lock on 0.5.x, run them, then the
   `require` and lock on 0.6.0. An app whose tests run on SQLite adds them to its test schema.
2. **Translations:** add to `lang/<locale>/<name>.php` what the published files now carry:
   `attachments.labels.image|document`, `errors.assistant_cited_attachment_*` (seven),
   `validation.cited_attachments_*` (four) and `validation.files_max`, and
   `settings.assistant_api_keys_order_invalid`. Without the labels the panel shows the key
   (`<name>.attachments.labels.image`) instead of «Imagen 1».
3. **Nothing to bind:** quoting goes through the same message endpoint (`AssistantRoutes::panel()`)
   and the same `AttachmentGate`; no new contract, route or config.
4. **The app's platform screen** may offer several keys and their order with `AssistantApiKeys::add()`,
   `deleteGeneral()` and `reorder()`; with one key it keeps working as before, now falling back to the
   env key when Anthropic says the first one reached its limit.
5. **The panel** shows `label`, keeps `next_attachment_numbers` for the draft, lists
   `cited_attachments` and may send them; every field is additive, so a panel of 0.5.x keeps working.

## Upgrading from 0.5.0

0.5.1 fixes one engine bug: Anthropic's error was stored with `Str::limit($error, 500)`, which
returns up to 503 characters, in a `varchar(500)` column. On a strict MySQL (SchoolAid's and
MarketAid's, also in production) a long error was not stored, so:

- a long 400 rejecting `web_fetch` (659 characters with a wrong `links.tool_version`) did not leave
  the mark on `<name>_tenant_settings`: the workspace kept offering the tool and every API call paid
  a 400 before the retry without it (the turn still answered);
- a long 401/403 did not leave the key `invalid` on `<name>_api_keys`.

Both now keep at most 500 characters (497 and `...`), cut by character, so a multibyte error stays
valid UTF-8. `tests/SingleDatabase/LongErrorsTest.php` checks it with errors of more than 600
characters. Nothing to do in the app: no migration, no contract, no translation, no config.

## Upgrading from 0.4.x

1. **Write three migrations in the app** with the tables and the column of the package's
   `database/migrations/2026_11_28_130000_create_assistant_attachments_table.php` (a workspace
   table: it takes `workspace_column`), `2026_11_28_130100_add_attachments_enabled_to_assistant_tenant_settings.php`
   and `2026_11_29_100000_create_assistant_global_settings_table.php` (both on the shared
   connection), or publish them again. Run them right after the deploy. Until they run:
   - the chat keeps working while the global switch is off (as it ships): the attachments table is
     read only for a message that carries a file and, after each API call, only with the switch on;
     the workspace's switch is read from the whole row. Do not switch the env on before they run;
   - the global switch reads as if nothing were saved (the env) **on MySQL/MariaDB and PostgreSQL**:
     the engine treats only their "table not found" (`42S02`/`42P01`) as no row. On SQLite it throws,
     and it is read in every step of the turn: **an app whose tests run on SQLite creates
     `<name>_global_settings` in its test schema**. Saving the switch needs the table.
2. **Bind `AttachmentGate`** in the app's provider when it is ready to let people attach (until
   then the package's `DenyAllAttachmentGate` keeps it off). `platformStaffIds()` answers for a whole
   page of conversation authors in one query.
3. **Add the 35 new translation keys** to the app's published files: `errors.assistant_attachment*`
   (9), `attachments.rejections.*` (19) and `validation.attachment*` (7), as in
   `resources/lang/{es,en}/assistant.php`.
4. **Config:** the `attachments.*` defaults merge under the app's name. To change the disk or the
   env names, copy the whole block (above).
5. **End the app's instructions with `AssistantAttachments::INSTRUCTIONS`.**
6. **An app class that extends or builds an engine class by hand** passes the new constructor
   arguments (the container fills them for the rest):
   - `ConversationLimit` takes an `AssistantAttachmentAccess` (the conversation's cap comes from its
     author's profile);
   - `ConversationTranscript`, `AssistantTurnRunner` and `AssistantMessageSender` take an
     `AssistantAttachments` (neutral for audiences: an audience of the app's own does not give it);
   - `AssistantSettingsUpdater::updateTenant()` takes an optional last `attachmentsEnabled`; the
     presenter's `market()` carries `attachments_enabled`;
   - `AssistantRequestRefused` gains `attachments`, `replace` and `messageKey` after `mentions`.
7. Switch the global key on (from the app's platform screen, with
   `AssistantGlobalSettings::setAttachmentsEnabled()`) only after checking the image has `gd`,
   `zip` and `dom`, and that the web server takes a 25 MB body.

## Upgrading from 0.3.x

0.4.0 needs Laravel 12 or 13: the engine's exports use `HasVersion4Uuids`, which Laravel 11 does not
have.

1. **Bind `LinkReading`** in the app's provider before deploying this version: without it the turn
   runner cannot be built and every turn fails. `AssistantLinks` serves as it is
   (`$this->app->bind(LinkReading::class, AssistantLinks::class)`). An audience of the app's own
   gives `links` (and `budget`, a `TurnBudget`) in its overrides, and an `$isEnabled` closure to
   `register()` so `assistant:resume-stale-turns` picks up its turns.
2. **Write a migration in the app** with the columns of
   `database/migrations/2026_11_28_120000_add_links_to_assistant_tenant_settings.php` (or publish it
   again), on the shared connection. Run it right after the deploy: until it runs, the engine reads
   the whole row, finds no switch and keeps answering without links. `AssistantLinks::setEnabled()`
   needs the columns.
3. **Add `steps.web_fetch`** to the app's published translation files (es: «Leí un link», en: «Read a
   link»). The `links.*` config needs nothing: the package's defaults merge under the app's name.
4. **An app class that extends or builds an engine class by hand** passes the new constructor
   arguments (the container fills them for the rest):
   - `AssistantSettingsPresenter`, `AssistantSettingsUpdater` and `AssistantApiKeys` take an
     `AssistantLinks` (the presenter's `market()` and `central()` now carry `links`; the updater's
     `updateTenant()` takes an optional `linksEnabled`; saving or removing an own key clears a
     rejection);
   - `AssistantTurnRunner` and `AssistantMessageSender` take a `TurnBudget` instead of an
     `AssistantBudget`; the runner takes an `OutputRequests` instead of an `AssistantExportRequester`
     and a `LinkReading`;
   - `AssistantToolCatalog` takes an optional third argument, `coreTools`.
5. Turn links on for a workspace only once the organization of its API key has web fetch on.

## Upgrading from 0.1.x

1. Implement `PanelSnapshot::principalKey()` and bind `EntitySearch` in the app's provider.
   `principalKey()` must equal `PrincipalKey::of()` of the person who is signed in: use
   `PrincipalKey::forModel(YourUser::class, $userId)`, which reads the model's own table (not
   `users:` unless that is its table). On a mismatch every Confirm and Reject answers 403.
2. Add the new translation keys (above) to the app's published files.
3. Write a migration in the app with the columns of
   `database/migrations/2026_11_19_000000_add_audience_to_assistant_conversations.php`: an app that
   already published the first two migrations does not publish them again. Copy its guards too: on
   MySQL each column is its own ALTER outside any transaction, so each column, the index and the
   `user_id` change check for themselves, and `down()` makes `user_id` required again before it
   drops anything.
4. In production, run it right after the deploy: until the `audience` column exists,
   `assistant:resume-stale-turns` and `assistant:prune` skip every workspace. The chat itself does not
   write `audience` and keeps working on the old schema.

## Upgrading from 0.2.0

Nothing to do in the app. 0.2.1 only changes the audience migration (each column, the index and the
`user_id` change are guarded on their own, and `down()` restores `user_id` first) and its tests. An
app that already ran it, or wrote its own, does not run it again.

## Not done yet

- MarketAid does not require the package: it keeps its own copy of the engine, config,
  translations and migrations until it switches; they are the source of the ones here.
- The task eval (`assistant:eval`: its command, fixtures and runner) stays in MarketAid; the set
  reader (`TaskEvalSet`, `OutputEvalSet`) travels, and an app runs its own eval over it.
