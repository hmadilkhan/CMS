<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A mention's email link lends the mentioned employee their own department's
 * lane on the project (Notes and Files only) for a fixed window.
 *
 * - edit_expires_at:     when the link and the edit access end (set when the
 *                        mention is made; null on mentions made before this).
 * - edit_link_opened_at: first time the mentioned user opened the link. The
 *                        lane opens for editing only once this is set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notes_mentions', function (Blueprint $table) {
            $table->timestamp('edit_expires_at')->nullable()->after('user_id');
            $table->timestamp('edit_link_opened_at')->nullable()->after('edit_expires_at');
            $table->index(['project_id', 'user_id'], 'notes_mentions_project_user_index');
        });
    }

    public function down(): void
    {
        Schema::table('notes_mentions', function (Blueprint $table) {
            $table->dropIndex('notes_mentions_project_user_index');
            $table->dropColumn(['edit_expires_at', 'edit_link_opened_at']);
        });
    }
};
