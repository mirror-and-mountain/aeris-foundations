<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store operator-managed connector workflow targets, including private repositories.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('provisioning_connectors', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('repository', 200);
            $table->string('workflow', 255);
            $table->string('ref', 255);
            $table->string('environment', 255);
            $table->string('installation_id', 20)->nullable();
            $table->string('check_status', 32)->nullable();
            $table->string('check_visibility', 16)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
        Schema::table('provisioning_profiles', function (Blueprint $table): void {
            $table->foreignId('provisioning_connector_id')->nullable()
                ->constrained('provisioning_connectors')->restrictOnDelete();
        });
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->foreignId('provisioning_connector_id')->nullable()
                ->constrained('provisioning_connectors')->nullOnDelete();
            $table->string('installation_id', 20)->nullable();
        });
    }

    /**
     * Remove connector targets; recorded runs keep their repository and workflow snapshot.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table('infrastructure_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('provisioning_connector_id');
            $table->dropColumn('installation_id');
        });
        Schema::table('provisioning_profiles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('provisioning_connector_id');
        });
        Schema::dropIfExists('provisioning_connectors');
    }
};
