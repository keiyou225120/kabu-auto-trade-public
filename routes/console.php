<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 終わりの時刻ちょうどの回も動かす（between は終わりの時刻ちょうどを含まないので 1 分足す。2026-11-18）
$until = fn (string $time) => Carbon::parse($time)->addMinute()->format('H:i');

// V2 自動運用の毎日の流れ（docs/06 §8）。`schedule:work` を常駐させて動かす（compose.yaml の scheduler）。
// 休みの日は夕方の処理が J-Quants の取引カレンダーで見分けて判定しない。朝と取り込みは送る予定・送った注文がなければ何もしない
Schedule::command('trading:daily evening')->weekdays()->everyFiveMinutes()
    ->between(config('trading.evening_start'), $until(config('trading.evening_end')))->withoutOverlapping(30);
Schedule::command('trading:daily morning')->weekdays()->everyFiveMinutes()
    ->between(config('trading.morning_start'), $until(config('trading.morning_end')))->withoutOverlapping(10);
Schedule::command('trading:daily import')->weekdays()->everyTenMinutes()
    ->between(config('trading.import_start'), $until(config('trading.import_end')))->withoutOverlapping(10);

// スケジューラが動いているかを画面で見るための印（1 分ごと）
Schedule::call(fn () => Cache::forever('scheduler-last-tick', now()->toDateTimeString()))->everyMinute()->name('scheduler-heartbeat');
