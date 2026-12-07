<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // バックテストの実行 1 回ごとの記録（docs/03 §6）。条件はスナップショットで持つので、条件を消しても結果は残る
        Schema::create('backtest_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('simulation_condition_id')->nullable()->constrained()->nullOnDelete();
            $table->string('condition_name');
            $table->json('condition_snapshot');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status')->index();               // queued / running / completed / failed / cancelled
            $table->unsignedInteger('processed_days')->default(0);
            $table->unsignedInteger('total_days')->default(0);
            // 集計値（円。小数のまま保存し、表示のときに四捨五入する）
            $table->decimal('final_cumulative_pnl', 24, 6)->nullable();
            $table->decimal('realized_pnl', 24, 6)->nullable();
            $table->decimal('unrealized_pnl', 24, 6)->nullable();
            $table->unsignedInteger('trade_count')->nullable();
            $table->unsignedInteger('win_count')->nullable();
            $table->unsignedInteger('loss_count')->nullable();
            $table->boolean('cancel_requested')->default(false);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamps();
        });

        // 売買イベント（買い・売り・上場廃止決済・見送り）
        Schema::create('backtest_trades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backtest_run_id')->constrained()->cascadeOnDelete();
            $table->string('code', 5);
            $table->string('side');                           // buy / sell / delist / sell_skipped / buy_skipped
            $table->date('decision_date')->nullable();        // 上場廃止決済は判断日なし
            $table->date('execution_date');
            $table->string('timing')->nullable();             // open / close
            $table->decimal('price', 18, 6)->nullable();      // 見送りは価格なし
            $table->unsignedInteger('quantity');
            $table->decimal('pnl', 24, 6)->nullable();        // 売却時のみ
            $table->json('reason')->nullable();               // 順位・点数・上昇率、成立した売り条件
            $table->foreignId('buy_trade_id')->nullable()->constrained('backtest_trades')->nullOnDelete(); // 売却時：対応する買い
            $table->index(['backtest_run_id', 'execution_date']);
            $table->index(['backtest_run_id', 'code']);
        });

        // 日ごとの損益
        Schema::create('backtest_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backtest_run_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->decimal('realized_cum', 24, 6);
            $table->decimal('unrealized', 24, 6);
            $table->decimal('cumulative_pnl', 24, 6);
            $table->decimal('daily_pnl', 24, 6);
            $table->unsignedInteger('holding_count');
            $table->unique(['backtest_run_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backtest_daily');
        Schema::dropIfExists('backtest_trades');
        Schema::dropIfExists('backtest_runs');
    }
};
