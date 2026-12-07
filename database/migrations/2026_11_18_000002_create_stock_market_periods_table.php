<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 銘柄の市場区分の履歴（2026-11-18、検証データの偏りを直す）。過去の日の銘柄一覧（J-Quants /equities/master?date=）から、
        // 「この銘柄はいつからいつまでどの区分だったか」を区間で持つ。区分が変わったときだけ行を分ける
        Schema::create('stock_market_periods', function (Blueprint $table) {
            $table->id();
            $table->string('code', 5);
            $table->string('market_code', 4);
            $table->date('start_date');            // その区分で一覧に初めて載った日
            $table->date('end_date');              // その区分で一覧に最後に載った日
            $table->timestamps();
            $table->unique(['code', 'start_date']);
            $table->index(['market_code', 'start_date']);
        });

        // 銘柄一覧を取り込んだ日（同じ日を二度取り込まない）
        Schema::create('stock_list_dates', function (Blueprint $table) {
            $table->date('date')->primary();
            $table->unsignedInteger('stock_count');
            $table->timestamps();
        });

        // 事前計算の値に「その日の市場区分」を持たせる（その日にプライムだった銘柄で絞るため）。すべて作り直すと入る
        // （新しく作る DB では、事前計算の表を作るときに DailyMetricsTable が入れるので、ないときだけ足す）
        if (! Schema::hasColumn('daily_metrics', 'market_code')) {
            Schema::table('daily_metrics', function (Blueprint $table) {
                $table->string('market_code', 4)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('daily_metrics', fn (Blueprint $table) => $table->dropColumn('market_code'));
        Schema::dropIfExists('stock_list_dates');
        Schema::dropIfExists('stock_market_periods');
    }
};
