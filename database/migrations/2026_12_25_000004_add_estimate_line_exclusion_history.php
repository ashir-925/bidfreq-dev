<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repair_draft_lines', function (Blueprint $table) {
            $table->foreignId('exclusion_event_id')->nullable()->constrained('repair_estimate_events')->restrictOnDelete();
            $table->index(['repair_draft_id', 'exclusion_event_id'], 'repair_lines_exclusion_index');
        });
    }

    public function down(): void
    {
        if (DB::table('repair_draft_lines')->whereNotNull('exclusion_event_id')->exists()) {
            throw new RuntimeException('Restore archived estimate lines before rolling back their exclusion state.');
        }

        Schema::table('repair_draft_lines', function (Blueprint $table) {
            $table->dropIndex('repair_lines_exclusion_index');
            $table->dropConstrainedForeignId('exclusion_event_id');
        });
    }
};
