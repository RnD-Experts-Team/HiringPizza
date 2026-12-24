<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * New hiring requests no longer ask for a desired start date. The column and
 * the dates already saved are kept.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('hiring_requests', function (Blueprint $table) {
            $table->date('desired_start_date')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('hiring_requests')
            ->whereNull('desired_start_date')
            ->update(['desired_start_date' => DB::raw('DATE(created_at)')]);

        Schema::table('hiring_requests', function (Blueprint $table) {
            $table->date('desired_start_date')->nullable(false)->change();
        });
    }
};
