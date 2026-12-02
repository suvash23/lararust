<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('filename', 255);
            $table->string('source', 64)->default('upload');
            $table->string('status', 32)->default('completed')->index();
            $table->unsignedBigInteger('total_bytes')->default(0);
            $table->unsignedBigInteger('total_lines')->default(0);
            $table->unsignedBigInteger('critical_count')->default(0);
            $table->unsignedBigInteger('error_count')->default(0);
            $table->unsignedBigInteger('warning_count')->default(0);
            $table->unsignedBigInteger('info_count')->default(0);
            $table->unsignedBigInteger('debug_count')->default(0);
            $table->unsignedBigInteger('duration_us')->default(0);
            $table->json('top_patterns')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_batches');
    }
};
