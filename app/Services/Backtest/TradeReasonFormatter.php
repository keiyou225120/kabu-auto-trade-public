<?php

namespace App\Services\Backtest;

use App\Support\Format;

/**
 * 売買イベントの判断理由を、画面に出す 1 行の文にする（docs/04 §9 の 3）
 *   買い：「3 位／点数 4.27（MA5 +1.200%、MA25 +0.850%）」
 *   売り：「A：圏外」「B：MA25 −0.310% ≤ −0.30%」「D：終値 920 ≤ 線 931（最高値 1,034 の −10%）」「E：買って 5 営業日」「F：損切り（線 950）」
 */
final class TradeReasonFormatter
{
    public function format(string $side, ?array $reason): string
    {
        return match ($side) {
            'buy' => $this->buy($reason ?? []),
            'sell' => $this->sell($reason ?? []),
            'delist' => '上場廃止（最終データ日の終値で決済）',
            'sell_skipped' => '約定価格がない（売買停止など）ため見送り。保有を続けます',
            'buy_skipped' => '約定価格がない（売買停止など）ため見送り',
            default => '',
        };
    }

    private function buy(array $reason): string
    {
        $rates = [];
        foreach ($reason['rates'] ?? [] as $period => $rate) {
            $rates[] = "MA{$period} ".Format::rate((string) $rate);
        }

        if (isset($reason['volume_ratio'])) {
            $rates[] = "出来高 {$reason['volume_ratio']} 倍";
        }
        if (isset($reason['volatility'])) {
            $rates[] = "値動き {$reason['volatility']}%";
        }

        return "{$reason['rank']} 位／点数 {$reason['score']}（".implode('、', $rates).'）';
    }

    private function sell(array $reason): string
    {
        $parts = [];
        foreach ($reason['groups'] ?? [] as $group) {
            $parts[] = match ($group['group']) {
                'A' => $group['rank'] === null
                    ? 'A：圏外'
                    : "A：順位 {$group['rank']} 位（保持 {$group['keep']} 位以内）",
                'B' => 'B：'.implode(' かつ ', array_map(
                    fn ($i) => "MA{$i['period']} ".Format::rate((string) $i['rate']).' ≤ '.str_replace('-', '−', (string) $i['threshold']).'%',
                    $group['items'],
                )),
                'C' => 'C：'.implode(' かつ ', array_map(fn ($i) => "MA{$i['a']} ＜ MA{$i['b']}", $group['items'])),
                'D' => 'D：終値 '.Format::price((string) $group['close']).' ≤ 線 '.Format::price((string) $group['line'])
                    .'（最高値 '.Format::price((string) $group['peak'])." の −{$group['pct']}%）",
                'E' => "E：買って {$group['days']} 営業日（{$group['limit']} 営業日で売る）",
                'F' => 'F：日中に'.($group['kind'] === 'take' ? '利確' : '損切り').'（線 '.Format::price((string) $group['line'])
                    .($group['gap'] ? '、寄付で線を越えたので寄付で売却' : '').'）',
                default => '',
            };
        }

        return implode('、', $parts);
    }
}
