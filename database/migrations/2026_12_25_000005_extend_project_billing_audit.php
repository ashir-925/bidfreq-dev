<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_invoices', function (Blueprint $table) {
            $table->unsignedInteger('revision')->default(0);
            $table->timestamp('issued_at')->nullable();
            $table->string('creation_hash', 64)->nullable();
            $table->index(['project_id', 'status'], 'project_invoice_status_index');
        });
        Schema::table('project_payments', function (Blueprint $table) {
            $table->timestamp('next_check_at')->nullable();
            $table->unsignedSmallInteger('check_attempts')->default(0);
            $table->text('refund_reason')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->index(['provider', 'status', 'next_check_at', 'id'], 'project_payment_check_index');
        });
        Schema::table('project_events', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('project_events')->whereNull('user_id')->exists()) {
            throw new RuntimeException('This migration cannot be rolled back after automatic financial events are recorded.');
        }
        Schema::table('project_events', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable(false)->change();
        });
        Schema::table('project_payments', function (Blueprint $table) {
            $table->dropIndex('project_payment_check_index');
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropColumn(['next_check_at', 'check_attempts', 'refund_reason']);
        });
        Schema::table('project_invoices', function (Blueprint $table) {
            $table->dropIndex('project_invoice_status_index');
            $table->dropColumn(['revision', 'issued_at', 'creation_hash']);
        });
    }
};
