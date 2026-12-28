<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_clients', function (Blueprint $table): void {
            $table->string('auth_mode_override', 20)->nullable()->after('require_ddmm_override');
        });
    }

    public function down(): void
    {
        Schema::table('device_clients', function (Blueprint $table): void {
            $table->dropColumn('auth_mode_override');
        });
    }
};
