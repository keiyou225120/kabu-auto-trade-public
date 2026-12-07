<?php

namespace App\Console\Commands;

use App\Domain\MarketData\AdjustedPriceCalculator;
use App\Domain\MarketData\Decimal;
use App\Services\JQuants\JQuantsClientInterface;
use Illuminate\Console\Command;

/**
 * 調整後価格の答え合わせ（API キー取得後に実行する）。
 *
 * 分割・併合があった銘柄の日足を API から取り、
 * 「分割日当日に係数を掛けない」「掛ける」の両方で DB と同じ計算をして、API の AdjC と一致する方を確認する。
 * 一致した方の設定を JQUANTS_ADJUST_SAME_DAY に入れる。
 */
class VerifyAdjustmentCommand extends Command
{
    protected $signature = 'jquants:verify-adjustment {code : 分割・併合があった銘柄の5桁コード} {from : 開始日 Y-m-d} {to : 終了日 Y-m-d}';

    protected $description = '調整後価格の計算方法が J-Quants の AdjC と一致するか確認する';

    public function handle(JQuantsClientInterface $client): int
    {
        $rows = $client->dailyQuotesByCode($this->argument('code'), $this->argument('from'), $this->argument('to'));

        if ($rows === []) {
            $this->warn('データがありません');

            return self::FAILURE;
        }

        $events = collect($rows)->filter(fn ($r) => ! Decimal::equals($r['adj_factor'], 1, 12));
        $this->line('分割・併合の日: '.($events->isEmpty() ? 'なし（この期間では答え合わせになりません）' : $events->map(fn ($r) => "{$r['date']}（{$r['adj_factor']}）")->implode(', ')));

        foreach ([false => '当日に掛けない', true => '当日に掛ける'] as $sameDay => $label) {
            $results = (new AdjustedPriceCalculator((bool) $sameDay))->calculate($rows);
            $mismatches = [];

            foreach ($rows as $i => $row) {
                // API の AdjC は丸められている可能性があるため 0.1 円までの差は一致とみなす
                if ($row['api_adj_close'] !== null && $results[$i]['adj_close'] !== null
                    && ! Decimal::near($results[$i]['adj_close'], $row['api_adj_close'], '0.1')) {
                    $mismatches[] = [$row['date'], $row['close'], $row['api_adj_close'], $results[$i]['adj_close']];
                }
            }

            $this->newLine();
            $this->line("【{$label}】不一致 ".count($mismatches).' 件 / '.count($rows).' 件');
            if ($mismatches !== []) {
                $this->table(['日付', '調整前終値', 'API の AdjC', '計算値'], array_slice($mismatches, 0, 10));
            }
        }

        $this->newLine();
        $this->line('現在の設定 JQUANTS_ADJUST_SAME_DAY = '.(config('services.jquants.adjust_same_day') ? 'true（当日に掛ける）' : 'false（当日に掛けない）'));

        return self::SUCCESS;
    }
}
