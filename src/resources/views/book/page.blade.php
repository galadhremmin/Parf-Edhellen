@extends('_layouts.default')

@section('title', $heading ?? ucfirst($payload['word'] ?? ''))
@section('description', $description ?? __('glossary.description', ['word' => ucfirst($payload['word'] ?? '')]))
@isset($canonical)
@section('canonical', $canonical)
@endisset
@section('og_type', 'article')

@section('body')
<div id="ed-book-for-bots">
@isset($heading)
<h1 class="visually-hidden">{{ $heading }}</h1>
@endisset
@include('book.'.$payload['group_intl_name'].'.index', $payload)
</div>
<script type="application/json" id="ed-preloaded-book">
{!! json_encode($payload) !!}
</script>
@endsection
