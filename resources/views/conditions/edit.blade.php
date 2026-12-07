@extends('layouts.app')

@section('title', '売買ルールの編集')
@section('heading', '売買ルールの編集')

@section('content')
    @include('conditions._form', [
        'action' => route('conditions.update', $condition),
        'method' => 'PUT',
        'cancelUrl' => route('conditions.show', $condition),
    ])
@endsection
