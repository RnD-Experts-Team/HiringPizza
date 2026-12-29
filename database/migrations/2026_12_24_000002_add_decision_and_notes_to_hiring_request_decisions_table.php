<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A hiring request can now be hired in parts, rejected, or closed early.
 * completed_at marks the decision that finished the request, and stays null for
 * a partial hire. Every decision made before this finished its request, so any
 * without a completed_at gets one here: old requests stay completed.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('hiring_request_decisions', function (Blueprint $table) {
            $table->string('decision', 20)->default('hired')->after('user_id');
            $table->text('notes')->nullable()->after('number_hired');
        });

        DB::table('hiring_request_decisions')
            ->whereNull('completed_at')
            ->update(['completed_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('hiring_request_decisions', function (Blueprint $table) {
            $table->dropColumn(['decision', 'notes']);
        });
    }
};
