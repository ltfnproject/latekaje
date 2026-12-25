<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_clients', function (Blueprint $table): void {
            $table->string('unlock_mode', 20)->nullable()->after('is_active');
            $table->string('unlock_borrower_name', 150)->nullable()->after('unlock_mode');
            $table->string('unlock_borrower_group', 80)->nullable()->after('unlock_borrower_name');
            $table->string('unlock_note', 255)->nullable()->after('unlock_borrower_group');
            $table->timestamp('unlock_until')->nullable()->after('unlock_note');

            $table->index('unlock_mode');
            $table->index('unlock_until');
        });
    }

    public function down(): void
    {
        Schema::table('device_clients', function (Blueprint $table): void {
            $table->dropIndex(['unlock_mode']);
            $table->dropIndex(['unlock_until']);
            $table->dropColumn([
                'unlock_mode',
                'unlock_borrower_name',
                'unlock_borrower_group',
                'unlock_note',
                'unlock_until',
            ]);
        });
    }
};
