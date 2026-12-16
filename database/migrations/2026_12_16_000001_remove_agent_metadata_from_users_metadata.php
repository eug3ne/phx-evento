<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columnsToRemove = array_values(array_filter(
            ['scotty_agent_id', 'scotty_module'],
            static fn (string $column): bool => Schema::hasColumn('users_metadata', $column)
        ));

        if ($columnsToRemove !== []) {
            Schema::table('users_metadata', function (Blueprint $table) use ($columnsToRemove): void {
                $table->dropColumn($columnsToRemove);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users_metadata', 'scotty_agent_id')) {
            Schema::table('users_metadata', function (Blueprint $table): void {
                $table->uuid('scotty_agent_id')->nullable();
            });
        }

        if (! Schema::hasColumn('users_metadata', 'scotty_module')) {
            Schema::table('users_metadata', function (Blueprint $table): void {
                $table->boolean('scotty_module')->default(false);
            });
        }
    }
};
