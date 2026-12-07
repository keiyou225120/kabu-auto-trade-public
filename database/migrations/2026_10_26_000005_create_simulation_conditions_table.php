<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // シミュレーション条件（docs/02）。
        // 行数が変わる部分（買い MA、上下関係、売り B・C）は JSON カラムで持つ。
        // 条件は常に丸ごと読み書きし、バックテスト時も丸ごとスナップショットにするため、子テーブルに分ける利点が小さい。
        Schema::create('simulation_conditions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->unsignedBigInteger('capital');              // 運用金額（円）
            $table->unsignedInteger('target_holdings');         // 目標保有銘柄数
            $table->string('buy_timing');                       // open（翌営業日の始値）/ close（翌営業日の終値）
            $table->string('sell_timing');
            $table->json('target_markets');                     // 対象市場コードの配列（0111 / 0112 / 0113）
            $table->text('memo')->nullable();

            // 買い条件。小数は誤差を避けるため JSON 内でも文字列で持つ
            $table->json('buy_mas');                            // [{period, min_rate, weight}] 1〜5 件
            $table->json('buy_relations');                      // [{a, b}] MA(a) > MA(b)。0 件以上
            $table->unsignedBigInteger('price_max');            // 株価上限（円）
            $table->unsignedBigInteger('price_min')->nullable(); // 株価下限（円）

            // 売り条件（グループ内 AND、グループ間 OR）。OFF のグループの値は保存しない
            $table->boolean('sell_rank_enabled')->default(false);
            $table->unsignedInteger('sell_rank_n')->nullable(); // A：保持する順位 N
            $table->boolean('sell_ma_change_enabled')->default(false);
            $table->json('sell_ma_changes');                    // B：[{period, threshold}]
            $table->boolean('sell_cross_enabled')->default(false);
            $table->json('sell_crosses');                       // C：[{a, b}] MA(a) < MA(b)

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('simulation_conditions');
    }
};
