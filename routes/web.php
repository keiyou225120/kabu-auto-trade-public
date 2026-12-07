<?php

use App\Http\Controllers\BacktestController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MetricsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PortfolioController;
use App\Http\Controllers\SimulationConditionController;
use App\Http\Controllers\StockSetController;
use App\Http\Controllers\TradingController;
use Illuminate\Support\Facades\Route;

// 自動運用（V2。docs/06 §7）。アプリの最初の画面
Route::get('/', [TradingController::class, 'index'])->name('trading.index');
Route::prefix('trading')->name('trading.')->group(function () {
    Route::get('/portfolios/create', [PortfolioController::class, 'create'])->name('portfolios.create');   // 運用の設定（作る）
    Route::post('/portfolios', [PortfolioController::class, 'store'])->name('portfolios.store');
    Route::get('/portfolios/{portfolio}/edit', [PortfolioController::class, 'edit'])->name('portfolios.edit'); // 運用の設定（変える）
    Route::put('/portfolios/{portfolio}', [PortfolioController::class, 'update'])->name('portfolios.update');
    Route::delete('/portfolios/{portfolio}', [PortfolioController::class, 'destroy'])->name('portfolios.destroy'); // 運用を削除する（停止中だけ）
    Route::post('/portfolios/{portfolio}/toggle', [PortfolioController::class, 'toggle'])->name('portfolios.toggle'); // 停止／開始
    Route::get('/portfolios/{portfolio}/report', [PortfolioController::class, 'report'])->name('portfolios.report'); // 判断の日の CSV（zip）
    Route::get('/portfolios/{portfolio}', [TradingController::class, 'show'])->name('show');                 // 運用の詳細
    Route::get('/portfolios/{portfolio}/ledger', [TradingController::class, 'ledger'])->name('ledger');      // 帳簿
    Route::post('/manual-fill', [TradingController::class, 'manualFill'])->name('manual-fill');             // 手で約定した日を記録
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications');         // お知らせ
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
});

// データ管理（株価データの取得と銘柄セットへの入口。2026-11-13 に最初の画面から /data へ移した）
Route::get('/data', [DashboardController::class, 'index'])->name('dashboard');

// データ取得の操作。画面の JS から呼ぶ（docs/01 §8）
Route::prefix('fetch')->name('fetch.')->controller(DashboardController::class)->group(function () {
    Route::get('/status', 'status')->name('status');    // 進捗のポーリング用。状況を JSON で返す
    Route::post('/start', 'start')->name('start');      // 取得を開始する
    Route::post('/cancel', 'cancel')->name('cancel');   // 中止を要求する
});

// 事前計算（データ管理画面の欄。docs/03 §14）
Route::get('metrics/status', [MetricsController::class, 'status'])->name('metrics.status');   // 進み具合（ポーリング用 JSON）
Route::post('metrics/build', [MetricsController::class, 'build'])->name('metrics.build');     // すべて計算し直す

// 銘柄セット（データ管理画面から入る。docs/01 §10）
Route::delete('stock-sets', [StockSetController::class, 'bulkDestroy'])->name('stock-sets.bulk-destroy');   // 一括削除
Route::post('stock-sets/pick', [StockSetController::class, 'pick'])->name('stock-sets.pick');                // 無作為に選ぶ（JSON）
Route::get('stock-sets/returns', [StockSetController::class, 'returns'])->name('stock-sets.returns');         // 期間中の上昇率（JSON）
Route::resource('stock-sets', StockSetController::class)->except('edit');
// シミュレーション条件の一覧・登録・詳細・編集・削除（7 つの URL をまとめて定義する）
Route::delete('conditions', [SimulationConditionController::class, 'bulkDestroy'])->name('conditions.bulk-destroy'); // 一括削除
Route::resource('conditions', SimulationConditionController::class);

// バックテストの実行・結果（{backtest} は BacktestRun の ID）
Route::prefix('backtests')->name('backtests.')->controller(BacktestController::class)->group(function () {
    Route::get('/', 'index')->name('index');                                  // 結果一覧
    Route::get('/create', 'create')->name('create');                          // 実行画面
    Route::post('/', 'store')->name('store');                                 // 実行する
    Route::delete('/', 'bulkDestroy')->name('bulk-destroy');                  // 一括削除
    Route::get('/{backtest}', 'show')->name('show');                          // 結果詳細
    Route::get('/{backtest}/status', 'status')->name('status');               // 実行状況（ポーリング用 JSON）
    Route::post('/{backtest}/cancel', 'cancel')->name('cancel');              // 中止する
    Route::post('/{backtest}/favorite', 'favorite')->name('favorite');        // お気に入りを切り替える
    Route::get('/{backtest}/stocks/{code}', 'stock')->name('stock');          // 個別銘柄チャート
    Route::get('/{backtest}/days/{date}', 'day')->name('day');                // 日ごとの様子（HTML の断片。?all=1 で全件）
    Route::post('/{backtest}/export', 'exportStart')->name('export.start');   // CSV 出力を始める
    Route::get('/{backtest}/export', 'exportStatus')->name('export.status');  // CSV 出力の進み具合（ポーリング用 JSON）
    Route::get('/{backtest}/export/download', 'exportDownload')->name('export.download'); // CSV をダウンロード
});

// ルール生成（docs/05）
