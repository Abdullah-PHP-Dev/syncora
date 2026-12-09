{{-- $kind: statuses | import_statuses | campaign_statuses | delivery_statuses --}}
@php($tones = ['active' => 'on', 'completed' => 'on', 'sent' => 'on', 'previewed' => 'custom', 'scheduled' => 'custom', 'sending' => 'draft', 'processing' => 'draft',
    'analyzing' => 'draft', 'queued' => 'draft', 'paused' => 'draft', 'draft' => 'default', 'cancelled' => 'default', 'skipped' => 'default',
    'unsubscribed' => 'default', 'failed' => 'off', 'bounced' => 'off', 'complained' => 'off'])
<span class="pe-badge {{ $tones[$status] ?? 'default' }}">{{ __('outreach.'.$kind.'.'.$status) }}</span>
