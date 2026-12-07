<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // データ取得の実行1回ごとの記録（進捗・結果・中止要求）
        Schema::create('fetch_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status')->index();             // running / completed / partial_failed / failed / cancelled
            $table->date('range_from')->nullable();        // 実行時に判定した取得可能期間
            $table->date('range_to')->nullable();
            $table->unsignedInteger('target_days')->default(0);
            $table->unsignedInteger('processed_days')->default(0);
            $table->unsignedInteger('failed_days')->default(0);
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->date('processing_date')->nullable();   // 現在処理中の日付（current_date は SQL の予約語なので避ける）
            $table->unsignedInteger('fetched_count')->default(0);
            $table->unsignedInteger('inserted_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->string('retry_message')->nullable();   // 再試行中の表示用
            $table->boolean('cancel_requested')->default(false);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable(); // ジョブが生きている合図
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fetch_runs');
    }
};
