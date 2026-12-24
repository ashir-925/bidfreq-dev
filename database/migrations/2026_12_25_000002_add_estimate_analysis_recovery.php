<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repair_ai_attempts', function (Blueprint $table) {
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->longText('validated_text')->nullable();
            $table->unsignedSmallInteger('persistence_failures')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('repair_ai_attempts', function (Blueprint $table) {
            $table->dropColumn(['lease_token', 'lease_expires_at', 'retry_at', 'validated_text', 'persistence_failures']);
        });
    }
};
