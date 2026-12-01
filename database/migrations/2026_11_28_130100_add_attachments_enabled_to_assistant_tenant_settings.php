<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;
use SchoolAid\Assistant\Contracts\Workspace;
use SchoolAid\Assistant\Support\AssistantNaming;

/**
 * Whether the people of a workspace may attach files in the chat, on the platform's
 * `tenant_settings` table: `attachments_enabled` is the switch the platform turns on for the
 * workspace, so that whoever has the app's permission (AttachmentGate::hasAttachPermission())
 * attaches. Off by default, and off without a row. The platform's people attach without it.
 *
 * Expand only: the engine reads the whole row (AssistantSettings::attachmentsEnabled()), so it keeps
 * answering, with attachments off for the workspace, before this runs. Guarded, so a second run
 * changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $settings = AssistantNaming::table('tenant_settings');

        if (! $this->schema()->hasTable($settings) || $this->schema()->hasColumn($settings, 'attachments_enabled')) {
            return;
        }

        $after = $this->schema()->hasColumn($settings, 'links_last_error') ? 'links_last_error' : 'own_key_allowed';

        $this->schema()->table($settings, fn (Blueprint $table) => $table->boolean('attachments_enabled')->default(false)->after($after));
    }

    public function down(): void
    {
        $settings = AssistantNaming::table('tenant_settings');

        if ($this->schema()->hasTable($settings) && $this->schema()->hasColumn($settings, 'attachments_enabled')) {
            $this->schema()->table($settings, fn (Blueprint $table) => $table->dropColumn('attachments_enabled'));
        }
    }

    private function schema(): Builder
    {
        return Schema::connection(app(Workspace::class)->sharedConnection());
    }
};
