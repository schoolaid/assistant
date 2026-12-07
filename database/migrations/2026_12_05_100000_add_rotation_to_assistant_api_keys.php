<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;
use SchoolAid\Assistant\Contracts\Workspace;
use SchoolAid\Assistant\Support\AssistantNaming;

/**
 * Several platform keys with rotation, on the platform's `api_keys` table (`AssistantApiKeys`,
 * `AnthropicApiKeyResolver::candidates()`):
 *
 * - `position`: the order of the platform's keys (`tenant_id` null); the lowest goes first. Null on
 *   a workspace's own key. The platform key that already exists becomes the first.
 * - `exhausted_until`: Anthropic said the key reached its spend limit; it is skipped until that time
 *   and comes back on its own. Null: not exhausted.
 *
 * Expand only: the engine sorts the platform keys in PHP, so it keeps working before this runs, and
 * an older engine ignores both columns. Each column is guarded on its own (MySQL runs each ALTER
 * outside any transaction): a run that stopped part-way finishes when it runs again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $keys = AssistantNaming::table('api_keys');

        if (! $this->schema()->hasTable($keys)) {
            return;
        }

        if (! $this->schema()->hasColumn($keys, 'position')) {
            $this->schema()->table($keys, fn (Blueprint $table) => $table->unsignedInteger('position')->nullable()->after('tenant_id'));
            $this->schema()->getConnection()->table($keys)->whereNull('tenant_id')->update(['position' => 1]);
        }

        if (! $this->schema()->hasColumn($keys, 'exhausted_until')) {
            $this->schema()->table($keys, fn (Blueprint $table) => $table->timestamp('exhausted_until')->nullable()->after('verified_at'));
        }
    }

    public function down(): void
    {
        $keys = AssistantNaming::table('api_keys');

        if (! $this->schema()->hasTable($keys)) {
            return;
        }

        foreach (['exhausted_until', 'position'] as $column) {
            if ($this->schema()->hasColumn($keys, $column)) {
                $this->schema()->table($keys, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    private function schema(): Builder
    {
        return Schema::connection(app(Workspace::class)->sharedConnection());
    }
};
