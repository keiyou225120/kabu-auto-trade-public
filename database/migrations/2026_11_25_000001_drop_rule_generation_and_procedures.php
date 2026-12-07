<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ルール生成・手順をアプリから外す（2026-11-24 利用者・検証担当と合意。docs/05）。
        // 消す前の表は CSV で共有フォルダに残し（ルール生成の表_2026-11-24.zip）、コードは git のタグ rule-generation-last で取り出せる。
        // 手順で回した確かめの運用（売買ルールを持たない運用）も一緒に消す（帳簿は運用を消すと一緒に消える）
        DB::table('portfolios')->whereNull('condition_snapshot')->delete();
        Schema::table('portfolios', function (Blueprint $table) {
            $table->dropConstrainedForeignId('procedure_id');
            $table->dropColumn(['current_rule', 'rule_since']);
        });
        Schema::dropIfExists('rule_generation_chains');
        Schema::dropIfExists('rule_generation_windows');
        Schema::dropIfExists('rule_generations');
        Schema::dropIfExists('procedures');
    }

    public function down(): void
    {
        // 戻すときは git のタグ rule-generation-last のマイグレーションで表を作り直す（中身は CSV から）。ここでは列だけ戻す
        Schema::table('portfolios', function (Blueprint $table) {
            $table->unsignedBigInteger('procedure_id')->nullable();
            $table->json('current_rule')->nullable();
            $table->date('rule_since')->nullable();
        });
    }
};
