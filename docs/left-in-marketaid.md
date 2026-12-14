# What stays in MarketAid, on purpose

The sync (`bin/sync-from-marketaid.php`) copies `app/Modules/Assistant` from MarketAid, except what
is MarketAid's own: the module's `Host/` folder and the files listed in `ASSISTANT_HOST_FILES` of
MarketAid's `tests/Unit/Assistant/AssistantBoundaryTest.php`. That list is the source of truth and
the sync reads it; this page says **why** each group stays, so a later sync can tell a new file
that belongs to the engine from one that belongs to MarketAid.

Last reviewed against MarketAid `origin/master` `6030494a76fd` (2026-12-14, the merge of
`docs-sin-choques`): 189 engine files and 9 shared files travel, 88 stay. Since the review of
`1e0e494a6043` the list of what stays did not change (see «Reviewed in the sync of 2026-12-14»
below).

## The rule

A file stays when it is one of these, and travels otherwise:

- an implementation of one of the package's contracts (`SchoolAid\Assistant\Contracts`): every app
  writes its own;
- it imports MarketAid's models, enums, MCP tools, tenancy (`Stancl\Tenancy`) or permissions
  (`Said\AuthManager`);
- it serves a surface that SchoolAid does not have (MarketAid's central domain, its customer chat,
  its task evals).

## What stays and why

| What | Files | Why |
|---|---|---|
| MarketAid's contract implementations | `Host/*.php` (`StanclWorkspace`, `AdminServerToolSource`, `McpToolCallLog`, `McpWritePreviews`, `MarketLetterhead`, `MarketLinkReading`, `MarketAttachmentGate`, `MarketBudgetAlerts`, `PanelGuideScreens`, `GlobalEntitySearch`, `TenantPlatformGrant`, `TenantEntityContextService`, `ActAsPanelUser`, `ServerInstructionRules`) | They answer the contracts with MarketAid's tenancy, MCP server and records. SchoolAid's live in `schoolaid-admin` (`app/Services/PanelAssistant/`). |
| Places (panel / central) | `Host/Places/*` | MarketAid runs the same engine in two places (a market's panel and SAID's central domain) and picks the host by place. SchoolAid has one place. |
| The central assistant | `Host/Central/*`, `Http/Controllers/Central/CentralAssistantSettingsController.php`, `Http/Controllers/Central/CentralAssistantTenantController.php` | SAID's assistant on MarketAid's central domain, with its own tools, permissions (`MarketCentralModuleEnum`, `AuthManager`) and tenant list. The engine services it calls travel (`AssistantApiKeys::add()`, `reorder()`, `deleteGeneral()`, `ReorderAssistantApiKeysRequest`), the controller and its routes do not: an app that wants to manage several platform keys writes its own endpoints over them. |
| The customer audience | `Host/Customer/*` | MarketAid's customer chat (an audience registered with `AudienceContracts::register()`). SchoolAid's parents' chat lives in `schoolaid-api`, outside this engine. |
| Task evals | `Console/EvaluateAssistantCommand.php`, `Services/Evaluation/EvalFelCheck.php`, `EvalUnansweredQuestionTool.php`, `TaskEvalFixtures.php`, `TaskEvalRunner.php` | They build MarketAid records (orders, plans, schedules) and judge MarketAid's tools. The rest of `Services/Evaluation/` (the knowledge evals) travels. |
| MarketAid's console commands | `Console/AssistantUsageCommand.php`, `Console/ConfigureAssistantCommand.php` | They walk MarketAid's tenants (`App\Models\Tenant`) and parameters. |
| Access and permissions | `Support/AssistantAccess.php`, `Services/TenantAssistantAccessService.php`, `Services/TenantAssistantAccessException.php`, `Policies/AssistantConversationPolicy.php`, `Services/Tools/AssistantWriteAccessPolicy.php` | MarketAid's modules, packages and permissions. An app answers `AccessGate` and registers its own policy. |
| Instructions, labels and previews | `Services/Agent/AssistantInstructions.php`, `Services/Entities/AssistantEntityLabeler.php`, `Support/AssistantPreviewDetails.php` | They describe MarketAid's records (orders, plans, subscriptions). An app answers `Instructions`, `EntityLabels` and `PreviewDetails`. |
| Panel context and catalog | `Services/Tools/PanelContext.php`, `PanelContextScope.php`, `ReadCatalogTool.php` | MarketAid's branch scope and `AdminServer`. An app answers `PanelScope` and `ToolSource`. |
| Undo of MarketAid writes | `Services/Undo/AssignScheduleUndo.php`, `DeliveryStatusUndo.php` | They undo MarketAid tools (schedules, delivery status). An app lists its own in `undo`. |
| Budget warning to a market | `Services/Usage/AssistantBudgetMarketWarning.php` | It publishes a MarketAid panel notification. An app answers `BudgetAlerts`. |

## Not copied by the sync, written here instead

- **Migrations.** MarketAid's (`database/migrations/` and `tenant/`) are not copied: the package
  keeps its own in `database/migrations/`, named for the app's assistant (`AssistantNaming`) and
  with the workspace column of a single-database app. A sync that brings a new column needs a new
  migration here (as 0.6.0 did for `number` and `position`/`exhausted_until`).
