<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per modpack install started, for the per-server cooldown and
        // daily cap. Kept apart from modpack_installs so clearing install
        // history cannot reset the limits.
        if (Schema::hasTable('modpack_install_attempts')) {
            return;
        }

        Schema::create('modpack_install_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['server_id', 'created_at']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // Intentionally a no-op, matching the other migrations.
    }
};
