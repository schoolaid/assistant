<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolAid\Assistant\Support\AssistantNaming;

/**
 * Read-only links to a conversation (AssistantConversationShare), for the staff of the same
 * workspace. `token` is the only thing in the link; `up_to_message_id` is the last message the link
 * shows (it moves each time the author shares again); `revoked_at` kills the token for good. At most
 * one not revoked per conversation (AssistantConversationSharing takes care of it).
 *
 * A workspace table, like the ones of 2026_11_13_000000: an app with one database per workspace
 * runs it in each of them; a single-database app gets its `workspace_column` (indexed), so a token
 * of another workspace is not found.
 */
return new class extends Migration
{
    public function up(): void
    {
        $shares = AssistantNaming::table('conversation_shares');

        if (Schema::hasTable($shares)) {
            return;
        }

        Schema::create($shares, function (Blueprint $table): void {
            $table->id();
            $this->workspaceColumn($table);
            $table->foreignId('conversation_id')->constrained(AssistantNaming::table('conversations'))->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('token', 64)->unique();
            $table->unsignedBigInteger('up_to_message_id');
            $table->timestamp('shared_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(AssistantNaming::table('conversation_shares'));
    }

    /**
     * The same column as the other workspace tables (2026_11_13_000000).
     */
    private function workspaceColumn(Blueprint $table): void
    {
        $column = AssistantNaming::config('workspace_column');

        if ($column === null) {
            return;
        }

        if (AssistantNaming::config('workspace_column_type', 'string') === 'integer') {
            $table->unsignedBigInteger($column)->index();
        } else {
            $table->string($column, 191)->index();
        }
    }
};
