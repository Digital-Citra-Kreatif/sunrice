{{-- Not found, in the site's layout (starter template, published to resources/views/errors/). --}}
@extends('cms.layout', ['seoTitle' => __('site.errors.not_found')])

@section('content')
    <header class="page-header">
        <h1>{{ __('site.errors.not_found') }}</h1>
        <p>{{ __('site.errors.not_found_text') }}</p>
    </header>
    <x-sunrice-cms::search-box id="search-404" value="" :label="__('site.search.label')" :placeholder="__('site.search.label')" :button="__('site.search.button')" />
    <p><a href="{{ url(app()->getLocale() === \Sunrice\Cms\Support\Locales::default() ? '/' : '/'.app()->getLocale()) }}">{{ __('site.errors.home') }}</a></p>
@endsection
