<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The old placeholder "EPO OPS" card (slug epo) is replaced by the real one (epo_ops), which takes its name, wording and logo. */
    public function up(): void
    {
        DB::table('integration_logs')->where('slug', 'epo')->delete();
        DB::table('integrations')->where('slug', 'epo')->delete();
        DB::table('integrations')->where('slug', 'epo_ops')->update([
            'name' => 'EPO OPS', 'description' => 'European patent data and family information', 'category' => 'IP Office', 'initials' => 'EP', 'color' => 'bg-indigo-600',
        ]);
    }

    public function down(): void {}
};
