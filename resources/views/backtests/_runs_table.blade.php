{{--
    バックテスト結果の一覧表。結果一覧（S6）と条件詳細（S4）で共用する。
    $showCondition で売買ルール名の列を出し分ける。$sortable を true にしたとき（結果一覧）は、見出しを押して並び替えられる。$selectable で一括削除のチェックボックスを出す
--}}
@php
    $sortable = $sortable ?? false;
    $selectable = $selectable ?? false; // 一括削除のチェックボックスを出す（結果一覧）
@endphp

@if ($runs->isEmpty())
    <p class="mt-3 text-sm text-slate-600">まだバックテストの結果はありません。</p>
@else
    <div class="mt-3 overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-slate-200 whitespace-nowrap text-slate-500">
                <tr>
                    @if ($selectable)
                        <th class="px-2 py-2"><span class="sr-only">選択</span></th>
                    @endif
                    <th class="px-2 py-2 font-medium">@if ($sortable)<x-sort-link key="favorite" label="★" />@else<span class="sr-only">お気に入り</span>@endif</th>
                    <th class="px-3 py-2 font-medium">@if ($sortable)<x-sort-link key="created_at" label="実行日時" />@else 実行日時 @endif</th>
                    @if ($showCondition)
                        <th class="px-3 py-2 font-medium">@if ($sortable)<x-sort-link key="condition_name" label="売買ルール名" />@else 売買ルール名 @endif</th>
                    @endif
                    <th class="px-3 py-2 font-medium">@if ($sortable)<x-sort-link key="target" label="対象" />@else 対象 @endif</th>
                    <th class="px-3 py-2 font-medium">@if ($sortable)<x-sort-link key="period" label="期間" />@else 期間 @endif</th>
                    <th class="px-3 py-2 font-medium">@if ($sortable)<x-sort-link key="status" label="状態" />@else 状態 @endif</th>
                    <th class="px-3 py-2 text-right font-medium">@if ($sortable)<x-sort-link key="return_rate" label="利回り" />@else 利回り @endif</th>
                    <th class="px-3 py-2 text-right font-medium" title="利回り ÷ 期間の営業日数 × 20（1 か月あたり。期間の長さが違う結果を比べるため）">@if ($sortable)<x-sort-link key="monthly_return" label="月あたり利回り" />@else 月あたり利回り @endif</th>
                    <th class="px-3 py-2"><span class="sr-only">操作</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @foreach ($runs as $run)
                    <tr class="{{ $run->is_favorite ? 'bg-amber-50/50' : '' }}">
                        @if ($selectable)
                            <td class="px-2 py-2">
                                <input type="checkbox" name="ids[]" value="{{ $run->id }}" form="runs-bulk-form" data-bulk-item
                                       class="rounded border-slate-300" aria-label="{{ $run->condition_name }} を選ぶ" @disabled($run->isActive())>
                            </td>
                        @endif
                        <td class="px-2 py-2">@include('backtests._favorite_button', ['run' => $run])</td>
                        <td class="px-3 py-2 whitespace-nowrap">{{ $run->created_at->format('Y-m-d H:i') }}</td>
                        @if ($showCondition)
                            <td class="px-3 py-2">
                                {{ $run->condition_name }}
                                @if ($run->isConditionDeleted())
                                    <span class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-500">削除済み</span>
                                @endif
                            </td>
                        @endif
                        <td class="px-3 py-2">{{ $run->target_label ?? '—' }}</td>
                        <td class="px-3 py-2 whitespace-nowrap">{{ Format::date($run->start_date) }}〜{{ Format::date($run->end_date) }}</td>
                        <td class="px-3 py-2 whitespace-nowrap">@include('backtests._status_badge', ['status' => $run->status, 'label' => $run->statusLabel()])</td>
                        <td class="px-3 py-2 text-right whitespace-nowrap font-medium {{ Format::pnlClass($run->return_rate) }}">{{ $run->isCompleted() && $run->return_rate !== null ? Format::percent((string) $run->return_rate) : '-' }}</td>
                        <td class="px-3 py-2 text-right whitespace-nowrap {{ Format::pnlClass($run->monthlyReturn()) }}">{{ $run->isCompleted() && $run->monthlyReturn() !== null ? Format::percent($run->monthlyReturn()) : '-' }}</td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            @if ($run->isCompleted())
                                <a href="{{ route('backtests.show', $run) }}" class="rounded-md px-2 py-1 text-slate-700 hover:bg-slate-100">詳細</a>
                            @elseif ($run->isActive())
                                <a href="{{ route('backtests.create', ['run' => $run->id]) }}" class="rounded-md px-2 py-1 text-slate-700 hover:bg-slate-100">進捗</a>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
