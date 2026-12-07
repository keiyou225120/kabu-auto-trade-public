<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ルール生成（docs/05）：「ルールを生成する」を 1 回押したこと
        Schema::create('rule_generations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('capital');
            $table->unsignedInteger('holdings');
            $table->date('search_end');                      // 探す期間の終わり（今日のルール）
            $table->string('version', 20);                    // 手順の版（config/rule_generation.php）
            $table->string('status', 20);                     // queued / running / completed / failed / cancelled
            $table->unsignedInteger('progress_current')->default(0);
            $table->unsignedInteger('progress_total')->default(0);
            $table->string('progress_message')->nullable();
            $table->boolean('cancel_requested')->default(false);
            $table->json('today')->nullable();                // 今日のルール（選んだ理由・次点・段階ごとの候補・今日の並び）
            $table->json('scorecard')->nullable();            // 成績表 A：回ごとのルールと、試す期間 1〜N か月の成績（この生成の時点の写し）
            $table->json('review')->nullable();               // 見直しの合図
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamps();
            $table->index('status');
        });

        // 手順を 1 回分（探す期間 1 つ）回した結果。成績表の回ごとに使い回す（同じ版・入力・終わりは作り直さない）
        Schema::create('rule_generation_windows', function (Blueprint $table) {
            $table->id();
            $table->string('version', 20);
            $table->unsignedBigInteger('capital');
            $table->unsignedInteger('holdings');
            $table->date('search_end');                       // 探す期間の終わり（月末）
            $table->date('search_start');
            $table->date('test_start');
            $table->json('rule')->nullable();                 // 選ばれたルール（axis・order・score）。なければ null（買わない）
            $table->unsignedTinyInteger('fail_stage')->nullable();
            $table->json('detail');                           // 段階ごとの候補と、探す期間で実際に使った日・行数
            $table->timestamps();
            $table->unique(['version', 'capital', 'holdings', 'search_end']);
        });

        // つないだ運用 1 本（始める月 × 引き継ぎ方）。生成のたびに作り直す
        Schema::create('rule_generation_chains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_generation_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('interval_months');
            $table->unsignedTinyInteger('offset');
            $table->string('mode', 10);                       // top（3N 位より下を売る）/ keep（何もしない）
            $table->json('summary');
            $table->json('monthly');
            $table->json('trades');
            $table->json('equity');                           // 日ごとの資産と市場平均（グラフ用）
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rule_generation_chains');
        Schema::dropIfExists('rule_generation_windows');
        Schema::dropIfExists('rule_generations');
    }
};
