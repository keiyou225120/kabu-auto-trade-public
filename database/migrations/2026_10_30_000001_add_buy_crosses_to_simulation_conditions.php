<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 買い条件「X が Y を上に抜けてから○日以内」（docs/02 §3.2.1）。[{x, y, days}]。0 件以上
        // 既存の条件は「条件なし」（空の一覧）にして、今までと同じ動きにする
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->json('buy_crosses')->default('[]')->after('buy_relations');
        });
    }

    public function down(): void
    {
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->dropColumn('buy_crosses');
        });
    }
};
