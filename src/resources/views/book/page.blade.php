@extends('_layouts.default')

@section('title', $heading ?? ucfirst($payload['word'] ?? ''))
@section('description', $description ?? __('glossary.description', ['word' => ucfirst($payload['word'] ?? '')]))
@isset($canonical)
@section('canonical', $canonical)
@endisset
@isset($jsonLd)
@section('head')
  <link rel="alternate" type="text/markdown" href="{{ $markdownUrl }}">
  <script type="application/ld+json">@jsonScript($jsonLd)</script>
@endsection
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
@jsonScript($payload)
</script>
@endsection
