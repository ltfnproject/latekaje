<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('asset_items')) {
            return;
        }

        Schema::table('asset_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('asset_items', 'mac_address')) {
                $table->string('mac_address', 32)->nullable()->index()->after('serial_number_pabrik');
            }

            if (! Schema::hasColumn('asset_items', 'extra_specs')) {
                $table->json('extra_specs')->nullable()->after('mac_address');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('asset_items')) {
            return;
        }

        Schema::table('asset_items', function (Blueprint $table): void {
            if (Schema::hasColumn('asset_items', 'extra_specs')) {
                $table->dropColumn('extra_specs');
            }

            if (Schema::hasColumn('asset_items', 'mac_address')) {
                $table->dropIndex(['mac_address']);
                $table->dropColumn('mac_address');
            }
        });
    }
};