- **Routes.** MarketAid's `routes/api/assistant.php` and `routes/central/api.php` stay; the package
  gives `AssistantRoutes::panel()`.
- **Config.** `config/assistant.php` is the package's own; a new config key in MarketAid is copied
  by hand.

## Reviewed in the sync of 2026-12-14

What MarketAid's `master` brought between `1e0e494a6043` (the sync of 0.7.0) and `6030494a76fd`:

| What | Where | Travels? |
|---|---|---|
| The task eval, one file per case (`docs-sin-choques`) | `Services/Evaluation/TaskEvalSet.php` | **Yes**, the reader: `load($file)` as before, `fromDirectory()`, `DIRECTORY` and `LEGACY_PATH`. Its default (`load()` with no path) still points at MarketAid's `docs/modules/_qa-bank/`, as `PATH` did: an app passes its own path. The cases themselves (`docs/modules/_qa-bank/assistant-task-eval/*.json`) are MarketAid's and are not copied. |
| The task eval's command, fixtures and runner (cases for the tools below) | `Console/EvaluateAssistantCommand.php`, `TaskEvalFixtures.php`, `TaskEvalRunner.php` | **No**, as before. |
| Refusing a platform key already on the list (`llaves-asistente-repetida`) | `Services/Settings/AssistantApiKeys.php`, `AssistantSettingsRejected.php` (`assistant_api_key_duplicate`) | **Yes**, the engine services and their text (`settings.assistant_api_key_duplicate`). |
| New write tools: `update-parameter`, `connect-zuma-affiliate`, `save-training-routine`, `assign-training-routine`, `update-customer` as a group 2 write, and `create-change-request`'s card without fallback labels | `app/Mcp/Tools/…`, outside the module; their cards in `Support/AssistantPreviewDetails.php`, their records in `Services/Entities/AssistantEntityLabeler.php` and `Services/Agent/AssistantInstructions.php` | **No:** MarketAid's tools and its contract implementations. Only their preview texts travel with the translations (`preview_labels.parameter…runsInBackground`, `preview_labels.subscriptionsStillActive|nextBillingDate`, `preview_values.training_routine_change.*`). |
| Their write groups, `entities.update-customer`, an empty `panel_only` and `set-app-school-lookup` off the chat in `config/assistant.php` | MarketAid's config | **No:** they name MarketAid's tools; `config/` is the package's own. |

## Reviewed in the sync of 2026-12-11

What MarketAid's `master` brought between `9d91e0643b71` (the sync of 0.6.1) and `1e0e494a6043`:

| What | Where | Travels? |
|---|---|---|
| Sharing a conversation by a read-only link (`compartir-chat-aidy`) | `Models/AssistantConversationShare.php`, `Services/Sharing/`, `Http/Controllers/Admin/AssistantConversationShareController.php`, `AssistantSharedConversationController.php`, three resources, `AssistantRoutes::panel()` and `shared()`, `AssistantConversationResource` (`share`), its factory | **Yes.** It imports nothing of MarketAid and keeps to the workspace (`InWorkspace`). Its table is written here: `database/migrations/2026_12_07_120000_create_assistant_conversation_shares_table.php` (MarketAid's is in `database/migrations/tenant/`, not copied). |
| The platform's keys only by id (`llaves-asistente-limpieza`) and reactivating an exhausted one (`llaves-asistente-reactivar`) | `Services/Settings/AssistantApiKeys.php`, `AssistantSettingsRejected.php` | **Yes**, the engine services. The central controller that calls them (`CentralAssistantSettingsController`) stays, as before. |
| `save-item` (create a simple catalogue item, `asistente-crear-articulo`) and `create-change-request` (`asistente-crear-solicitud`) | `app/Mcp/Tools/…`, outside the module | **No:** MarketAid's MCP tools over its inventory and its change requests. Only the texts of `save-item`'s preview travel with the translations (`preview_labels.category|sku|barcode|availableForPurchase|similarItems`, `preview_values.duplicate_match.sku|barcode`). |
| Their write groups in `config/assistant.php` (`tool_groups.save-item`, `tool_groups.create-change-request`) | MarketAid's config | **No:** `tool_groups` is the app's own (it names the app's tools). |
| Task evals of those tools | `Services/Evaluation/TaskEvalFixtures.php`, `TaskEvalRunner.php` | **No**, as before. |

## Pending in MarketAid

`ASSISTANT_PENDING_IMPORTS` (engine files that still import MarketAid classes) lists only
`Knowledge/KnowledgeChunker.php` and `Services/Evaluation/KnowledgeAnswerJudge.php`, both on
`App\Mcp\Support\HelpBank`/`HelpPages`, which the sync moves into the package (`src/Help`). The
sync reports no blockers.

Work not in `origin/master` does not travel. On 2026-12-11 MarketAid is still building
`asistente-crear-rutina`, `asistente-asignar-rutina`, `asistente-modulos-encendidos` and
`asistente-activar-cliente`: they come with the next sync, once merged.
