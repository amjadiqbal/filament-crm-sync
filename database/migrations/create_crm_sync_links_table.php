<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('crm-sync.table', 'crm_sync_links'), function (Blueprint $table): void {
            $table->id();
            $table->string('syncable_type');
            $table->string('syncable_id');
            $table->string('driver', 40);
            $table->string('object', 40);
            $table->string('remote_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('last_error')->nullable();
            $table->string('payload_hash', 40)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['syncable_type', 'syncable_id', 'driver', 'object'], 'crm_sync_links_record_unique');
            $table->index(['driver', 'object', 'remote_id']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('crm-sync.table', 'crm_sync_links'));
    }
};
