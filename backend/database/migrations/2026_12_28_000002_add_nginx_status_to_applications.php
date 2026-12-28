<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Null: not published since this column exists, state unknown.
        Schema::table('applications', function (Blueprint $table) {
            $table->string('nginx_status', 20)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn('nginx_status');
        });
    }
};
