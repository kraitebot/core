<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each index holds exactly what another index of the same table holds
     * (the ID is part of every index), so it only slows down writes.
     *
     * @var array<string, array{column: string, repeated: string, kept: string}>
     */
    private array $indexes = [
        'api_request_logs' => ['column' => 'created_at', 'repeated' => 'idx_api_request_logs_created_at', 'kept' => 'idx_p_arl_created_id'],
        'notifications' => ['column' => 'canonical', 'repeated' => 'notifications_canonical_index', 'kept' => 'notifications_canonical_unique'],
        'servers' => ['column' => 'hostname', 'repeated' => 'idx_servers_hostname', 'kept' => 'servers_hostname_unique'],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $index) {
            if (Schema::hasIndex($table, $index['repeated']) && Schema::hasIndex($table, $index['kept'])) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index['repeated']));
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $index) {
            if (! Schema::hasIndex($table, $index['repeated'])) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($index['column'], $index['repeated']));
            }
        }
    }
};
