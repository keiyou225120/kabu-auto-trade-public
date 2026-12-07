<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 日付ごとの取得状況。実行をまたいで残り、再取得の判断に使う
        Schema::create('fetch_dates', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('status')->index();             // pending / processing / done / failed / holiday
            $table->foreignId('fetch_run_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('fetched_count')->default(0);
            $table->unsignedInteger('inserted_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fetch_dates');
    }
};
