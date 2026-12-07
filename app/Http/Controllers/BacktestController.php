<?php

namespace App\Http\Controllers;

use App\Domain\Backtest\BacktestCondition;
use App\Http\Requests\BacktestStoreRequest;
use App\Jobs\ExportBacktestCsvJob;
use App\Models\BacktestExport;
use App\Models\BacktestRun;
use App\Models\FetchRun;
use App\Models\SimulationCondition;
use App\Models\StockSet;
use App\Services\Backtest\BacktestCoordinator;
use App\Services\Backtest\BacktestPreflight;
use App\Services\Backtest\BacktestResultPresenter;
use App\Services\Backtest\BacktestStartException;
use App\Services\Backtest\BacktestTarget;
use App\Services\Backtest\DailyView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * バックテストの実行・結果一覧・結果詳細・個別銘柄チャート（docs/03、04 §7〜10）
 */
class BacktestController extends Controller
{
    public function __construct(private readonly BacktestCoordinator $coordinator) {}

    /** 実行画面。?condition_id= で条件を選んだ状態、?run= で実行中の状態を表示する */
    public function create(Request $request, BacktestPreflight $preflight): View
    {
        $this->coordinator->recoverStaleRuns();

        $conditions = SimulationCondition::orderBy('name')->get();
        // 条件ごとの「選べる期間」（遡り日数が条件で変わるため）
        $ranges = $conditions->mapWithKeys(fn (SimulationCondition $c) => [
            $c->id => $preflight->availableRange(BacktestCondition::fromSnapshot($c->toSnapshot())),
        ]);

        $run = $request->filled('run')
            ? BacktestRun::find($request->integer('run'))
            : BacktestRun::whereIn('status', BacktestRun::ACTIVE_STATUSES)->latest('id')->first();

        // 対象の初期値：入力エラーで戻ったときはその入力、それ以外は前回実行したときの対象（なければ 3 市場）
        $last = BacktestRun::whereNotNull('target')->latest('id')->value('target');
        $last = is_string($last) ? json_decode($last, true) : $last;
        $target = [
            'type' => old('target_type', $last['type'] ?? BacktestTarget::TYPE_MARKETS),
            'markets' => old('markets', ($last['type'] ?? null) === BacktestTarget::TYPE_MARKETS ? $last['markets'] : SimulationCondition::DEFAULT_MARKETS),
            'set_id' => old('stock_set_id', $last['set_id'] ?? null),
        ];

        return view('backtests.create', [
            'target' => $target,
            'stockSets' => StockSet::orderBy('name')->get(['id', 'name', 'stock_count']),
            'conditions' => $conditions,
            'ranges' => $ranges,
            'selectedId' => old('condition_id', $request->integer('condition_id') ?: $run?->simulation_condition_id),
            'run' => $run,
            'runStatus' => $run ? $this->statusData($run) : null,
            'fetchRunning' => FetchRun::where('status', FetchRun::STATUS_RUNNING)->exists(),
        ]);
    }

    public function store(BacktestStoreRequest $request): RedirectResponse
    {
        try {
            $run = $this->coordinator->start(
                SimulationCondition::findOrFail($request->integer('condition_id')),
                $request->input('start_date'),
                $request->input('end_date'),
                target: $request->target(),
            );
        } catch (BacktestStartException $e) {
            return back()->withInput()->withErrors(['run' => $e->getMessage()]);
        }

        return redirect()->route('backtests.create', ['run' => $run->id]);
    }

    /** 実行状況（ポーリング用） */
    public function status(BacktestRun $backtest): JsonResponse
    {
        $this->coordinator->recoverStaleRuns();

        return response()->json($this->statusData($backtest->fresh()));
    }

    public function cancel(BacktestRun $backtest): JsonResponse
    {
        $cancelled = $this->coordinator->cancel($backtest);

        return response()->json($this->statusData($backtest->fresh()) + [
            'message' => $cancelled ? null : '実行中ではないため中止できません',
        ], $cancelled ? 200 : 409);
    }

    /** 並び替えに使える列（URL の値 => カラム） */
    private const SORTS = [
        'favorite' => 'is_favorite',
        'created_at' => 'id',                     // 実行日時（ID は実行順なので ID で並べる）
        'condition_name' => 'condition_name',
        'target' => 'target_label',               // 対象（市場か銘柄セット。2026-11-08）
        'period' => 'start_date',
        'status' => 'status',
        'return_rate' => 'return_rate',           // 利回り（2026-11-06 に累積損益から変更）
        'monthly_return' => 'monthly_return',     // 月あたり利回り（2026-11-11。SQL で 利回り × 20 ÷ 営業日数 を計算して並べる）
    ];

