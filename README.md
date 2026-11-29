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
- `overrides/` holds the files this package owns (its service provider). The sync copies them over
  the generated ones. `config/`, `database/migrations/` and `tests/` are also the package's own;
  `resources/lang/` is copied from MarketAid.
- What stays in MarketAid is listed in its `tests/Unit/Assistant/AssistantBoundaryTest.php`
  (`ASSISTANT_HOST_FILES`, plus the module's `Host/` folder). The sync reads that list.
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

MarketAid's implementations are the reference: `app/Modules/Assistant/Host/` there. The package
binds `TurnBudget` and `OutputRequests` itself; an app may bind its own over them. An app that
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
  limiter (per workspace and person) under the assistant's name.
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
- **Switching it off** keeps what was read in the history; the API accepts it without the tool.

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
- The task eval (`assistant:eval`) stays in MarketAid.
