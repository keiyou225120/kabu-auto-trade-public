<?php

namespace App\Console\Commands;

use App\Services\Trading\EveningRun;
use App\Services\Trading\MorningRun;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * 毎日の流れの 1 回分（docs/06 §8）。スケジューラが決まった時刻に呼ぶ。手で打つときは --at で日時をまねられる（確かめ用）
 *   evening：夕方の流れを 1 段進める ／ morning：送れていない予定を送る ／ import：約定の取り込みと突き合わせ
 */
class TradingDailyCommand extends Command
{
    protected $signature = 'trading:daily
        {kind : evening / morning / import}
        {--at= : この日時として動かす（例 2026-11-16 18:05。確かめ用）}';

    protected $description = '毎日の自動実行の 1 回分（夕方・朝・取り込み）';

    public function handle(): int
    {
        $kind = $this->argument('kind');
        if (! in_array($kind, ['evening', 'morning', 'import'], true)) {
            $this->error('kind は evening / morning / import のどれかです');

            return self::FAILURE;
        }
        $now = $this->option('at') ? CarbonImmutable::parse($this->option('at')) : CarbonImmutable::now();

        // 同じ種類が同時に 2 つ動かないようにする（スケジューラの withoutOverlapping に加えて、手で打ったときも）
        $lock = Cache::lock("trading-daily-{$kind}", 1800);
        if (! $lock->get()) {
            $this->warn('同じ処理が動いているので、今回は何もしません');

            return self::SUCCESS;
        }
        try {
            $message = match ($kind) {
                'evening' => app(EveningRun::class)->advance($now),
                'morning' => app(MorningRun::class)->send($now),
                'import' => app(MorningRun::class)->import($now),
            };
        } finally {
            $lock->release();
        }
        $this->info("[{$now->format('Y-m-d H:i')}] {$message}");

        return self::SUCCESS;
    }
}
