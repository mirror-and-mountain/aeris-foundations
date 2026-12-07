<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('sites')
            ->where('sync_error', 'Managed synchronization configuration cannot yet be applied across workers. The site policy has not been applied.')
            ->update(['sync_error' => null, 'sync_applied_at' => null]);
    }

    public function down(): void
    {
        // The obsolete diagnostic cannot be restored without misidentifying sites.
    }
};
