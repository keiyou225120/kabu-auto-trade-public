<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // TOPIX の日足（2026-11-20、データをためておくため。まだバックテストには使わない）。同じ日は 1 行
        Schema::create('topix_daily', function (Blueprint $table) {
            $table->date('date')->primary();
            $table->decimal('open', 12, 2)->nullable();
            $table->decimal('high', 12, 2)->nullable();
            $table->decimal('low', 12, 2)->nullable();
            $table->decimal('close', 12, 2)->nullable();
            $table->timestamps();
        });

        // 財務情報のサマリー（J-Quants /fins/summary）。開示 1 件で 1 行。訂正開示は別の開示番号で届くので別の行で残る
        // （あとで「その日までに開示されたものだけ」を disc_date で絞って数えるため）。API の全項目は raw に JSON のまま持つ
        Schema::create('fins_summaries', function (Blueprint $table) {
            $table->id();
            $table->string('code', 5);
            $table->string('disc_no', 20);         // 開示番号
            $table->date('disc_date');             // 開示日
            $table->string('disc_time', 8)->nullable(); // 開示時刻（HH:MM:SS）
            $table->string('doc_type')->nullable();     // 書類の種類（決算短信・業績予想の修正など）
            $table->string('cur_per_type', 4)->nullable(); // 何四半期の開示か（1Q・2Q・3Q・FY など）
            $table->date('cur_fy_st')->nullable(); // その期の始まり
            $table->date('cur_fy_en')->nullable(); // その期の終わり
            $table->json('raw');                   // API が返した全項目（数字も API のとおり文字のまま）
            $table->timestamps();
            $table->unique(['code', 'disc_no']);
            $table->index('disc_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fins_summaries');
        Schema::dropIfExists('topix_daily');
    }
};
