<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // V2 自動運用（docs/06）の帳簿。アプリの帳簿が正で、証券会社の実際は突き合わせで確かめる

        // 手順：名前＋版。決まりの数字と切り替えの頻度を持つ
        Schema::create('procedures', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);                       // 例：安定型 L0
            $table->string('version', 20);                    // 例：rev12（config/rule_generation.php の version）
            $table->string('kind', 20)->default('stable');    // stable（安定型）/ big（大勝ち型。枠だけ）
            $table->json('settings');                         // 決まりの数字（config/rule_generation.php の写し）
            $table->string('switch_frequency', 10)->default('monthly'); // daily / monthly / months（N か月）
            $table->unsignedTinyInteger('switch_months')->nullable();    // months のときの N
            $table->timestamps();
            $table->unique(['name', 'version']);
        });

        // 運用：使う手順・運用額・保有数・今のルール・新規買いの停止（最大 DD）
        Schema::create('portfolios', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->string('kind', 10)->default('live');      // live（本番）/ replay（過去の日付で回した確かめ用）
            $table->foreignId('procedure_id')->constrained();
            $table->unsignedBigInteger('capital');
            $table->unsignedInteger('holdings');
            $table->string('status', 10)->default('active');  // active / stopped
            $table->boolean('buy_stopped')->default(false);   // 最大 DD で新規買いを止めている
            $table->date('buy_stopped_on')->nullable();
            $table->decimal('dd_peak', 16, 2)->nullable();    // 最大 DD の評価額の最高値（運用額を変えたらリセット）
            $table->date('dd_reset_on')->nullable();
            $table->json('current_rule')->nullable();         // 今のルール（axis・order・name）。null はルールなし（買わない）
            $table->date('rule_since')->nullable();           // 今のルールを使い始めた判断の日
            $table->date('last_decision_on')->nullable();     // 最後に夕方の判定をした日
            $table->date('last_fill_on')->nullable();         // 最後に約定した日（API 利用条件の見張り用）
            $table->timestamps();
        });

        // 帳簿の持ち株（買いから売りまで 1 行）
        Schema::create('portfolio_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained()->cascadeOnDelete();
            $table->string('code', 10);
            $table->unsignedInteger('shares');
            $table->decimal('buy_price', 14, 4);              // 約定値（翌営業日の始値）
            $table->date('buy_date');
            $table->decimal('peak', 14, 4);                   // トレーリングの最高値（買値から数える。ルールが変わっても引き継ぐ）
            $table->decimal('last_price', 14, 4);             // 最後の終値（評価用）
            $table->string('rule_name')->nullable();          // 買ったときのルール
            $table->string('status', 10)->default('open');   // open / closed
            $table->decimal('sell_price', 14, 4)->nullable();
            $table->date('sell_date')->nullable();
            $table->string('sell_reason', 20)->nullable();    // trailing / switch / manual / delist
            $table->decimal('pnl', 16, 4)->nullable();
            $table->timestamps();
            $table->index(['portfolio_id', 'status']);
        });
        // 同じ運用で同じ銘柄を同時に 2 つ持たない（DB の一意制約でも担保する。SQLite の部分インデックス）
        DB::statement("CREATE UNIQUE INDEX portfolio_positions_open_unique ON portfolio_positions (portfolio_id, code) WHERE status = 'open'");

        // 出す予定の注文（夕方の判定で作り、送信・約定の結果を書き足す）
        Schema::create('planned_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained()->cascadeOnDelete();
            $table->date('decision_date');                    // 判断した日（終値）
            $table->string('side', 4);                        // sell / buy
            $table->string('code', 10);
            $table->unsignedInteger('shares');
            $table->string('reason', 20);                     // trailing / switch（売り）、rank（買い）
            $table->unsignedInteger('rank')->nullable();      // 買いの順位
            $table->foreignId('position_id')->nullable();     // 売りのときの持ち株
            $table->string('status', 12)->default('planned'); // planned / sent / filled / partial / not_filled / skipped / error
            $table->string('broker_order_id', 64)->nullable()->unique();
            $table->timestamp('sent_at')->nullable();
            $table->date('filled_on')->nullable();
            $table->unsignedInteger('filled_shares')->nullable();
            $table->decimal('filled_price', 14, 4)->nullable();
            $table->decimal('cash_before', 16, 2)->nullable(); // 送信の前後の現物買付可能額（余力の押さえ方を残す）
            $table->decimal('cash_after', 16, 2)->nullable();
            $table->string('error_message')->nullable();
            $table->timestamps();
            $table->unique(['portfolio_id', 'decision_date', 'side', 'code']);
        });

        // 毎日の処理 1 回（夕方・朝・取り込み）。同じ日・同じ種類を二重に動かさない
        Schema::create('daily_runs', function (Blueprint $table) {
            $table->id();
            $table->date('run_date');
            $table->string('kind', 10);                       // evening / morning / import
            $table->string('status', 10);                     // running / completed / failed
            $table->string('message')->nullable();
            $table->json('summary')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['run_date', 'kind']);
        });

        // 運用の日ごとの評価（終値で評価）。最大 DD の判定とグラフに使う
        Schema::create('portfolio_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->decimal('value', 16, 2);                  // 運用額 ＋ 確定損益 ＋ 含み損益
            $table->decimal('realized', 16, 2);
            $table->decimal('unrealized', 16, 2);
            $table->decimal('peak', 16, 2);
            $table->decimal('drawdown', 8, 4);                // 最高値からの下げ（%、0 以下）
            $table->unsignedInteger('positions');
            $table->string('rule_name')->nullable();
            $table->boolean('buy_stopped')->default(false);
            $table->timestamps();
            $table->unique(['portfolio_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portfolio_daily');
        Schema::dropIfExists('daily_runs');
        Schema::dropIfExists('planned_orders');
        Schema::dropIfExists('portfolio_positions');
        Schema::dropIfExists('portfolios');
        Schema::dropIfExists('procedures');
    }
};
