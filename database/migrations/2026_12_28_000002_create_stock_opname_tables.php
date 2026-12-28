<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_opnames', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('title', 150);
            $table->foreignId('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->boolean('include_bulk')->default(true);
            $table->string('status', 20)->default('in_progress');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('total_expected')->default(0);
            $table->unsignedInteger('total_matched')->default(0);
            $table->unsignedInteger('total_misplaced')->default(0);
            $table->unsignedInteger('total_damaged')->default(0);
            $table->unsignedInteger('total_missing')->default(0);
            $table->timestamps();

            $table->index(['status', 'started_at']);
        });

        Schema::create('stock_opname_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->cascadeOnDelete();
            $table->foreignId('asset_item_id')->constrained('asset_items')->cascadeOnDelete();
            $table->foreignId('expected_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->foreignId('scanned_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('system_status', 30);
            $table->string('system_condition', 30);
            $table->string('found_condition', 30)->nullable();
            $table->string('scan_result', 20)->default('missing');
            $table->timestamp('scanned_at')->nullable();
            $table->foreignId('scanned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['stock_opname_id', 'asset_item_id']);
            $table->index(['stock_opname_id', 'scan_result']);
        });

        Schema::create('stock_opname_bulk_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->cascadeOnDelete();
            $table->foreignId('bulk_stock_id')->constrained('bulk_stocks')->cascadeOnDelete();
            $table->unsignedInteger('system_total_qty')->default(0);
            $table->unsignedInteger('system_available_qty')->default(0);
            $table->unsignedInteger('physical_qty')->nullable();
            $table->integer('diff_qty')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['stock_opname_id', 'bulk_stock_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_opname_bulk_checks');
        Schema::dropIfExists('stock_opname_items');
        Schema::dropIfExists('stock_opnames');
    }
};
