@extends('layouts.app')

@section('title', __('pinterest_builder.page_title'))

{{-- Pinterest campaign builder - resources/js/components/ads/pinterest/PinterestCampaignBuilder.vue,
     backed by App\Http\Controllers\Admin\PinterestAdBuilderController. --}}

@section('content')
    @include('admin.ads.partials.account-switcher', ['platform' => 'pinterest'])

    @if ($account)
        @php
            $builderUrls = [
                'bootstrap' => route('admin.ads.pinterest.builder.bootstrap'),
                'campaigns' => route('admin.ads.pinterest.builder.campaigns'),
                'boards' => route('admin.ads.pinterest.builder.boards'),
                'pins' => route('admin.ads.pinterest.builder.pins'),
                'audiences' => route('admin.ads.pinterest.builder.audiences'),
                'countries' => route('admin.ads.pinterest.builder.countries'),
                'options' => route('admin.ads.pinterest.builder.options', ['type' => 'TYPE']),
                'submit' => route('admin.ads.pinterest.builder.submit'),
                'campaignsList' => route('admin.ads.campaigns.index', ['platform' => 'pinterest']),
                'connections' => \App\Support\Connections\HubLink::for('pinterest') ?? route('admin.connections.index'),
            ];
            $galleryUrls = ['index' => route('admin.media-gallery.index'), 'store' => route('admin.media-gallery.store'), 'file' => route('admin.media-gallery.file', ['mediaAsset' => 'MEDIA_ID'])];
            // The shared pickers (SearchPicker, MediaPicker) read their strings from ads_builder.picker.
            $messages = array_merge(__('pinterest_builder'), ['picker' => __('ads_builder.picker')]);
        @endphp
        <pinterest-campaign-builder
            :urls='@json($builderUrls)'
            :gallery-urls='@json($galleryUrls)'
            :account-id="{{ (int) $account->id }}"
            :messages='@json($messages)'
            :media-messages='@json(__('media_gallery'))'
            locale="{{ app()->getLocale() }}"
        ></pinterest-campaign-builder>
    @else
        <div class="card"><div class="card-body text-center py-5">
            <h5>{{ __('pinterest_builder.no_account_title') }}</h5>
            <p class="text-muted">{{ __('pinterest_builder.no_account_text') }}</p>
            <a href="{{ \App\Support\Connections\HubLink::for('pinterest') ?? route('admin.connections.index') }}" class="btn btn-primary">{{ __('pinterest_builder.boot.go_connections') }}</a>
        </div></div>
    @endif
@endsection
