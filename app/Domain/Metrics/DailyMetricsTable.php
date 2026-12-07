<?php

namespace App\Domain\Metrics;

use App\Domain\Metrics\DailyMetricsCalculator as Calc;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 事前計算の表（daily_metrics）の形。マイグレーションと、作り直し（別の表に作ってから入れ替える）の両方で使う
 */
final class DailyMetricsTable
{
    public const NAME = 'daily_metrics';

    public static function create(string $name = self::NAME): void
    {
        Schema::create($name, function (Blueprint $table) {
            $table->string('code');
            $table->date('date');
            $table->double('close');
            $table->double('change_rate')->nullable();
            foreach (Calc::MA_PERIODS as $p) {
                $table->double("ma{$p}")->nullable();
            }
            foreach (Calc::MA_PERIODS as $p) {
                $table->double("ma{$p}_rate")->nullable();
            }
            $table->double('volume_ratio')->nullable();
            foreach (Calc::VOLATILITY_PERIODS as $p) {
                $table->double("volatility{$p}")->nullable();
            }
            $table->double('result_ret1')->nullable();
            foreach (Calc::RETURN_DAYS as $d) {
                $table->double("result_ret{$d}")->nullable();
            }
            $table->double('result_max20')->nullable();
            $table->double('result_min20')->nullable();
            foreach (Calc::TRAILING as $p) {
                $table->double("result_tr{$p}_rate")->nullable();
                $table->unsignedSmallInteger("result_tr{$p}_days")->nullable();
                $table->boolean("result_tr{$p}_open")->nullable(); // 1 ＝ データの終わりまで売れていない（未決済）
            }
            $table->string('market_code', 4)->nullable(); // その日の市場区分（stock_market_periods から。2026-11-18）
            $table->primary(['code', 'date']);
            // 日ごとの集計・順位付け用。SQLite の索引の名前は DB 全体で一意で、表の名前を変えても索引の名前は変わらないので、
            // 作り直すたびに別の名前にする（前の表と一緒に前の索引は消える）
            $table->index('date', 'daily_metrics_date_'.bin2hex(random_bytes(4)));
        });
    }
}
