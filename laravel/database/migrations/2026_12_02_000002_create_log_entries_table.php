<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('log_batches')->cascadeOnDelete();
            $table->unsignedBigInteger('line_number');
            $table->string('level', 16)->index();
            $table->string('channel', 64)->nullable()->index();
            $table->string('logged_at', 64)->nullable();
            $table->string('signature', 255)->index();
            $table->text('message');
            $table->text('raw_line');
            $table->timestamp('created_at')->nullable();

            $table->index(['batch_id', 'level']);
            $table->index(['batch_id', 'line_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_entries');
    }
};
