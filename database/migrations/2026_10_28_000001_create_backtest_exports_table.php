<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // バックテスト結果の CSV 出力（銘柄ごとの判断と売買の結果）。進み具合と作ったファイルの場所を覚えておく
        Schema::create('backtest_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backtest_run_id')->constrained()->cascadeOnDelete();
            $table->string('status')->index();                  // queued / running / completed / failed
            $table->unsignedInteger('processed_days')->default(0);
            $table->unsignedInteger('total_days')->default(0);
            $table->string('path')->nullable();                 // storage/app からの相対パス
            $table->unsignedInteger('row_count')->nullable();
            $table->boolean('mismatch')->default(false);         // 計算し直した買いが、保存済みの買いと一致しなかったか
            $table->text('error_message')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backtest_exports');
    }
};
