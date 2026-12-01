<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;
use SchoolAid\Assistant\Contracts\Workspace;
use SchoolAid\Assistant\Support\AssistantNaming;

/**
 * Settings of the assistant that hold for every workspace, on the platform's connection
 * (`Workspace::sharedConnection()`): a row per key, the value in JSON and who changed it. Today one,
 * `attachments_enabled`: the global switch of the chat's files, which the platform changes without
 * a deploy. Without a row `attachments.enabled` (the env) rules (AssistantGlobalSettings).
 *
 * Until this runs the engine reads as if there were no row (on MySQL/MariaDB and PostgreSQL), so the
 * chat keeps working with the env's value; saving the switch needs the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        $settings = AssistantNaming::table('global_settings');

        if ($this->schema()->hasTable($settings)) {
            return;
        }

        $this->schema()->create($settings, function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64)->unique();
            $table->json('value')->nullable();
            $table->string('updated_by', 191)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists(AssistantNaming::table('global_settings'));
    }

    private function schema(): Builder
    {
        return Schema::connection(app(Workspace::class)->sharedConnection());
    }
};
