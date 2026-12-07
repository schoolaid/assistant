<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolAid\Assistant\Support\AssistantNaming;

/**
 * The number of a file in its series of the conversation («Imagen 2», «Documento 1»): given when it
 * is sent (`AssistantAttachments::number()`) and never changed. Null on the files sent before this
 * and on the ones uploaded and not sent.
 *
 * A workspace table, like 2026_11_28_130000: an app with one database per workspace runs it in
 * each of them. Required by this version of the engine: without the column, listing conversations
 * and sending a message fail. Guarded, so a run over a finished schema changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $attachments = AssistantNaming::table('attachments');

        if (! Schema::hasTable($attachments) || Schema::hasColumn($attachments, 'number')) {
            return;
        }

        Schema::table($attachments, function (Blueprint $table): void {
            $table->unsignedSmallInteger('number')->nullable()->after('message_id');
        });
    }

    public function down(): void
    {
        $attachments = AssistantNaming::table('attachments');

        if (Schema::hasTable($attachments) && Schema::hasColumn($attachments, 'number')) {
            Schema::table($attachments, fn (Blueprint $table) => $table->dropColumn('number'));
        }
    }
};
