<?php

namespace App\Domain\Backtest;

use App\Domain\MarketData\Decimal;

/**
 * CSV 出力（銘柄ごとの判断と売買の結果）の 1 行を組み立てる（docs/03 §11）。DB を知らない純粋な計算。
 *
 * 1 行 ＝ 1 つの判断日にスクリーニングを通過した 1 銘柄。買った行には、対応する売りの結果を同じ行に並べる。
 * Excel でそのまま計算できるよう、数値には桁区切りや単位を付けず、日付は 2025/02/20 の形にする。
 */
final class CandidateCsvRow
{
    /** CSV に並べる MA の本数（買い MA の上限） */
    public const MA_COLUMNS = 5;

    private const SKIP_LABELS = [
        BacktestEngine::SKIP_NO_SLOT => '空き枠なし',
        BacktestEngine::SKIP_HELD => '保有中',
        BacktestEngine::SKIP_PRICE_OVER => '株価上限超え',
        BacktestEngine::SKIP_PRICE_UNDER => '株価下限未満',
        BacktestEngine::SKIP_ZERO_QUANTITY => '株数が0',
    ];

    private const SELL_LABELS = ['sell' => '売り', 'delist' => '上場廃止決済'];

    /** @return list<string> 見出し（日本語） */
    public static function headers(): array
    {
        $headers = ['判断日', '銘柄コード', '銘柄名', '市場', '順位', '通過銘柄数', '判断日の終値'];
        for ($i = 1; $i <= self::MA_COLUMNS; $i++) {
            array_push($headers, "MA{$i}_期間", "MA{$i}_最低上昇率", "MA{$i}_上昇率", "MA{$i}_係数", "MA{$i}_点数");
        }

        return array_merge($headers, [
            '最終点数', '判定', '買わなかった理由', '取引番号',
            '買い約定日', '買値', '株数', '買付額',
            '売りの区分', '売りの判断日', '売り約定日', '売値', '保有日数', '取引損益', '損益率', '勝敗', '売り理由',
            // 下位を外す・株価の範囲を先に当てる条件のときだけ値が入る（2026-11-19、第4弾。DB 集計と突き合わせるため）
            '調整前の終値', '52週高値への近さ', '12-1モメンタム', '1か月の上がり方', '売買代金の平均', '外した物差し',
            // 値動きの大きさ 60 日で外す条件のときだけ（2026-11-27。前からある列の並びを変えないよう最後に足す）
            '値動きの大きさ60日',
        ]);
    }

