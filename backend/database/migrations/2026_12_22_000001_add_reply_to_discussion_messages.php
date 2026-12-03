<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A chat message can quote another message of the same conversation ("reply to"). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discussion_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('reply_to_id')->nullable()->after('thread_id');
            $table->index('reply_to_id');
        });
    }

    public function down(): void
    {
        Schema::table('discussion_messages', function (Blueprint $table) {
            $table->dropIndex(['reply_to_id']);
            $table->dropColumn('reply_to_id');
        });
    }
};
