<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // kabuステーション API（docs/06 §6）。API パスワードは .env の KABU_API_PASSWORD にだけ置き、ログ・画面に出さない
    'kabu' => [
        // 窓口：検証用 18081、本番 18080。Sail（Docker）からは Windows の localhost を host.docker.internal で見る
        'base_url' => env('KABU_API_URL', 'http://host.docker.internal:18081/kabusapi'),
        'api_password' => env('KABU_API_PASSWORD'),
        // 現物の注文の決まり（V2 要件書）：SOR・寄成（前場）・特定口座・当日（引け後は翌営業日）
        'exchange' => 9,
        'front_order_type' => 13,
        'account_type' => 4,
        'expire_day' => 0,
        // 現物買の預り区分：02 保護 / AA 信用代用（公式資料はどちらも可。口座開設時に確かめる）
        'buy_fund_type' => env('KABU_BUY_FUND_TYPE', '02'),
        // 現物買の受渡区分：2 お預り金
        'buy_deliv_type' => 2,
        // 送信の締め切り（この時刻を過ぎたら、その朝は送らず「見送り」）と、夕方に送ってよい時刻（引け後）
        'send_deadline' => '08:50',
        'send_after' => '15:30',
        'timeout_seconds' => 10,
    ],

    // J-Quants API（docs/01）。API キーは .env の JQUANTS_API_KEY にだけ置く
    'jquants' => [
        'api_key' => env('JQUANTS_API_KEY'),
        'base_url' => env('JQUANTS_BASE_URL', 'https://api.jquants.com/v2'),
        // true にすると本物の API の代わりにダミーデータを返すフェイクを使う（API キー未取得時の動作確認用）
        'fake' => (bool) env('JQUANTS_FAKE', false),
        // フェイクの1リクエストあたりの待ち時間（秒）。動きを目で追いたいときに増やす
        'fake_delay_seconds' => (float) env('JQUANTS_FAKE_DELAY', 0.2),
        // リクエスト間隔（秒）。無料プランは 5 回/分なので余裕を見て 13 秒
        'request_interval_seconds' => (float) env('JQUANTS_REQUEST_INTERVAL', 13),
        'timeout_seconds' => 60,
        // 取得可能期間（暫定：無料プランは「直近 12 週間を除く過去約 2 年」。実 API で確認して調整する）
        'history_years' => (int) env('JQUANTS_HISTORY_YEARS', 2),
        'delay_weeks' => (int) env('JQUANTS_DELAY_WEEKS', 12),
        // その日の日足が公開される時刻（有料版。公式はおおむね 16:30、余裕を見て 17:00。2026-11-18 利用者決定）。これより前の取得では今日を対象にしない
        'publish_time' => env('JQUANTS_PUBLISH_TIME', '17:00'),
        // 取引カレンダー API を使うか。無料プランで使えない場合は false（平日を候補にし、0 件の日を休場とみなす）
        'use_calendar' => (bool) env('JQUANTS_USE_CALENDAR', true),
        // 分割日当日の adj_factor をその日自身に掛けるか（実データで確認するまで false）
        'adjust_same_day' => (bool) env('JQUANTS_ADJUST_SAME_DAY', false),
        // 実行中なのにハートビートがこの分数更新されなければ「中断」扱い（暫定：15 分）
        'stale_minutes' => 15,
    ],

];
