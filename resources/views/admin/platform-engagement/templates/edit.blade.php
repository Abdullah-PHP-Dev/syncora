@extends('layouts.app')
@section('title', $template->name.' · '.__('engagement.title'))
@include('admin.platform-engagement._head')

@section('content')
@php
    $labels = [
        'actions' => array_merge(__('platform_emails.actions'), ['reset' => __('engagement.templates.discard_draft')]),
        'editor' => array_merge(__('platform_emails.editor'), [
            'confirm_reset' => __('engagement.templates.confirm_discard'), 'event' => __('engagement.templates.business_data'),
            'variables_hint' => __('engagement.templates.variables_hint'), 'cta_hint' => __('engagement.templates.cta_hint'),
            'group_note' => __('engagement.templates.footer_note'), 'show_if' => __('engagement.templates.show_if'),
            'always' => __('engagement.templates.always'), 'ops' => __('engagement.templates.ops'),
            'formatting' => __('engagement.templates.formatting'),
        ]),
        'blocks' => __('platform_emails.blocks'), 'badges' => __('platform_emails.badges'), 'languages' => __('platform_emails.languages'),
        'log' => __('platform_emails.actions_log'),
    ];
@endphp
<div class="account-page pen-page">
    <div v-pre>@include('admin.platform-engagement._nav', ['title' => $template->name, 'intro' => __('engagement.templates.edit_intro')])
        <form method="POST" action="{{ route('admin.platform-engagement.templates.update', $template) }}" class="pen-inline mb-3">@csrf @method('PUT')
            <input class="form-control" name="name" value="{{ $template->name }}" maxlength="150" required aria-label="{{ __('engagement.templates.name') }}">
            <input class="form-control" name="description" value="{{ $template->description }}" maxlength="255" placeholder="{{ __('engagement.form.description') }}">
            <button class="btn btn-light btn-sm">{{ __('engagement.actions.save') }}</button>
        </form>
    </div>
    <platform-email-editor :config='@json($editor)' :labels='@json($labels)'></platform-email-editor>
</div>
@endsection
