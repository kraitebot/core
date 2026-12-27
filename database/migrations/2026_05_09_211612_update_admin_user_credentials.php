<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

/**
 * This migration once changed the administrator login on existing
 * installations and held the password in plain text. It has run where it
 * mattered. A new installation gets its administrator from configuration,
 * through `KraiteSeeder::seedAdminUser()`.
 */
return new class extends Migration
{
    public function up(): void {}

    public function down(): void {}
};
