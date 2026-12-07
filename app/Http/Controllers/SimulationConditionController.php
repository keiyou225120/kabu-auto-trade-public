<?php

namespace App\Http\Controllers;

use App\Http\Requests\SimulationConditionRequest;
use App\Models\SimulationCondition;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/**
 * 売買ルールの一覧・登録・詳細・編集・削除（docs/02、04 §4〜6）
 */
class SimulationConditionController extends Controller
{
    /** 一覧の並べ替えに使える列（?sort= の値 => 並べる値） */
    private const SORTS = ['name', 'capital', 'target_holdings', 'buy_mas', 'sell_groups', 'updated_at'];

    /** 一覧のページあたりの件数 */
    public const PER_PAGE = 50;

    /**
     * 一覧。?q=売買ルール名の一部 で検索、?sort=列&dir=asc|desc で並べ替え、50 件ずつページ分けする。
     * 「買い MA」「売りの使用グループ」は DB の列ではなく画面用の文字なので、全件を読んでから PHP で並べる
     * （条件は多くても数千件なので十分速い）。並べ替えを選んでいなければ更新日時の新しい順
     */
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q'));
        $sort = in_array($request->query('sort'), self::SORTS, true) ? $request->query('sort') : null;
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';

        $conditions = SimulationCondition::query()
            ->when($q !== '', fn ($query) => $query->where('name', 'like', '%'.$q.'%'))
            ->orderByDesc('updated_at')->orderByDesc('id')->get();

        if ($sort !== null) {
            $value = fn (SimulationCondition $c) => match ($sort) {
                'buy_mas' => array_column($c->buy_mas, 'period'), // 期間の並び（5/25 ＜ 5/75 ＜ 10/…）で比べる
                'sell_groups' => $c->sellGroupsLabel(),
                'updated_at' => $c->updated_at->getTimestamp(),
                default => $c->{$sort},
            };
            // 同じ値どうしは ID の順にそろえる（並べるたびに順番が変わらないように）
            $conditions = $conditions->sort(function ($a, $b) use ($value, $dir) {
                $order = $value($a) <=> $value($b) ?: $a->id <=> $b->id;

                return $dir === 'asc' ? $order : -$order;
            })->values();
        }

        $page = LengthAwarePaginator::resolveCurrentPage();
        $paginator = new LengthAwarePaginator(
            $conditions->forPage($page, self::PER_PAGE)->values(), $conditions->count(), self::PER_PAGE, $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return view('conditions.index', ['conditions' => $paginator, 'q' => $q, 'sort' => $sort]);
    }

    /** 一括削除（2026-11-06）。過去のバックテスト結果は消さない（結果は実行時の条件の写しを持つ） */
    public function bulkDestroy(Request $request): RedirectResponse
    {
        $ids = array_map('intval', (array) $request->input('ids', []));
        $count = $ids === [] ? 0 : SimulationCondition::whereIn('id', $ids)->delete();

        return back()->with('success', $count === 0 ? '削除する売買ルールが選ばれていません' : "{$count} 件の売買ルールを削除しました");
    }

    /** 新規登録画面。?copy_from=条件ID なら、その条件の中身を初期値にする（複製。保存するまで DB には入らない） */
    public function create(Request $request): View
    {
        $source = $request->filled('copy_from') ? SimulationCondition::findOrFail($request->integer('copy_from')) : null;

        return view('conditions.create', [
            'condition' => $source?->replicateForCopy() ?? SimulationCondition::defaults(),
            'source' => $source,
        ]);
    }

    public function store(SimulationConditionRequest $request): RedirectResponse
    {
        $condition = SimulationCondition::create($request->toAttributes());

        return redirect()->route('conditions.show', $condition)->with('success', '売買ルールを登録しました');
    }

    public function show(SimulationCondition $condition): View
    {
        return view('conditions.show', [
            'condition' => $condition,
            'runs' => $condition->backtestRuns()->latest('id')->limit(10)->get(),
        ]);
    }

    public function edit(SimulationCondition $condition): View
    {
        return view('conditions.edit', ['condition' => $condition]);
    }

    public function update(SimulationConditionRequest $request, SimulationCondition $condition): RedirectResponse
    {
        $condition->update($request->toAttributes());

        return redirect()->route('conditions.show', $condition)->with('success', '売買ルールを更新しました');
    }

    /** 条件だけを削除する。過去のバックテスト結果はスナップショットで残る */
    public function destroy(SimulationCondition $condition): RedirectResponse
    {
        $condition->delete();

        return redirect()->route('conditions.index')->with('success', "売買ルール「{$condition->name}」を削除しました");
    }
}
