<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('database_users', function (Blueprint $table) {
            $table->enum('status', ['active', 'inactive', 'creating', 'removing'])->default('active')->change();
        });
    }

    public function down(): void
    {
        DB::table('database_users')->whereIn('status', ['creating', 'removing'])->update(['status' => 'inactive']);

        Schema::table('database_users', function (Blueprint $table) {
            $table->enum('status', ['active', 'inactive'])->default('active')->change();
        });
    }
};
