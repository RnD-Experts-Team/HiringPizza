<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The employees list now loads each employee's latest and previous status
 * (ordered by effective_date, id) and can sort by it. This index serves those
 * per-employee lookups.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('employee_status_histories', function (Blueprint $table) {
            $table->index(['employee_id', 'effective_date', 'id'], 'esh_employee_effective_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('employee_status_histories', function (Blueprint $table) {
            $table->dropIndex('esh_employee_effective_id_index');
        });
    }
};
