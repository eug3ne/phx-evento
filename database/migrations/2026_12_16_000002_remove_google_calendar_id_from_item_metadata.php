<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('items_metadata', 'google_calendar_id')) {
            Schema::table('items_metadata', function (Blueprint $table): void {
                $table->dropIndex('items_metadata_google_calendar_id_index');
                $table->dropColumn('google_calendar_id');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('items_metadata', 'google_calendar_id')) {
            Schema::table('items_metadata', function (Blueprint $table): void {
                $table->string('google_calendar_id')->nullable()->index();
            });
        }
    }
};
