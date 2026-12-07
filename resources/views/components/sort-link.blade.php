{{--
    一覧の見出しの並び替えリンク（?sort=列&dir=asc|desc）。結果一覧・条件一覧・売買イベントで共用する。
    同じ列をもう一度押すと昇順・降順が入れ替わる。初めて押した列は降順から。ページは 1 ページ目に戻す。
    使い方：<x-sort-link key="name" label="売買ルール名" /> （fragment="events" で #events に戻る）
--}}
@props(['key', 'label', 'fragment' => null])
@php
    $current = request('sort') === $key;
    $dir = $current && request('dir', 'desc') === 'desc' ? 'asc' : 'desc';
    $mark = $current ? (request('dir', 'desc') === 'desc' ? ' ▼' : ' ▲') : '';
    $url = request()->fullUrlWithQuery(['sort' => $key, 'dir' => $dir, 'page' => null]).($fragment ? '#'.$fragment : '');
@endphp
<a href="{{ $url }}" class="hover:text-slate-900 hover:underline">{{ $label }}{{ $mark }}</a>
