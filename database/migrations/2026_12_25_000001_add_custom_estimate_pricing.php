<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const REFERENCE_FIELDS = [
        'evergreen_low', 'evergreen_typical', 'evergreen_high', 'standard_hours', 'labor_cost_market_avg',
    ];

    public function up(): void
    {
        Schema::table('repair_draft_lines', function (Blueprint $table) {
            $table->string('pricing_kind', 10)->default('library');
            $table->string('scope', 150)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('published_task_id', 32)->nullable()->unique();
            $table->foreign('published_task_id')->references('task_id')->on('library_tasks')->restrictOnDelete();
            $table->boolean('publish_requested')->default(false);
        });

        Schema::table('library_tasks', function (Blueprint $table) {
            foreach (self::REFERENCE_FIELDS as $field) {
                $table->decimal($field, 16, 6)->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        if (DB::table('repair_draft_lines')->where('pricing_kind', 'custom')->exists()
            || DB::table('repair_estimate_events')->where('action', 'custom_line_created')->exists()
            || DB::table('library_tasks')->where(function ($query) {
                foreach (self::REFERENCE_FIELDS as $field) {
                    $query->orWhereNull($field);
                }
            })->exists()) {
            throw new RuntimeException('Custom estimate pricing exists. Reverting would discard pricing or reference data.');
        }

        Schema::table('library_tasks', function (Blueprint $table) {
            foreach (self::REFERENCE_FIELDS as $field) {
                $table->decimal($field, 16, 6)->change();
            }
        });

        Schema::table('repair_draft_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('published_by');
            $table->dropForeign(['published_task_id']);
            $table->dropUnique(['published_task_id']);
            $table->dropColumn(['pricing_kind', 'scope', 'published_task_id', 'publish_requested']);
        });
    }
};
