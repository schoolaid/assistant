<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;
use SchoolAid\Assistant\Contracts\Workspace;
use SchoolAid\Assistant\Support\AssistantNaming;

/**
 * Whether the assistant reads the links a person pastes (Anthropic's `web_fetch` server tool), per
 * workspace, on the platform's `tenant_settings` table (`AssistantLinks`):
 *
 * - `links_enabled`: the platform switched link reading on for the workspace. Off by default, and
 *   off without a row.
 * - `links_unavailable_at` / `links_last_error`: the last time Anthropic rejected a request for
 *   declaring `web_fetch` (the organization of the key turned it off) and its message. While it is
 *   recent the tool is not declared.
 *
 * Expand only: a version of the engine without these columns keeps working on the new schema, and
 * this version reads the whole row, so it keeps answering (links off) before this runs. MySQL runs
 * each column as its own ALTER, outside any transaction, so each column is guarded on its own: a run
 * that stopped part-way finishes when it runs again, and a run over a finished schema changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $settings = AssistantNaming::table('tenant_settings');

        if (! $this->schema()->hasTable($settings)) {
            return;
        }

        $this->addUnlessExists($settings, 'links_enabled', fn (Blueprint $table) => $table->boolean('links_enabled')->default(false)->after('own_key_allowed'));
        $this->addUnlessExists($settings, 'links_unavailable_at', fn (Blueprint $table) => $table->timestamp('links_unavailable_at')->nullable()->after('links_enabled'));
        $this->addUnlessExists($settings, 'links_last_error', fn (Blueprint $table) => $table->string('links_last_error', 500)->nullable()->after('links_unavailable_at'));
    }

    public function down(): void
    {
        $settings = AssistantNaming::table('tenant_settings');

        if (! $this->schema()->hasTable($settings)) {
            return;
        }

        foreach (['links_last_error', 'links_unavailable_at', 'links_enabled'] as $column) {
            if ($this->schema()->hasColumn($settings, $column)) {
                $this->schema()->table($settings, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    /**
     * @param  Closure(Blueprint): mixed  $add
     */
    private function addUnlessExists(string $table, string $column, Closure $add): void
    {
        if (! $this->schema()->hasColumn($table, $column)) {
            $this->schema()->table($table, fn (Blueprint $blueprint) => $add($blueprint));
        }
    }

    private function schema(): Builder
    {
        return Schema::connection(app(Workspace::class)->sharedConnection());
    }
};
