@php($tones = ['active' => 'on', 'completed' => 'custom', 'sent' => 'on', 'paused' => 'draft', 'pending' => 'draft', 'resolving' => 'draft', 'sending' => 'draft', 'queued' => 'draft', 'draft' => 'default', 'archived' => 'default', 'skipped' => 'default', 'failed' => 'off', 'missed' => 'off'])
<span class="pe-badge {{ $tones[$status] ?? 'default' }}">{{ __('engagement.statuses.'.$status) }}</span>
