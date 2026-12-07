<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 売り条件 D・E・F（docs/02 §4）。既存の条件はすべて「使用しない」にして、今までと同じ動きにする。
        // 割合は bcmath でそのまま計算できるよう文字列で持つ（例："10"、"2.5"）
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->boolean('sell_trailing_enabled')->default(false)->after('sell_crosses');   // D：トレーリングストップ
            $table->string('sell_trailing_pct', 20)->nullable()->after('sell_trailing_enabled');
            $table->boolean('sell_time_enabled')->default(false)->after('sell_trailing_pct');   // E：時間切れ
            $table->unsignedInteger('sell_time_days')->nullable()->after('sell_time_enabled');
            $table->boolean('sell_bracket_enabled')->default(false)->after('sell_time_days');   // F：利確・損切り
            $table->string('sell_take_profit_pct', 20)->nullable()->after('sell_bracket_enabled');
            $table->string('sell_stop_loss_pct', 20)->nullable()->after('sell_take_profit_pct');
        });
    }

    public function down(): void
    {
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->dropColumn([
                'sell_trailing_enabled', 'sell_trailing_pct', 'sell_time_enabled', 'sell_time_days',
                'sell_bracket_enabled', 'sell_take_profit_pct', 'sell_stop_loss_pct',
            ]);
        });
    }
};
