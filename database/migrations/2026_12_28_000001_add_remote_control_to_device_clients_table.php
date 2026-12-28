<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_clients', function (Blueprint $table): void {
            $table->timestamp('screen_lock_until')->nullable()->after('unlock_until');
            $table->string('screen_lock_message', 200)->nullable()->after('screen_lock_until');
            $table->string('screen_lock_by', 100)->nullable()->after('screen_lock_message');
            $table->timestamp('force_logout_at')->nullable()->after('screen_lock_by');

            $table->index('screen_lock_until');
        });
    }

    public function down(): void
    {
        Schema::table('device_clients', function (Blueprint $table): void {
            $table->dropIndex(['screen_lock_until']);
            $table->dropColumn([
                'screen_lock_until',
                'screen_lock_message',
                'screen_lock_by',
                'force_logout_at',
            ]);
        });
    }
};
