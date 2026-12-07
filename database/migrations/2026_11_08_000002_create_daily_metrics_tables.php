<?php

use App\Domain\Metrics\DailyMetricsTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 事前計算の値（2026-11-08、docs/03 §14）：1 行 ＝ 銘柄 × 営業日。株価（daily_quotes）からいつでも作り直せる。
        // 集計用なので小数（REAL）で持つ。result_ で始まる列は「その日に判断して翌営業日の始値で買った場合」の結果（未来のデータ）
        DailyMetricsTable::create();

        // 計算の実行記録（進み具合の表示と二重起動の防止）
        Schema::create('metrics_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status');                                // running / completed / failed
            $table->unsignedInteger('processed_stocks')->default(0);
            $table->unsignedInteger('total_stocks')->default(0);
            $table->unsignedInteger('row_count')->nullable();
            $table->text('error_message')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('heartbeat_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('metrics_runs');
        Schema::dropIfExists('daily_metrics');
    }
};
