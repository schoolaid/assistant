<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolAid\Assistant\Support\AssistantNaming;

/**
 * The files and images a person attaches in the chat (AssistantAttachment): the original and what
 * the model reads (`prepared_path`), on the private disk of `attachments.disk`. Only their owner
 * sees and sends them. `conversation_id` and `message_id` are filled in when it is sent;
 * `expires_at` (30 days) is what `assistant:prune` reads. `request_bytes` is what the file adds to
 * the body of each request to the Messages API (its block in JSON), for the byte caps of each
 * profile.
 *
 * A workspace table, like the ones of 2026_11_13_000000: an app with one database per workspace
 * runs it in each of them; a single-database app gets its `workspace_column` (indexed).
 */
return new class extends Migration
{
    public function up(): void
    {
        $attachments = AssistantNaming::table('attachments');

        if (Schema::hasTable($attachments)) {
            return;
        }

        Schema::create($attachments, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $this->workspaceColumn($table);
            $table->foreignId('conversation_id')->nullable()->constrained(AssistantNaming::table('conversations'))->cascadeOnDelete();
            $table->foreignId('message_id')->nullable()->constrained(AssistantNaming::table('messages'))->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('filename');
            $table->string('kind', 10);
            $table->string('mime_type', 100);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('path');
            $table->string('prepared_path')->nullable();
            $table->string('prepared_mime_type', 50)->nullable();
            $table->unsignedSmallInteger('pages')->nullable();
            $table->unsignedInteger('rows')->nullable();
            $table->unsignedInteger('tokens');
            $table->unsignedInteger('request_bytes')->default(0);
            $table->string('status', 20)->index();
            $table->string('error')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(AssistantNaming::table('attachments'));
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