    /**
     * 結果一覧。?q=売買ルール名・対象の一部 で検索、?sort=列&dir=asc|desc で並び替える。
     * 並び替えを選んでいない初期表示だけ、お気に入りを上にまとめて新しい順に並べる
     */
    public function index(Request $request): View
    {
        $this->coordinator->recoverStaleRuns();

        $q = trim((string) $request->query('q'));
        $sort = array_key_exists($request->query('sort'), self::SORTS) ? $request->query('sort') : null;
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';

        // 検索は売買ルール名と対象（市場名・銘柄セット名）
        $query = BacktestRun::query()->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('condition_name', 'like', '%'.$q.'%')->orWhere('target_label', 'like', '%'.$q.'%')));
        if ($sort === null) {
            $query->orderByDesc('is_favorite')->orderByDesc('id');
        } else {
            $column = self::SORTS[$sort];
            if ($sort === 'return_rate' || $sort === 'monthly_return') {
                $query->orderByRaw('return_rate IS NULL'); // 利回りのない実行（中止・失敗・実行中）は常に最後
            }
            if ($sort === 'monthly_return') {
                $query->orderByRaw('return_rate * 20.0 / NULLIF(total_days, 0) '.$dir);
            } else {
                $query->orderBy($column, $dir);
            }
            if ($sort === 'period') {
                $query->orderBy('end_date', $dir); // 開始日が同じなら終了日で
            }
            $query->orderByDesc('id');
        }

        return view('backtests.index', [
            'runs' => $query->paginate(50)->withQueryString(),
            'sort' => $sort,
            'dir' => $dir,
            'q' => $q,
        ]);
    }

    /**
     * 一括削除（2026-11-06）。売買イベント・日ごとの記録・CSV の記録は DB の連動削除で一緒に消え、出力済みの CSV ファイルも消す。
     * 待機中・実行中の結果は消さない（実行中のジョブが書き込み先を失うため）
     */
    public function bulkDestroy(Request $request): RedirectResponse
    {
        $ids = array_map('intval', (array) $request->input('ids', []));
        $runs = BacktestRun::whereIn('id', $ids)->get();
        [$active, $deletable] = $runs->partition(fn (BacktestRun $run) => $run->isActive());

        foreach ($deletable as $run) {
            foreach (BacktestExport::where('backtest_run_id', $run->id)->whereNotNull('path')->pluck('path') as $path) {
                Storage::delete($path);
            }
            $run->delete();
        }

        $message = $deletable->isEmpty() ? '削除できる結果が選ばれていません' : "{$deletable->count()} 件の結果を削除しました";
        if ($active->isNotEmpty()) {
            $message .= "（待機中・実行中の {$active->count()} 件は削除していません）";
        }

        return back()->with('success', $message);
    }

    /** お気に入りを切り替え、元の画面に戻る */
    public function favorite(BacktestRun $backtest): RedirectResponse
    {
        $backtest->forceFill(['is_favorite' => ! $backtest->is_favorite])->save();

        return back();
    }

    /** 結果詳細。売買イベントは ?date=約定日&q=銘柄&sort=列&dir=asc|desc&page= で絞り込み・並び替え・ページ送りする */
    public function show(Request $request, BacktestRun $backtest, BacktestResultPresenter $presenter): View
    {
        $filters = [
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date')) ? $request->query('date') : null,
            'q' => trim((string) $request->query('q')) ?: null,
            'sort' => in_array($request->query('sort'), [...array_keys(BacktestResultPresenter::EVENT_SORTS), 'holding_days'], true) ? $request->query('sort') : null,
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
        ];

        return view('backtests.show', ['run' => $backtest, 'filters' => $filters] + ($backtest->isCompleted() ? $presenter->detail($backtest, $filters) : []));
    }

    /**
     * 日ごとの様子（その日の約定と、前営業日の判断の順位）を、結果詳細に差し込む HTML の断片で返す。
     * 期間外の日は、その前で最も近い営業日（なければ最初の日）に寄せる
     */
    public function day(Request $request, BacktestRun $backtest, string $date, DailyView $view): View
    {
        abort_unless($backtest->isCompleted() && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date), 404);

        $dates = $backtest->daily()->orderBy('date')->pluck('date');
        $date = $dates->last(fn ($d) => $d <= $date) ?? $dates->first();
        abort_if($date === null, 404);

        return view('backtests._day', ['run' => $backtest, 'day' => $view->forDate($backtest, $date, $request->boolean('all'))]);
    }

    public function stock(BacktestRun $backtest, string $code, BacktestResultPresenter $presenter): View
    {
        abort_unless($backtest->isCompleted(), 404);

        return view('backtests.stock', ['run' => $backtest] + $presenter->stock($backtest, $code));
    }

    /**
     * CSV 出力を始める（銘柄ごとの判断と売買の結果。docs/03 §11）。作成はキューのジョブで行い、画面は進み具合をポーリングする
     */
    public function exportStart(BacktestRun $backtest): JsonResponse
    {
        if (! $backtest->isCompleted()) {
            return response()->json(['message' => '完了した結果だけ CSV に出力できます'] + $this->exportData($backtest), 409);
        }
        // 株価が変わる途中で計算し直すと結果がずれるので、データ取得中・バックテスト実行中は受け付けない
        if (FetchRun::where('status', FetchRun::STATUS_RUNNING)->exists() || BacktestRun::whereIn('status', BacktestRun::ACTIVE_STATUSES)->exists()) {
            return response()->json(['message' => 'データ取得中、またはバックテストの実行中は出力できません。終わってから出力してください'] + $this->exportData($backtest), 409);
        }

        $export = $backtest->exports()->latest('id')->first();
        if ($export === null || ! $export->isActive()) {
            $export = $backtest->exports()->create(['status' => BacktestExport::STATUS_QUEUED]);
            ExportBacktestCsvJob::dispatch($export->id);
        }

        return response()->json($this->exportData($backtest));
    }

    /** CSV 出力の進み具合（ポーリング用） */
    public function exportStatus(BacktestRun $backtest): JsonResponse
    {
        return response()->json($this->exportData($backtest));
    }

    /** 作成済みの CSV をダウンロードする */
    public function exportDownload(BacktestRun $backtest): StreamedResponse
    {
        $export = $backtest->exports()->where('status', BacktestExport::STATUS_COMPLETED)->latest('id')->first();
        abort_if($export === null || ! Storage::exists($export->path), 404);

        // ファイル名：backtest_9_R3 短期線で売る_20250220-20260804.csv（ファイル名に使えない文字は _ に置き換える）
        $name = str_replace(['\\', '/', ':', '*', '?', '"', '<', '>', '|'], '_', $backtest->condition_name);
        $filename = sprintf('backtest_%d_%s_%s-%s.csv', $backtest->id, $name, str_replace('-', '', $backtest->start_date), str_replace('-', '', $backtest->end_date));

        return Storage::download($export->path, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<string, mixed> */
    private function exportData(BacktestRun $run): array
    {
        $export = $run->exports()->latest('id')->first();

        return ['export' => $export === null ? null : [
            'status' => $export->status,
            'status_label' => BacktestExport::STATUS_LABELS[$export->status] ?? $export->status,
            'is_active' => $export->isActive(),
            'processed_days' => $export->processed_days,
            'total_days' => $export->total_days,
            'row_count' => $export->row_count,
            'mismatch' => $export->mismatch,
            'error_message' => $export->error_message,
            'finished_at' => $export->finished_at?->format('Y-m-d H:i'),
            'download_url' => $export->status === BacktestExport::STATUS_COMPLETED ? route('backtests.export.download', $run) : null,
        ]];
    }

    /** @return array<string, mixed> */
    private function statusData(BacktestRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => $run->status,
            'status_label' => $run->statusLabel(),
            'is_active' => $run->isActive(),
            'cancel_requested' => $run->cancel_requested,
            'processed_days' => $run->processed_days,
            'total_days' => $run->total_days,
            'error_message' => $run->error_message,
            'waiting_too_long' => $this->coordinator->isWaitingTooLong($run),
            'result_url' => $run->isCompleted() ? route('backtests.show', $run) : null,
            'status_url' => route('backtests.status', $run),
            'cancel_url' => route('backtests.cancel', $run),
            'condition_name' => $run->condition_name,
            'period' => str_replace('-', '/', $run->start_date).'〜'.str_replace('-', '/', $run->end_date),
        ];
    }
}
