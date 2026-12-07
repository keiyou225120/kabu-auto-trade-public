<?php

namespace App\Services\MarketData;

use App\Domain\MarketData\CommonStockClassifier;
use App\Models\Stock;
use App\Services\JQuants\JQuantsClientInterface;
use Illuminate\Support\Facades\DB;

/**
 * 過去の日の銘柄一覧を取り込み、市場区分の履歴（stock_market_periods）を作る（2026-11-18、検証データの偏りを直す）。
 * 日はどの順番に取り込んでもよい（2026-11-26）。前後の区間と同じ区分なら区間を伸ばし（両方同じならつなぎ）、違えば新しい区間を始める。
 * 上場廃止で今の一覧にない銘柄も stocks に加える（その銘柄が最後に載った日の社名・区分・業種で。普通株の見分けも同じ決まり）
 */
final class StockHistoryImporter
{
    public function __construct(private readonly JQuantsClientInterface $client, private readonly CommonStockClassifier $classifier) {}

    /** 1 日分を取り込む。すでに取り込んだ日は何もしない。戻り値は取り込んだ銘柄数（取り込まなかったら null） */
    public function importDay(string $date): ?int
    {
        if (DB::table('stock_list_dates')->where('date', $date)->exists()) {
            return null;
        }
        $stocks = $this->client->listedStocks($date);

        DB::transaction(function () use ($date, $stocks) {
            $now = now();
            // 銘柄ごとの区間（古い順）。日付の順番に関係なく正しく区間を作るため、その日の前後の区間を見る（2026-11-26、
            // 10 年データで 2021 年より前の日を後から足したとき、既にある銘柄の古い区間が作られなかった不具合を直した）
            $periods = DB::table('stock_market_periods')->orderBy('start_date')->get(['id', 'code', 'market_code', 'start_date', 'end_date'])->groupBy('code');
            $new = [];
            foreach ($stocks as $s) {
                $change = self::place($periods[$s['code']] ?? collect(), $s['market_code'], $date);
                foreach ($change['update'] as $id => $values) {
                    DB::table('stock_market_periods')->where('id', $id)->update($values + ['updated_at' => $now]);
                }
                if ($change['delete'] !== null) {
                    DB::table('stock_market_periods')->where('id', $change['delete'])->delete();
                }
                if ($change['insert']) {
                    $new[] = ['code' => $s['code'], 'market_code' => $s['market_code'], 'start_date' => $date, 'end_date' => $date, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            foreach (array_chunk($new, 500) as $chunk) {
                DB::table('stock_market_periods')->insert($chunk);
            }

            // 今の一覧にない銘柄（上場廃止）を stocks に加える・最後に載った日の情報に直す。今の一覧に載っている銘柄（最後に載った日が新しい）は変えない
            $known = Stock::whereIn('code', array_column($stocks, 'code'))->pluck('last_seen_on', 'code');
            $rows = [];
            foreach ($stocks as $s) {
                if (isset($known[$s['code']]) && $known[$s['code']] >= $date) {
                    continue;
                }
                $rows[] = [
                    'code' => $s['code'], 'name' => $s['name'], 'market_code' => $s['market_code'], 'market_name' => $s['market_name'],
                    'sector17_code' => $s['sector17_code'], 'sector33_code' => $s['sector33_code'], 'scale_category' => $s['scale_category'],
                    'is_common_stock' => $this->classifier->isCommonStock($s['code'], $s['market_code'], $s['sector33_code']),
                    'last_seen_on' => $date, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                Stock::upsert($chunk, ['code'], ['name', 'market_code', 'market_name', 'sector17_code', 'sector33_code', 'scale_category', 'is_common_stock', 'last_seen_on', 'updated_at']);
            }
            DB::table('stock_list_dates')->insert(['date' => $date, 'stock_count' => count($stocks), 'created_at' => $now, 'updated_at' => $now]);
        });

        return count($stocks);
    }

    /**
     * その日（$date）にその区分（$market）だった銘柄を、区間（古い順）のどこに入れるか（DB を知らない計算）。
     * - その日を含む区間があれば何もしない
     * - 前の区間と同じ区分なら前の区間を伸ばす。後ろの区間と同じ区分なら後ろの区間を前に伸ばす。両方同じなら 1 つにつなぐ
     * - どちらとも違えば、その日だけの新しい区間を作る
     *
     * @param  \Illuminate\Support\Collection<int, object{id: int, market_code: string, start_date: string, end_date: string}>  $periods
     * @return array{update: array<int, array<string, string>>, delete: ?int, insert: bool}
     */
    public static function place($periods, ?string $market, string $date): array
    {
        $before = null;
        $after = null;
        foreach ($periods as $p) {
            if ($p->start_date <= $date && $p->end_date >= $date) {
                return ['update' => [], 'delete' => null, 'insert' => false]; // その日を含む区間がある
            }
            if ($p->end_date < $date) {
                $before = $p;
            } elseif ($after === null) {
                $after = $p;
            }
        }
        $joinBefore = $before !== null && $before->market_code === $market;
        $joinAfter = $after !== null && $after->market_code === $market;
        if ($joinBefore && $joinAfter) {
            return ['update' => [$before->id => ['end_date' => $after->end_date]], 'delete' => $after->id, 'insert' => false];
        }
        if ($joinBefore) {
            return ['update' => [$before->id => ['end_date' => $date]], 'delete' => null, 'insert' => false];
        }
        if ($joinAfter) {
            return ['update' => [$after->id => ['start_date' => $date]], 'delete' => null, 'insert' => false];
        }

        return ['update' => [], 'delete' => null, 'insert' => true];
    }
}
