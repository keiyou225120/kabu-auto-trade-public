<?php

// 入力チェックの日本語メッセージ（このアプリで使うルールのみ）。
// 項目名（:attribute）は各 FormRequest の attributes() で指定する。
return [
    'array' => ':attribute の形式が正しくありません。',
    'boolean' => ':attribute の形式が正しくありません。',
    'date' => ':attribute は日付で入力してください。',
    'date_format' => ':attribute は日付（例：2025-01-31）で入力してください。',
    'distinct' => ':attribute が重複しています。',
    'exists' => '選択した :attribute は存在しません。',
    'in' => '選択した :attribute は正しくありません。',
    'integer' => ':attribute は整数で入力してください。',
    'max' => [
        'array' => ':attribute は :max 件以下にしてください。',
        'numeric' => ':attribute は :max 以下にしてください。',
        'string' => ':attribute は :max 文字以内で入力してください。',
    ],
    'min' => [
        'array' => ':attribute は :min 件以上登録してください。',
        'numeric' => ':attribute は :min 以上にしてください。',
        'string' => ':attribute は :min 文字以上で入力してください。',
    ],
    'regex' => ':attribute の形式が正しくありません。',
    'required' => ':attribute を入力してください。',
    'string' => ':attribute は文字列で入力してください。',
    'unique' => 'この :attribute は既に使われています。',
    'after' => ':attribute は :date より後の日付にしてください。',

    'attributes' => [],
];
