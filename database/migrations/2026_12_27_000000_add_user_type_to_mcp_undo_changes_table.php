<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('mcp-undo.table'), function (Blueprint $table) {
            // An id says who it is only within its table: customer 1 is not administrator 1
            $table->string('user_type')->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table(config('mcp-undo.table'), function (Blueprint $table) {
            $table->dropColumn('user_type');
        });
    }
};