    /**
     * @param  array{code: string, rank: int, score: string, rates: array<int, string>, close: string, decision: string, skip_reason: ?string}  $candidate  エンジンから受け取った通過銘柄
     * @param  array{name: string, market: string}  $stock
     * @param  array{id: int, no: ?int, side: string, execution_date: string, price: ?string, quantity: int}|null  $buy  保存済みの買い（buy / buy_skipped）
     * @param  array{side: string, decision_date: ?string, execution_date: string, price: string, pnl: string, reason: string}|null  $sell  対応する売り（売り・上場廃止決済）
     * @param  string|null  $endClose  売っていない場合の、終了日の終値（評価に使う）
     * @return list<string|int|null>
     */
    public static function values(
        BacktestCondition $condition,
        string $decisionDate,
        int $passCount,
        array $candidate,
        array $stock,
        ?array $buy,
        ?array $sell,
        ?int $holdingDays,
        ?string $endClose,
    ): array {
        $row = [
            self::date($decisionDate),
            substr($candidate['code'], 0, 4),
            $stock['name'],
            $stock['market'],
            $candidate['rank'],
            $passCount,
            self::price($candidate['close']),
        ];

        for ($i = 0; $i < self::MA_COLUMNS; $i++) {
            $ma = $condition->buyMas[$i] ?? null;
            if ($ma === null) {
                array_push($row, null, null, null, null, null);

                continue;
            }
            $rate = $candidate['rates'][$ma['period']] ?? null;
            array_push(
                $row,
                $ma['period'],
                $ma['min_rate'] === null ? null : self::number($ma['min_rate']), // 下限なしは空欄
                $rate === null ? null : Num::round($rate, 3),
                self::number($ma['weight']),
                $rate === null ? null : Num::round(bcmul($rate, $ma['weight'], Num::SCALE), 3),
            );
        }

        $bought = $buy !== null && $buy['side'] === 'buy';
        $judgement = match (true) {
            $candidate['decision'] === 'cut' => '下位で外した',
            $candidate['decision'] !== 'buy' => '買わず',
            $buy === null => '買い（記録なし）',
            $bought => '買い',
            default => '買い見送り',
        };

        array_push(
            $row,
            $candidate['score'],
            $judgement,
            in_array($candidate['decision'], ['buy', 'cut'], true) ? null : (self::SKIP_LABELS[$candidate['skip_reason']] ?? $candidate['skip_reason']),
            $buy['no'] ?? null, // 取引番号＝画面と同じ No（2026-11-11 までは DB の取引 ID）
        );

        if (! $bought) {
            return array_merge($row, array_fill(0, 13, null), self::extra($candidate));
        }

        $buyPrice = Decimal::normalize($buy['price'], 6);
        $exitPrice = $sell !== null ? Decimal::normalize($sell['price'], 6) : Decimal::normalize($endClose, 6);
        $pnl = $sell !== null
            ? Decimal::normalize($sell['pnl'], 6)
            : ($exitPrice === null ? null : bcmul(bcsub($exitPrice, $buyPrice, 6), (string) $buy['quantity'], 6));

        array_push(
            $row,
            self::date($buy['execution_date']),
            self::price($buyPrice),
            $buy['quantity'],
            Num::round(bcmul($buyPrice, (string) $buy['quantity'], 6), 0),
            $sell !== null ? (self::SELL_LABELS[$sell['side']] ?? $sell['side']) : '未売却',
            $sell !== null ? self::date($sell['decision_date']) : null,
            $sell !== null ? self::date($sell['execution_date']) : null,
            $exitPrice === null ? null : self::price($exitPrice),
            $holdingDays,
            $pnl === null ? null : Num::round($pnl, 0),
            $exitPrice === null || bccomp($buyPrice, '0', 6) === 0 ? null : Num::round(bcmul(bcsub(bcdiv($exitPrice, $buyPrice, Num::SCALE), '1', Num::SCALE), '100', Num::SCALE), 2),
            match (true) {
                $sell === null => '未決済',
                bccomp($pnl, '0', 6) > 0 => '勝ち',
                bccomp($pnl, '0', 6) < 0 => '負け',
                default => '引き分け',
            },
            $sell['reason'] ?? null,
        );

        return array_merge($row, self::extra($candidate));
    }

    /** 下位を外す条件の列（物差しの値は小数 6 桁、売買代金の平均は円の整数）。使わない条件では空欄 */
    private static function extra(array $candidate): array
    {
        $f = $candidate['factors'] ?? [];
        $num = fn (?float $v, int $digits) => $v === null ? null : number_format($v, $digits, '.', '');
        $labels = ['high52' => '52週高値', 'mom12_1' => '12-1', 'ret1m' => '1か月', 'vol60' => '値動き60日'];

        return [
            isset($candidate['raw_close']) ? self::price($candidate['raw_close']) : null,
            $num($f['high52'] ?? null, 6),
            $num($f['mom12_1'] ?? null, 6),
            $num($f['ret1m'] ?? null, 6),
            $num($candidate['turnover_avg'] ?? null, 0),
            ($candidate['cut_by'] ?? []) === [] ? null : implode('・', array_map(fn ($c) => $labels[$c] ?? $c, $candidate['cut_by'])),
            $num($f['vol60'] ?? null, 6),
        ];
    }

    /** 2025-02-20 → 2025/02/20（日本の Excel で日付として扱われやすい形） */
    private static function date(?string $date): ?string
    {
        return $date === null ? null : str_replace('-', '/', substr($date, 0, 10));
    }

    /** 株価：小数があるときだけ小数第 2 位まで（例 2927.5、262） */
    private static function price(string $value): string
    {
        return self::trim(Num::round(Decimal::normalize($value, 6), 2));
    }

    /** 設定値（最低上昇率・係数）：余分な 0 を付けない */
    private static function number(string $value): string
    {
        return self::trim(Decimal::normalize($value, 6));
    }

    private static function trim(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
