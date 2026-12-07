<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 日足。調整前の値と AdjFactor は API の値、調整後の値は DB 側で再計算する（docs/01 §3.1）
        Schema::create('daily_quotes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 5);
            $table->date('date')->index();
            // 調整前（売買停止日などは null になりうる）
            $table->decimal('open', 18, 6)->nullable();
            $table->decimal('high', 18, 6)->nullable();
            $table->decimal('low', 18, 6)->nullable();
            $table->decimal('close', 18, 6)->nullable();
            $table->decimal('volume', 20, 6)->nullable();
            $table->decimal('turnover_value', 24, 6)->nullable();
            // API のその日の係数（保存後は変更しない）
            $table->decimal('adj_factor', 18, 10)->default(1);
            // DB 側で計算する値
            $table->decimal('cumulative_adj_factor', 24, 12)->default(1);
            $table->decimal('adj_open', 18, 6)->nullable();
            $table->decimal('adj_high', 18, 6)->nullable();
            $table->decimal('adj_low', 18, 6)->nullable();
            $table->decimal('adj_close', 18, 6)->nullable();
            $table->decimal('adj_volume', 20, 6)->nullable();
            $table->timestamps();

            // 同じ銘柄・同じ日の重複を DB でも防ぐ
            $table->unique(['code', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_quotes');
    }
};
