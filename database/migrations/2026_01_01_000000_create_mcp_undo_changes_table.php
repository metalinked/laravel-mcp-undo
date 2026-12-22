<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('mcp-undo.table'), function (Blueprint $table) {
            $table->id();
            // Strings, so integer, UUID and ULID keys all fit
            $table->string('user_id')->nullable()->index();
            $table->string('client')->nullable();
            $table->string('tool');
            $table->string('action', 20);
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('summary')->nullable();
            $table->longText('entries');
            $table->json('unrecorded')->nullable();
            $table->unsignedBigInteger('reverted_by_id')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('mcp-undo.table'));
    }
};
