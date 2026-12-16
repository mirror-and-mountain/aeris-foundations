<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    /**
     * Convert empty pre-beta organization and site tables without resetting portal configuration.
     *
     * @return void
     */
    public function up(): void
    {
        if (! in_array(Schema::getColumnType('organizations', 'id'), ['integer', 'bigint'], true)) {
            return;
        }
        if (DB::table('organizations')->exists() || DB::table('sites')->exists()) {
            throw new RuntimeException('Remove all organizations and sites before converting their identifiers to ULIDs.');
        }
        $changes = [];
        $foreignKeys = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getColumns($table) as $column) {
                if (! in_array($column['name'], ['organization_id', 'site_id', 'source_site_id', 'demo_source_site_id'], true)
                    && ! ($column['name'] === 'id' && in_array($table, ['organizations', 'sites'], true))) {
                    continue;
                }
                if (DB::table($table)->whereNotNull($column['name'])->exists()) {
                    throw new RuntimeException("Remove retained references in {$table}.{$column['name']} before converting identifiers to ULIDs.");
                }
                $changes[$table][] = $column;
            }
            foreach (Schema::getForeignKeys($table) as $foreign) {
                if (in_array($foreign['foreign_table'], ['organizations', 'sites'], true)) {
                    $foreignKeys[$table][] = $foreign;
                }
            }
        }
        Schema::disableForeignKeyConstraints();
        try {
            foreach ($foreignKeys as $table => $keys) {
                Schema::table($table, function (Blueprint $blueprint) use ($keys): void {
                    foreach ($keys as $key) {
                        $blueprint->dropForeign($key['name'] ?? $key['columns']);
                    }
                });
            }
            foreach ($changes as $table => $columns) {
                Schema::table($table, function (Blueprint $blueprint) use ($columns): void {
                    foreach ($columns as $column) {
                        $blueprint->ulid($column['name'])->nullable($column['nullable'])->autoIncrement(false)->change();
                    }
                });
            }
            foreach ($foreignKeys as $table => $keys) {
                Schema::table($table, function (Blueprint $blueprint) use ($keys): void {
                    foreach ($keys as $key) {
                        $blueprint->foreign($key['columns'], $key['name'])->references($key['foreign_columns'])
                            ->on($key['foreign_table'])->onUpdate($key['on_update'])->onDelete($key['on_delete']);
                    }
                });
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    /**
     * Refuse to truncate ULIDs into numeric identifiers during rollback.
     *
     * @return void
     */
    public function down(): void
    {
        throw new RuntimeException('ULID identifiers cannot be rolled back to numeric IDs. Restore a pre-migration database backup instead.');
    }
};
