<?php

namespace Database\Seeders;

use App\Http\Requests\SimulationConditionRequest;
use App\Models\SimulationCondition;
use Illuminate\Database\Seeder;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * シミュレーション条件の初期データを投入する（中身は database/seeders/data/ のファイルすべて）。
 *
 * - データファイルは、検証のまとまり（パターン）ごとに 1 つ置く。各ファイルは
 *   ['prefix' => 条件名の接頭辞, 'columns' => 結果 CSV の組み合わせの列, 'conditions' => [['input' => 入力, 'params' => 列の値], ...]] を返す。
 *   columns・params は結果 CSV（backtest:results-csv）が使う
 *
 * - 1 件ずつ、画面から保存するときと同じ入力チェック（SimulationConditionRequest）を通す。
 *   1 件でもエラーがあれば、条件名とエラー内容を出して中断し、何も保存しない。
 * - 条件名が同じ条件があれば上書きし、なければ新しく登録する。ほかの条件には触れない。
 *   過去のバックテスト結果は実行時のスナップショットを持つので、上書きしても変わらない。
 */
class SimulationConditionSeeder extends Seeder
{
    /** @var list<array<string, mixed>>|null テストで差し替えられるようにする（null ならデータファイルを読む） */
    public ?array $conditions = null;

    public function run(): void
    {
        $conditions = $this->conditions ?? array_merge([], ...array_map(
            fn (array $pattern) => array_column($pattern['conditions'], 'input'),
            self::patterns(),
        ));

        // 先に全件をチェックしてから保存する（途中で止まって一部だけ入るのを防ぐ）
        $rows = [];
        foreach ($conditions as $input) {
            $existing = SimulationCondition::where('name', $input['name'] ?? null)->first();
            $rows[] = [$existing, $this->validate($input, $existing)];
        }

        DB::transaction(function () use ($rows) {
            foreach ($rows as [$existing, $attributes]) {
                $existing ? $existing->update($attributes) : SimulationCondition::create($attributes);
            }
        });

        $this->command?->info(count($rows).' 件の条件を投入しました（同じ名前の条件は上書き）');
    }

    /**
     * data/ のパターンのファイルをすべて読む（ファイル名の順）
     *
     * @return list<array{prefix: string, columns: list<string>, conditions: list<array{input: array<string, mixed>, params: list<mixed>}>}>
     */
    public static function patterns(): array
    {
        $files = glob(__DIR__.'/data/*.php') ?: [];
        sort($files);

        return array_map(fn (string $file) => require $file, $files);
    }

    /**
     * 画面と同じ入力チェックを通し、保存する値を返す
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input, ?SimulationCondition $existing): array
    {
        $request = SimulationConditionRequest::create('/conditions', 'POST', $input);
        $request->setContainer(app())->setRedirector(app('redirect'));

        // 「条件名の重複不可」チェックで、上書きする自分自身を除くため、編集画面と同じく条件 ID をルートに持たせる
        $route = (new Route('PUT', 'conditions/{condition}', []))->bind($request);
        $route->setParameter('condition', $existing?->id);
        $request->setRouteResolver(fn () => $route);

        try {
            $request->validateResolved();
        } catch (ValidationException $e) {
            $messages = collect($e->errors())->flatten()->implode(' ／ ');
            throw new RuntimeException("条件「{$input['name']}」に入力エラーがあるため、投入を中止しました：{$messages}");
        }

        return $request->toAttributes();
    }
}
