<?php

namespace App\Http\Controllers;

use App\Domain\MarketData\Decimal;
use App\Domain\StockSet\RandomPicker;
use App\Http\Requests\StockSetRequest;
use App\Models\SimulationCondition;
use App\Models\Stock;
use App\Models\StockSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * 銘柄セットの一覧・登録・詳細・名前とメモの変更・削除（docs/01 §10、04 §17）。
 * 入口はデータ管理画面。中の銘柄は作った後は変えない（変えるときは「複製」で登録画面を開き、別のセットにする）
 */
class StockSetController extends Controller
{
    private const SORTS = ['name', 'stock_count', 'method', 'created_at'];

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q'));
        $sort = in_array($request->query('sort'), self::SORTS, true) ? $request->query('sort') : null;
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';

        $query = StockSet::query()->when($q !== '', fn ($w) => $w->where('name', 'like', '%'.$q.'%'));
        $sort === null ? $query->orderByDesc('id') : $query->orderBy($sort, $dir)->orderByDesc('id');

        return view('stock-sets.index', ['sets' => $query->paginate(50)->withQueryString(), 'q' => $q, 'sort' => $sort]);
    }

    /** 登録画面。全銘柄を表で出し、画面の JS で絞り込み・並べ替え・選択をする。?copy_from=ID なら、その中身を選んだ状態で開く */
    public function create(Request $request): View
    {
        $source = $request->filled('copy_from') ? StockSet::findOrFail($request->integer('copy_from')) : null;

        return view('stock-sets.create', [
            'stocks' => $this->stockRows(),
            'selected' => $source?->codes() ?? [],
            'source' => $source,
            'markets' => SimulationCondition::MARKETS + ['0105' => 'TOKYO PRO Market'],
            'sectors' => Stock::SECTOR33,
        ]);
    }

    public function store(StockSetRequest $request): RedirectResponse
    {
        $codes = $request->codes();
        // 無作為に選んだ結果（と手で足した銘柄）を 1 つのセットにするときは、種と無作為に選んだ件数を記録する
        $isRandom = in_array($request->input('method'), [StockSet::METHOD_RANDOM, StockSet::METHOD_MIXED], true) && $request->filled('seed');
        $splitting = $request->input('save_as') === 'split';
        $seed = $request->filled('seed') ? $request->integer('seed') : ($splitting ? RandomPicker::newSeed() : null);

        $created = DB::transaction(function () use ($request, $codes, $isRandom, $splitting, $seed) {
            if (! $splitting) {
                return [$this->createSet($request->input('name'), $request->memoWithHistory(), $codes, $isRandom
                    ? ['method' => $request->input('method'), 'seed' => $seed, 'random_count' => $request->integer('random_count') ?: count($codes)]
                    : ['method' => StockSet::METHOD_MANUAL])];
            }
            $groups = RandomPicker::split($codes, $request->integer('groups'), $seed);

            return array_map(fn ($group, $i) => $this->createSet($request->input('name').'-'.($i + 1), $request->memoWithHistory(), $group, [
                'method' => StockSet::METHOD_SPLIT, 'seed' => $seed, 'group_no' => $i + 1, 'group_count' => count($groups),
            ]), $groups, array_keys($groups));
        });

        $message = count($created) === 1
            ? "銘柄セット「{$created[0]->name}」（".count($codes).' 件）を登録しました'
            : count($created).' 組の銘柄セットを登録しました（種 '.$seed.'）';

        return redirect()->route(count($created) === 1 ? 'stock-sets.show' : 'stock-sets.index', count($created) === 1 ? $created[0] : [])->with('success', $message);
    }

    public function show(StockSet $stockSet): View
    {
        $stocks = Stock::whereIn('code', $stockSet->codes())->orderBy('code')->get();

        return view('stock-sets.show', ['set' => $stockSet, 'stocks' => $stocks, 'markets' => SimulationCondition::MARKETS + ['0105' => 'TOKYO PRO Market']]);
    }

    /** 名前とメモだけ変えられる（中の銘柄は変えない） */
    public function update(Request $request, StockSet $stockSet): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('stock_sets', 'name')->ignore($stockSet->id)],
            'memo' => ['nullable', 'string', 'max:8000'],
        ], [], ['name' => '名前', 'memo' => 'メモ']);
        $stockSet->update($data);

        return redirect()->route('stock-sets.show', $stockSet)->with('success', '名前とメモを保存しました');
    }

    public function destroy(StockSet $stockSet): RedirectResponse
    {
        $stockSet->delete();

        return redirect()->route('stock-sets.index')->with('success', "銘柄セット「{$stockSet->name}」を削除しました");
    }

    /** 一括削除。過去のバックテスト結果は、使った銘柄の写しを持つので消えない */
    public function bulkDestroy(Request $request): RedirectResponse
    {
        $ids = array_map('intval', (array) $request->input('ids', []));
        $count = $ids === [] ? 0 : StockSet::whereIn('id', $ids)->delete();

        return back()->with('success', $count === 0 ? '削除する銘柄セットが選ばれていません' : "{$count} 件の銘柄セットを削除しました");
    }

    /**
     * 登録画面の「○件を無作為に選ぶ」。候補（いま絞り込んでいる銘柄のうち、まだ選んでいないもの）から選び、使った種を返す。
     * 同じ候補と同じ種なら同じ結果になるよう、選ぶのはサーバー側（RandomPicker）で行う
     */
    public function pick(Request $request): JsonResponse
    {
        $data = $request->validate([
            'codes' => ['required', 'array', 'min:1'],
            'codes.*' => ['string'],
            'count' => ['required', 'integer', 'min:1'],
            'seed' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ], [], ['count' => '件数', 'seed' => '乱数の種']);
        $seed = $data['seed'] ?? RandomPicker::newSeed();

        return response()->json(['codes' => RandomPicker::pick($data['codes'], (int) $data['count'], $seed), 'seed' => $seed]);
    }

    /**
     * 登録画面の「期間中の上昇率」：開始日以後の最初の終値から、終了日以前の最後の終値までの上昇率（%、調整後）
     */
    public function returns(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after:from'],
        ], [], ['from' => '開始日', 'to' => '終了日']);

        $first = DB::table('daily_quotes')->whereNotNull('adj_close')->where('date', '>=', $data['from'])->where('date', '<=', $data['to'])
            ->groupBy('code')->selectRaw('code, min(date) as first_date, max(date) as last_date');
        $rows = DB::table('daily_quotes as a')
            ->joinSub($first, 'f', fn ($j) => $j->on('a.code', '=', 'f.code')->on('a.date', '=', 'f.first_date'))
            ->join('daily_quotes as b', fn ($j) => $j->on('b.code', '=', 'f.code')->on('b.date', '=', 'f.last_date'))
            ->get(['a.code', 'a.adj_close as first_close', 'b.adj_close as last_close']);

        $rates = [];
        foreach ($rows as $row) {
            $start = Decimal::normalize($row->first_close, 6);
            if (bccomp($start, '0', 6) > 0) {
                $rates[$row->code] = round((float) bcdiv(bcmul(bcsub(Decimal::normalize($row->last_close, 6), $start, 6), '100', 10), $start, 10), 2);
            }
        }

        return response()->json(['rates' => $rates]);
    }

    /** @param  list<string>  $codes */
    private function createSet(string $name, ?string $memo, array $codes, array $attributes): StockSet
    {
        $set = StockSet::create(['name' => $name, 'memo' => $memo, 'stock_count' => count($codes)] + $attributes);
        foreach (array_chunk($codes, 500) as $chunk) {
            DB::table('stock_set_items')->insert(array_map(fn ($code) => ['stock_set_id' => $set->id, 'code' => $code], $chunk));
        }

        return $set;
    }

    /** 登録画面の表に出す全銘柄（コード・名前・市場・普通株か・業種・最新の終値） */
    private function stockRows(): array
    {
        // ほとんどの銘柄はデータ全体の最新日に終値があるので、まずその日を 1 回で読む（全期間を銘柄ごとに集計すると遅いため）。
        // その日に終値がない銘柄（上場廃止・売買のない銘柄など）だけ、銘柄ごとの最後の終値を探す
        $latestDate = DB::table('daily_quotes')->max('date');
        $closes = DB::table('daily_quotes')->where('date', $latestDate)->whereNotNull('adj_close')->pluck('adj_close', 'code')->all();
        $missing = Stock::whereNotIn('code', array_keys($closes))->pluck('code')->all();
        foreach (array_chunk($missing, 500) as $chunk) {
            $latest = DB::table('daily_quotes')->whereIn('code', $chunk)->whereNotNull('adj_close')->groupBy('code')->selectRaw('code, max(date) as last_date');
            $closes += DB::table('daily_quotes as q')->joinSub($latest, 'l', fn ($j) => $j->on('q.code', '=', 'l.code')->on('q.date', '=', 'l.last_date'))
                ->pluck('q.adj_close', 'q.code')->all();
        }

        return Stock::orderBy('code')->get(['code', 'name', 'market_code', 'is_common_stock', 'sector33_code'])->map(fn (Stock $s) => [
            'code' => $s->code,
            'name' => $s->name,
            'market' => $s->market_code,
            'common' => $s->is_common_stock,
            'sector' => $s->sector33_code,
            'close' => isset($closes[$s->code]) ? (float) $closes[$s->code] : null,
        ])->all();
    }
}
