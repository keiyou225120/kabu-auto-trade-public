@extends('layouts.app')

@section('title', '売買ルールの新規登録')
@section('heading', '売買ルールの新規登録')

@section('content')
    @if ($source)
        <div class="mb-6 rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
            売買ルール「{{ $source->name }}」の内容をコピーしています。直したい項目を変えて保存すると、新しい売買ルールとして登録されます（元の条件は変わりません）。
        </div>
    @endif

    @include('conditions._form', [
        'action' => route('conditions.store'),
        'method' => 'POST',
        'cancelUrl' => route('conditions.index'),
    ])
@endsection
