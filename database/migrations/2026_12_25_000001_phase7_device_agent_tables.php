<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('device_clients')) {
            Schema::create('device_clients', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('asset_item_id')->unique()->constrained('asset_items')->cascadeOnDelete();
                $table->string('client_uid', 36)->unique();
                $table->string('device_token_hash', 64)->unique();
                $table->string('device_salt', 64);
                $table->unsignedTinyInteger('tracking_level_override')->nullable();
                $table->boolean('require_ddmm_override')->nullable();
                $table->string('agent_version', 32)->nullable();
                $table->string('hostname', 120)->nullable();
                $table->string('os_version', 120)->nullable();
                $table->string('last_ip', 45)->nullable();
                $table->string('last_mac', 32)->nullable();
                $table->json('hardware_baseline')->nullable();
                $table->json('hardware_current')->nullable();
                $table->string('hardware_alert', 255)->nullable();
                $table->timestamp('last_seen_at')->nullable()->index();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('device_usage_sessions')) {
            Schema::create('device_usage_sessions', function (Blueprint $table): void {
                $table->id();
                $table->string('session_uuid', 36)->unique();
                $table->foreignId('device_client_id')->constrained('device_clients')->cascadeOnDelete();
                $table->foreignId('asset_item_id')->index()->constrained('asset_items')->cascadeOnDelete();
                $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
                $table->string('borrower_code', 64)->nullable()->index();
                $table->string('borrower_name', 150);
                $table->string('borrower_group', 80)->nullable();
                $table->string('purpose', 255)->nullable();
                $table->unsignedTinyInteger('tracking_level')->default(2);
                $table->timestamp('started_at')->index();
                $table->timestamp('ended_at')->nullable();
                $table->unsignedInteger('duration_minutes')->default(0);
                $table->unsignedInteger('active_minutes')->default(0);
                $table->unsignedInteger('idle_minutes')->default(0);
                $table->string('end_reason', 30)->default('active');
                $table->string('sync_source', 20)->default('online');
                $table->json('app_summary')->nullable();
                $table->json('timeline')->nullable();
                $table->json('domains')->nullable();
                $table->json('usb_events')->nullable();
                $table->json('telemetry_snapshot')->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('device_usage_sessions');
        Schema::dropIfExists('device_clients');
    }
};
