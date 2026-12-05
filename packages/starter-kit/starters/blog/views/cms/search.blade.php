{{--
    The search page, /search?q=… (starter template). Gets $page (Cms::page()), $query, $results (a paginator of
    EntryTranslations), $collection, $title and $locale. Search pages are never indexed. The box lists results as one
    types; the results component shows the count, a filter by collection, excerpts, "Did you mean" and tips.
--}}
@extends('cms.layout', ['seoTitle' => $title])

@section('content')
    <header class="page-header">
        <h1>{{ __('site.search.title') }}</h1>
        <x-sunrice-cms::search-box :value="$query" :label="__('site.search.label')" :placeholder="__('site.search.label')" :button="__('site.search.button')" :autofocus="$query === ''" />
    </header>

    <x-sunrice-cms::search-results :results="$results" :query="$query" />
@endsection
