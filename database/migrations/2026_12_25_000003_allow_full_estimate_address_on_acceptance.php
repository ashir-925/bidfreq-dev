<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->string('address', 425)->change());
    }

    public function down(): void
    {
        if (DB::table('projects')->whereRaw('LENGTH(address) > 255')->exists()) {
            throw new RuntimeException('Existing Project addresses would be truncated by this rollback.');
        }

        Schema::table('projects', fn (Blueprint $table) => $table->string('address')->change());
    }
};
