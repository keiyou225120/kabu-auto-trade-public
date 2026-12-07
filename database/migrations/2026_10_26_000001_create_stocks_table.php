<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 銘柄情報。J-Quants の上場銘柄一覧を取得ジョブ開始時に upsert する
        Schema::create('stocks', function (Blueprint $table) {
            $table->string('code', 5)->primary();          // J-Quants の5桁コード（例 72030）
            $table->string('name');
            $table->string('market_code')->nullable();
            $table->string('market_name')->nullable();
            $table->string('sector17_code')->nullable();
            $table->string('sector33_code')->nullable();
            $table->string('scale_category')->nullable();
            $table->boolean('is_common_stock')->default(false)->index();
            $table->date('last_seen_on')->nullable();      // 銘柄一覧に最後に載っていた日
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stocks');
    }
};
