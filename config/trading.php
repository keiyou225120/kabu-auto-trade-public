<?php

// V2 自動運用の毎日の流れ（docs/06 §8）。時刻は仮。J-Quants 有料版の更新時刻に合わせてフェーズ 5 で決める
return [
    // 夕方：取得 → 事前計算 → ルール生成 → 判定 → 送信 を、この間 5 分ごとに 1 段ずつ進める。終わりまでに判定できなければ、その日は判定しない
    'evening_start' => env('TRADING_EVENING_START', '18:00'),
    'evening_end' => env('TRADING_EVENING_END', '23:00'),
    // 月ごとの CSV の置き場所（プロジェクトのフォルダからの相対か、コンテナの中の絶対パス。2026-11-24）
    'report_dir' => env('TRADING_REPORT_DIR', 'storage/app/reports/monthly'),
    // 取得し直す間隔（分）。その日の日足がまだ配信されていないとき
    'fetch_retry_minutes' => 30,
    // 朝：送れていない予定を 5 分ごとに送る。締め切り（services.kabu.send_deadline）を過ぎたら見送り
    'morning_start' => env('TRADING_MORNING_START', '08:00'),
    'morning_end' => env('TRADING_MORNING_END', '08:55'),
    // 寄付のあと：取り込み・突き合わせ。ログインしていなければ 10 分ごとにやり直す
    'import_start' => env('TRADING_IMPORT_START', '09:30'),
    'import_end' => env('TRADING_IMPORT_END', '10:30'),
    // スケジューラが止まっているとみなす時間（分）
    'scheduler_stale_minutes' => 10,
];
