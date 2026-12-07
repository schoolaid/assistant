# What stays in MarketAid, on purpose

The sync (`bin/sync-from-marketaid.php`) copies `app/Modules/Assistant` from MarketAid, except what
is MarketAid's own: the module's `Host/` folder and the files listed in `ASSISTANT_HOST_FILES` of
MarketAid's `tests/Unit/Assistant/AssistantBoundaryTest.php`. That list is the source of truth and
the sync reads it; this page says **why** each group stays, so a later sync can tell a new file
that belongs to the engine from one that belongs to MarketAid.

Last reviewed against MarketAid `origin/master` `72f2a5524219` (2026-12-07): 182 engine files and
8 shared files travel, 88 stay. Its engine is the same as the one of `v0.6.0` (synced from
`14ead0880f83`): no file under `app/Modules/Assistant`, the shared files or the translations
changed between the two.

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

## Pending in MarketAid

`ASSISTANT_PENDING_IMPORTS` (engine files that still import MarketAid classes) lists only
`Knowledge/KnowledgeChunker.php` and `Services/Evaluation/KnowledgeAnswerJudge.php`, both on
`App\Mcp\Support\HelpBank`/`HelpPages`, which the sync moves into the package (`src/Help`). The
sync reports no blockers.

Work not in `origin/master` does not travel: for example, the branch of
`marketaid/asistente-crear-horario` adds a MarketAid dependency to `TaskEvalFixtures.php`, which
stays in MarketAid anyway.
