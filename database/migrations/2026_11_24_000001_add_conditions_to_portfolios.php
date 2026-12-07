<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 運用が売買ルール（シミュレーション条件）を使う（2026-11-24、docs/06 §9）。運用は「手順」か「売買ルール」のどちらか一方を使う
        Schema::table('portfolios', function (Blueprint $table) {
            $table->foreignId('procedure_id')->nullable()->change();
            $table->foreignId('simulation_condition_id')->nullable()->constrained()->nullOnDelete();
            $table->json('condition_snapshot')->nullable();      // 使い始めたときの売買ルールの写し（元を直しても運用は変わらない）
            $table->json('target')->nullable();                  // 対象（市場。BacktestTarget の形）
            $table->boolean('csv_auto')->default(false);         // 判断の日に CSV を書き出すか
            $table->string('stop_reason', 10)->nullable();       // 停止中の理由：manual（手動）/ drawdown（最大 DD）/ finished（回し終えた確かめ）
            $table->date('stopped_on')->nullable();
        });

        // 状態は「運用中（active）／停止中（stopped）」の 2 つ。最大 DD の「新規買いを止める」も停止中にまとめる
        DB::table('portfolios')->where('buy_stopped', true)->update(['status' => 'stopped', 'stop_reason' => 'drawdown', 'stopped_on' => DB::raw('buy_stopped_on')]);
        // 回し終えた確かめの運用は停止中に。try-broker の運用は種類を check に分ける（trial は毎日回す試運転）
        DB::table('portfolios')->where('kind', 'trial')->update(['kind' => 'check']);
        DB::table('portfolios')->whereIn('kind', ['replay', 'check'])->update(['status' => 'stopped', 'stop_reason' => 'finished', 'stopped_on' => DB::raw('last_decision_on')]);
        Schema::table('portfolios', function (Blueprint $table) {
            $table->dropColumn(['buy_stopped', 'buy_stopped_on']);
        });

        // 売りの理由の中身（売買ルールの売り A〜F の判定）
        Schema::table('planned_orders', function (Blueprint $table) {
            $table->json('reason_detail')->nullable();
        });

        // 取引カレンダーの先の日（判断の日が「月末だけ・週末だけ」のとき、今日が最後の営業日かを決めるため）
        Schema::create('market_calendar', function (Blueprint $table) {
            $table->date('date')->primary();
            $table->boolean('is_business_day');
            $table->timestamps();
        });

        // 判断の日の中身（並びの上位・物差しの値・外した銘柄）。CSV を後から書き出しても同じ中身にするため、判断のその場で保存する
        Schema::create('portfolio_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('universe_count');           // 並べる前の対象の件数（その日の値があり、株価の範囲内）
            $table->unsignedInteger('cut_count');                // 下位を外した件数
            $table->json('candidates');                          // 並びの上位 30 と外した銘柄（DayDecider の候補の形）
            $table->timestamps();
            $table->unique(['portfolio_id', 'date']);
        });

        // 月ごとの成績と見直しの合図（月の最後の営業日の夕方に作る）
        Schema::create('portfolio_months', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained()->cascadeOnDelete();
            $table->date('from_date');                           // 前の月の最後の営業日（最初の月は運用の最初の日）
            $table->date('to_date');                             // その月の最後の営業日
            $table->decimal('value', 16, 2);                     // 月末の評価額
            $table->decimal('pnl', 16, 2);                       // その月の損益
            $table->decimal('return_pct', 10, 4);                // その月の損益率（%、運用額に対して）
            $table->decimal('market_pct', 10, 4)->nullable();    // 市場平均の騰落率（%）
            $table->decimal('max_drawdown', 8, 4);               // その月末までの最大 DD（%）
            $table->json('signals');                             // 当たった見直しの合図
            $table->timestamps();
            $table->unique(['portfolio_id', 'to_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portfolio_months');
        Schema::dropIfExists('portfolio_decisions');
        Schema::dropIfExists('market_calendar');
        Schema::table('planned_orders', fn (Blueprint $table) => $table->dropColumn('reason_detail'));
        Schema::table('portfolios', function (Blueprint $table) {
            $table->boolean('buy_stopped')->default(false);
            $table->date('buy_stopped_on')->nullable();
        });
        DB::table('portfolios')->where('stop_reason', 'drawdown')->update(['buy_stopped' => true, 'buy_stopped_on' => DB::raw('stopped_on'), 'status' => 'active']);
        DB::table('portfolios')->where('kind', 'check')->update(['kind' => 'trial']);
        Schema::table('portfolios', function (Blueprint $table) {
            $table->dropConstrainedForeignId('simulation_condition_id');
            $table->dropColumn(['condition_snapshot', 'target', 'csv_auto', 'stop_reason', 'stopped_on']);
        });
    }
};
