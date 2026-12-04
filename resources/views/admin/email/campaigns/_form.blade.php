{{--
    Shared by create.blade.php and edit.blade.php so both stay in sync.
    4-step wizard (Details -> Design -> Recipients -> Review) reusing the
    same .wizard-step show/hide mechanism as
    admin/ads/google/campaigns/create.blade.php, with the numbered-circle
    .dash-stepper header (shared partial) made clickable/navigable for
    this flow specifically. The Campaign Summary/Preview panel on the
    right is persistent across all 4 steps (not just Details), updating
    live as the seller fills the form in.
--}}
@php
    $templatesJson = $templates->mapWithKeys(fn ($t) => [$t->id => ['subject' => $t->subject, 'body' => $t->body]]);
    $sendersJson = $senders->mapWithKeys(fn ($s) => [$s->id => ['from_name' => $s->from_name, 'from_email' => $s->from_email]]);
    $listsJson = $lists->mapWithKeys(fn ($l) => [$l->id => $l->subscribers_count]);
    $currentAudienceType = old('audience_type', $campaign->audience_type ?? 'list');
    $currentAudienceId = old('audience_id', $campaign->audience_id ?? $campaign->email_list_id ?? null);
    $currentCampaignType = old('campaign_type', $campaign->campaign_type ?? 'one_time');
    $isExisting = isset($campaign) && $campaign?->exists;
@endphp

@if ($senders->isEmpty())
    <div class="alert alert-warning">
        {{ __('email_marketing.campaigns.form.no_sender') }} <a href="{{ route('admin.email.setup.index') }}">{{ __('email_marketing.campaigns.form.no_sender_link') }}</a> {{ __('email_marketing.campaigns.form.no_sender_after') }}
    </div>
@endif

<div class="dash-card mb-3">
    <div class="dash-stepper">
        @foreach (__('email_marketing.campaigns.form.steps') as $i => ['title' => $title, 'desc' => $desc])
            <div class="dash-stepper-item wizard-pill {{ $i === 0 ? 'is-current' : '' }}" data-step="{{ $i + 1 }}" style="cursor:pointer;">
                <div class="dash-stepper-circle">{{ $i + 1 }}</div>
                <div class="dash-stepper-text">
                    <span class="dash-stepper-title">{{ $title }}</span>
                    <span class="dash-stepper-desc">{{ $desc }}</span>
                </div>
                <span class="dash-stepper-line"></span>
            </div>
        @endforeach
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-8">
        <div class="dash-card">

            {{-- STEP 1: DETAILS --}}
            <div class="wizard-step active" data-step="1">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">{{ __('email_marketing.campaigns.form.name') }}</label>
                        <div class="position-relative">
                            <input type="text" name="name" id="campaignName" class="form-control" maxlength="255" value="{{ old('name', $campaign->name ?? '') }}" required>
                            <span class="char-counter" id="nameCounter">0/255</span>
                        </div>
                        @error('name')<p class="text-danger small">{{ $message }}</p>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">{{ __('email_marketing.campaigns.form.sender') }}</label>
                        <select name="sender_identity_id" id="senderSelect" class="form-control" required>
                            <option value="">{{ __('email_marketing.campaigns.form.select_sender') }}</option>
                            @foreach ($senders as $sender)
                                <option value="{{ $sender->id }}" @selected(old('sender_identity_id', $campaign->sender_identity_id ?? null) == $sender->id)>{{ $sender->from_name }} &lt;{{ $sender->from_email }}&gt;</option>
                            @endforeach
                        </select>
                        <input type="hidden" name="from_name" id="fromName" value="{{ old('from_name', $campaign->from_name ?? '') }}">
                        <input type="hidden" name="from_email" id="fromEmail" value="{{ old('from_email', $campaign->from_email ?? '') }}">
                        @error('sender_identity_id')<p class="text-danger small">{{ $message }}</p>@enderror
                    </div>
                    <div class="col-12">
                        <label class="form-label">{{ __('email_marketing.common.subject_required') }}</label>
                        <div class="position-relative">
                            <input type="text" name="subject" id="campaignSubject" class="form-control" maxlength="255" value="{{ old('subject', $campaign->subject ?? '') }}" required>
                            <span class="char-counter" id="subjectCounter">0/255</span>
                        </div>
                        @error('subject')<p class="text-danger small">{{ $message }}</p>@enderror
                    </div>
                    <div class="col-12">
                        <label class="form-label">{{ __('email_marketing.campaigns.form.preheader') }}</label>
                        <div class="position-relative">
                            <input type="text" name="preheader" id="campaignPreheader" class="form-control" value="{{ old('preheader', $campaign->preheader ?? '') }}" maxlength="255" placeholder="{{ __('email_marketing.campaigns.form.preheader_placeholder') }}">
                            <span class="char-counter" id="preheaderCounter">0/255</span>
                        </div>
                        @error('preheader')<p class="text-danger small">{{ $message }}</p>@enderror
                    </div>

                    <div class="col-12">
                        <div class="dash-card" style="background:var(--dash-card-hover);box-shadow:none;">
                            <div class="d-flex align-items-start gap-2">
                                <i class="bx bx-info-circle" style="color:var(--dash-primary);font-size:1.1rem;"></i>
                                <div>
                                    <strong style="font-size:.8125rem;color:var(--dash-heading);">{{ __('email_marketing.campaigns.form.tags_title') }}</strong>
                                    <p class="dash-subtitle small mb-2">{{ __('email_marketing.campaigns.form.tags_text') }}</p>
                                    <div class="d-flex gap-2 flex-wrap" dir="ltr" v-pre>
                                        <span class="tag-chip">@{{first_name}}</span>
                                        <span class="tag-chip">@{{last_name}}</span>
                                        <span class="tag-chip">@{{email}}</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-12">
                        <label class="form-label">{{ __('email_marketing.campaigns.form.unsub_group') }}</label>
                        @if ($suppressionGroupsError)
                            <div class="alert alert-warning small mb-2">{{ $suppressionGroupsError }}</div>
                        @endif
                        <div class="d-flex gap-2">
                            <select name="suppression_group_id" id="suppressionGroupSelect" class="form-control" @if(count($suppressionGroups) === 0) disabled @endif>
                                <option value="">{{ __('email_marketing.campaigns.form.select_group') }}</option>
                                @foreach ($suppressionGroups as $group)
                                    <option value="{{ $group['id'] }}" @selected(old('suppression_group_id', $campaign->suppression_group_id ?? null) == $group['id'])>{{ $group['name'] }}</option>
                                @endforeach
                            </select>
                            <button type="button" class="dash-btn dash-btn-ghost text-nowrap" data-bs-toggle="modal" data-bs-target="#suppressionGroupModal"><i class="bx bx-plus"></i> {{ __('email_marketing.campaigns.form.new_group') }}</button>
                        </div>
                        <p class="dash-subtitle small mt-1 mb-0">{{ __('email_marketing.campaigns.form.unsub_help') }}</p>
                        @error('suppression_group_id')<p class="text-danger small">{{ $message }}</p>@enderror
                    </div>

                    <div class="col-12">
                        <label class="form-label">{{ __('email_marketing.campaigns.form.campaign_type') }}</label>
                        <div class="row g-2">
                            <div class="col-6 col-md-3">
                                <label class="campaign-type-card" data-type="one_time">
                                    <input type="radio" name="campaign_type" value="one_time" @checked($currentCampaignType === 'one_time')>
                                    <div class="campaign-type-card-icon"><i class="bx bx-paper-plane"></i></div>
                                    <div class="campaign-type-card-title">{{ __('email_marketing.campaigns.form.types.one_time.title') }}</div>
                                    <div class="campaign-type-card-desc">{{ __('email_marketing.campaigns.form.types.one_time.desc') }}</div>
                                </label>
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="campaign-type-card is-disabled">
                                    <input type="radio" disabled>
                                    <div class="campaign-type-card-icon"><i class="bx bx-refresh"></i></div>
                                    <div class="campaign-type-card-title">{{ __('email_marketing.campaigns.form.types.automated.title') }}</div>
                                    <div class="campaign-type-card-desc">{{ __('email_marketing.campaigns.form.types.automated.desc') }}</div>
                                    <span class="dash-badge dash-badge-muted mt-2 d-inline-block">{{ __('email_marketing.campaigns.form.coming_soon') }}</span>
                                </label>
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="campaign-type-card" data-type="newsletter">
                                    <input type="radio" name="campaign_type" value="newsletter" @checked($currentCampaignType === 'newsletter')>
                                    <div class="campaign-type-card-icon"><i class="bx bx-news"></i></div>
                                    <div class="campaign-type-card-title">{{ __('email_marketing.campaigns.form.types.newsletter.title') }}</div>
                                    <div class="campaign-type-card-desc">{{ __('email_marketing.campaigns.form.types.newsletter.desc') }}</div>
                                </label>
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="campaign-type-card is-disabled">
                                    <input type="radio" disabled>
                                    <div class="campaign-type-card-icon"><i class="bx bx-droplet"></i></div>
                                    <div class="campaign-type-card-title">{{ __('email_marketing.campaigns.form.types.drip.title') }}</div>
                                    <div class="campaign-type-card-desc">{{ __('email_marketing.campaigns.form.types.drip.desc') }}</div>
                                    <span class="dash-badge dash-badge-muted mt-2 d-inline-block">{{ __('email_marketing.campaigns.form.coming_soon') }}</span>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- STEP 2: DESIGN --}}
            <div class="wizard-step" data-step="2">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">{{ __('email_marketing.campaigns.form.start_template') }}</label>
                        <select id="templateSelect" class="form-select">
                            <option value="">{{ __('email_marketing.campaigns.form.blank') }}</option>
                            @foreach ($templates as $template)
                                <option value="{{ $template->id }}" @selected(old('email_template_id', $preselectedTemplateId ?? null) == $template->id)>{{ $template->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <input type="hidden" name="email_template_id" id="emailTemplateId" value="{{ old('email_template_id', $campaign->email_template_id ?? '') }}">
                        <label class="form-label">{{ __('email_marketing.campaigns.form.body') }}</label>
                        <textarea name="body" id="campaignBody" class="form-control" rows="14" dir="ltr" required v-pre>{{ old('body', $campaign->body ?? '') }}</textarea>
                        @error('body')<p class="text-danger small">{{ $message }}</p>@enderror
                    </div>
                </div>
            </div>

            {{-- STEP 3: RECIPIENTS --}}
            <div class="wizard-step" data-step="3">
                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label">{{ __('email_marketing.campaigns.form.audience') }}</label>
                        <select name="audience_type" id="audienceType" class="form-select" required>
                            <option value="list" @selected($currentAudienceType === 'list')>{{ __('email_marketing.audience_types.list') }}</option>
                            <option value="segment" @selected($currentAudienceType === 'segment')>{{ __('email_marketing.audience_types.segment') }}</option>
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label">&nbsp;</label>
                        <select name="audience_id" id="audienceListSelect" class="form-select" @if($currentAudienceType !== 'list') style="display:none" @endif>
                            <option value="">{{ __('email_marketing.campaigns.form.select_list') }}</option>
                            @foreach ($lists as $list)
                                <option value="{{ $list->id }}" @selected($currentAudienceType === 'list' && $currentAudienceId == $list->id)>{{ $list->name }} ({{ $list->subscribers_count }})</option>
                            @endforeach
                        </select>
                        <select id="audienceSegmentSelect" class="form-select" @if($currentAudienceType !== 'segment') style="display:none" @endif>
                            <option value="">{{ __('email_marketing.campaigns.form.select_segment') }}</option>
                            @foreach ($segments as $segment)
                                <option value="{{ $segment->id }}" @selected($currentAudienceType === 'segment' && $currentAudienceId == $segment->id)>{{ $segment->name }}</option>
                            @endforeach
                        </select>
                        @error('audience_id')<p class="text-danger small">{{ $message }}</p>@enderror
                    </div>
                    <div class="col-md-4">
                        <div class="dash-card" style="background:var(--dash-card-hover);box-shadow:none;margin-top:1.6rem;">
                            <div class="dash-stat-label">{{ __('email_marketing.campaigns.form.estimated_recipients') }}</div>
                            <div class="dash-stat-value" id="recipientEstimateValue">—</div>
                            <div class="dash-stat-foot" id="recipientEstimateNote"></div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- STEP 4: REVIEW --}}
            <div class="wizard-step" data-step="4">
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <div class="review-row"><span>{{ __('email_marketing.campaigns.form.campaign_name') }}</span><span id="reviewName">—</span></div>
                        <div class="review-row"><span>{{ __('email_marketing.common.subject') }}</span><span id="reviewSubject">—</span></div>
                        <div class="review-row"><span>{{ __('email_marketing.common.sender') }}</span><span id="reviewSender">—</span></div>
                        <div class="review-row"><span>{{ __('email_marketing.common.audience') }}</span><span id="reviewAudience">—</span></div>
                        <div class="review-row"><span>{{ __('email_marketing.campaigns.form.unsub_group_label') }}</span><span id="reviewSuppressionGroup">—</span></div>
                    </div>
                    <div class="col-md-6">
                        @if ($isExisting)
                            <h6 style="color:var(--dash-heading);">{{ __('email_marketing.campaigns.form.preflight') }}</h6>
                            <div id="preflightChecks" class="dash-subtitle small">{{ __('email_marketing.campaigns.form.checking') }}</div>
                        @else
                            <div class="alert alert-info small mb-0">{{ __('email_marketing.campaigns.form.preflight_new') }}</div>
                        @endif
                    </div>
                </div>

                <div class="dash-card mb-3" style="background:var(--dash-card-hover);box-shadow:none;">
                    <label class="form-label">{{ __('email_marketing.campaigns.form.schedule_label') }}</label>
                    <input type="datetime-local" name="scheduled_at" id="scheduledAt" class="form-control" style="max-width:280px" value="{{ old('scheduled_at', isset($campaign) && $campaign->scheduled_at ? $campaign->scheduled_at->format('Y-m-d\TH:i') : '') }}">
                    @error('scheduled_at')<p class="text-danger small">{{ $message }}</p>@enderror
                    <p class="dash-subtitle small mt-2 mb-0">{{ __('email_marketing.campaigns.form.schedule_help') }}</p>
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <button type="submit" name="action" value="save_draft" class="dash-btn dash-btn-ghost">{{ __('email_marketing.campaigns.form.save_draft') }}</button>
                    <button type="submit" name="action" value="schedule" class="dash-btn dash-btn-ghost" onclick="return requireScheduleTime();">{{ __('email_marketing.campaigns.form.schedule') }}</button>
                    <button type="submit" name="action" value="send_now" class="dash-btn dash-btn-primary" data-confirm="{{ __('email_marketing.campaigns.form.confirm_send_all') }}">{{ __('email_marketing.campaigns.send_now') }}</button>
                </div>
            </div>

            <div class="wizard-nav">
                <button type="button" class="dash-btn dash-btn-ghost" id="prevStep" style="display:none">{{ __('email_marketing.campaigns.form.previous') }}</button>
                <button type="button" class="dash-btn dash-btn-primary ms-auto" id="nextStep">{{ __('email_marketing.campaigns.form.next') }}</button>
            </div>

        </div>
    </div>

    <div class="col-lg-4">
        <div class="dash-card mb-3">
            <h6 class="mb-3" style="color:var(--dash-heading);"><i class="bx bx-clipboard"></i> {{ __('email_marketing.campaigns.form.summary') }}</h6>
            <div class="review-row"><span>{{ __('email_marketing.campaigns.form.campaign_type') }}</span><span id="summaryType">{{ __('email_marketing.campaign_types.one_time') }}</span></div>
            <div class="review-row"><span>{{ __('email_marketing.common.sender') }}</span><span id="summarySender">—</span></div>
            <div class="review-row"><span>{{ __('email_marketing.common.subject') }}</span><span id="summarySubject">—</span></div>
            <div class="review-row"><span>{{ __('email_marketing.common.recipients') }}</span><span id="summaryRecipients">{{ __('email_marketing.campaigns.form.all_subscribers', ['count' => number_format($totalSubscribers ?? 0)]) }}</span></div>
        </div>

        <div class="dash-card">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="mb-0" style="color:var(--dash-heading);"><i class="bx bx-show"></i> {{ __('email_marketing.common.preview') }}</h6>
                <div class="device-toggle">
                    <button type="button" class="device-btn active" data-width="100%" title="{{ __('email_marketing.common.desktop') }}"><i class="bx bx-desktop"></i></button>
                    <button type="button" class="device-btn" data-width="375px" title="{{ __('email_marketing.common.mobile') }}"><i class="bx bx-mobile"></i></button>
                </div>
            </div>
            <div class="browser-chrome">
                <div class="browser-dots"><span></span><span></span><span></span></div>
            </div>
            <iframe id="campaignPreview" class="template-preview-frame" style="height:360px;"></iframe>
        </div>
    </div>
</div>

<div class="modal fade" id="suppressionGroupModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">{{ __('email_marketing.campaigns.form.group_modal_title') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="dash-subtitle small">{{ __('email_marketing.campaigns.form.group_modal_text') }}</p>
                <div class="mb-3">
                    <label class="form-label small">{{ __('email_marketing.common.name_required') }}</label>
                    <input type="text" id="newGroupName" class="form-control" placeholder="{{ __('email_marketing.campaigns.form.group_placeholder') }}">
                </div>
                <div class="mb-2">
                    <label class="form-label small">{{ __('email_marketing.common.description') }}</label>
                    <textarea id="newGroupDescription" class="form-control" rows="2"></textarea>
                </div>
                <div id="newGroupError" class="text-danger small" style="display:none;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">{{ __('email_marketing.common.cancel') }}</button>
                <button type="button" class="btn btn-primary" id="createGroupBtn">{{ __('email_marketing.campaigns.form.create_group') }}</button>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
    window.addEventListener('load', function () {
        const templates = @json($templatesJson);
        const senders = @json($sendersJson);
        const listCounts = @json($listsJson);
        const templateSelect = document.getElementById('templateSelect');
        const templateIdInput = document.getElementById('emailTemplateId');
        const nameInput = document.getElementById('campaignName');
        const subject = document.getElementById('campaignSubject');
        const preheader = document.getElementById('campaignPreheader');
        const body = document.getElementById('campaignBody');
        const preview = document.getElementById('campaignPreview');
        const audienceType = document.getElementById('audienceType');
        const audienceListSelect = document.getElementById('audienceListSelect');
        const audienceSegmentSelect = document.getElementById('audienceSegmentSelect');
        const senderSelect = document.getElementById('senderSelect');
        const fromName = document.getElementById('fromName');
        const fromEmail = document.getElementById('fromEmail');
        const recipientEstimateValue = document.getElementById('recipientEstimateValue');
        const recipientEstimateNote = document.getElementById('recipientEstimateNote');

        function updateCounter(input, counter) {
            counter.textContent = input.value.length + '/' + input.maxLength;
        }
        [[nameInput, 'nameCounter'], [subject, 'subjectCounter'], [preheader, 'preheaderCounter']].forEach(function ([input, counterId]) {
            const counter = document.getElementById(counterId);
            updateCounter(input, counter);
            input.addEventListener('input', function () { updateCounter(input, counter); updateSummary(); });
        });

        templateSelect.addEventListener('change', function () {
            const template = templates[this.value];
            templateIdInput.value = this.value || '';

            if (template) {
                subject.value = template.subject;
                body.value = template.body;
                updateCounter(subject, document.getElementById('subjectCounter'));
                renderPreview();
                updateSummary();
            }
        });

        function renderPreview() {
            preview.srcdoc = body.value;
        }

        body.addEventListener('input', renderPreview);
        renderPreview();

        function toggleAudienceInputs() {
            const isList = audienceType.value === 'list';
            audienceListSelect.style.display = isList ? '' : 'none';
            audienceSegmentSelect.style.display = isList ? 'none' : '';
            audienceListSelect.name = isList ? 'audience_id' : '';
            audienceSegmentSelect.name = isList ? '' : 'audience_id';
            updateRecipientEstimate();
        }

        function updateRecipientEstimate() {
            if (audienceType.value === 'list') {
                const count = listCounts[audienceListSelect.value];
                recipientEstimateValue.textContent = count !== undefined ? count : '—';
                recipientEstimateNote.textContent = count !== undefined ? @js(__('email_marketing.campaigns.form.estimate_list')) : @js(__('email_marketing.campaigns.form.estimate_pick_list'));
            } else {
                recipientEstimateValue.textContent = '—';
                recipientEstimateNote.textContent = @js(__('email_marketing.campaigns.form.estimate_segment'));
            }
            updateSummary();
        }

        audienceType.addEventListener('change', toggleAudienceInputs);
        audienceListSelect.addEventListener('change', updateRecipientEstimate);
        audienceSegmentSelect.addEventListener('change', updateSummary);
        toggleAudienceInputs();

        senderSelect.addEventListener('change', function () {
            const sender = senders[this.value];
            if (sender) {
                fromName.value = sender.from_name;
                fromEmail.value = sender.from_email;
            }
            updateSummary();
        });
        if (senderSelect.value) {
            senderSelect.dispatchEvent(new Event('change'));
        }
        // "Use Template" from the templates gallery lands here with a
        // preselected value already set server-side (old()/$preselectedTemplateId
        // rendered into the <option selected> above) - firing 'change' once
        // on load applies that template's real subject/body the same way
        // picking it manually would, instead of leaving the fields blank
        // until the seller re-picks it themselves.
        if (templateSelect.value) {
            templateSelect.dispatchEvent(new Event('change'));
        }

        window.requireScheduleTime = function () {
            if (!document.getElementById('scheduledAt').value) {
                AppDialog.warning(@js(__('email_marketing.campaigns.form.schedule_required')));
                return false;
            }
            return true;
        };

        // ------------------------------------------------------------
        // CAMPAIGN TYPE - plain radio inputs styled as cards; disabled
        // cards (Automated/Drip) have no name/value and are never
        // selectable or submitted - see the campaign_type migration's
        // docblock for why those two aren't real options yet.
        // ------------------------------------------------------------
        const campaignTypeCards = document.querySelectorAll('.campaign-type-card:not(.is-disabled)');
        function syncCampaignTypeCards() {
            campaignTypeCards.forEach(function (card) {
                card.classList.toggle('is-selected', card.querySelector('input').checked);
            });
        }
        campaignTypeCards.forEach(function (card) {
            card.querySelector('input').addEventListener('change', function () {
                syncCampaignTypeCards();
                updateSummary();
            });
        });
        syncCampaignTypeCards();

        // ------------------------------------------------------------
        // UNSUBSCRIBE GROUP - "Create New Group" posts to a real
        // endpoint that creates an actual SendGrid ASM group on this
        // seller's own subaccount, then adds it to the select and picks
        // it, rather than sending the seller off to SendGrid's own
        // dashboard with no way back into the wizard's progress.
        // ------------------------------------------------------------
        const suppressionGroupModalEl = document.getElementById('suppressionGroupModal');
        const suppressionGroupModal = new bootstrap.Modal(suppressionGroupModalEl);
        const suppressionGroupSelect = document.getElementById('suppressionGroupSelect');
        const newGroupName = document.getElementById('newGroupName');
        const newGroupDescription = document.getElementById('newGroupDescription');
        const newGroupError = document.getElementById('newGroupError');

        document.getElementById('createGroupBtn').addEventListener('click', function () {
            const name = newGroupName.value.trim();
            if (!name) {
                newGroupError.textContent = @js(__('email_marketing.campaigns.form.group_name_required'));
                newGroupError.style.display = 'block';
                return;
            }

            fetch('{{ route('admin.email.campaigns.suppressionGroups.store') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ name: name, description: newGroupDescription.value.trim() }),
            })
                .then(r => r.json())
                .then(function (res) {
                    if (res.success) {
                        suppressionGroupSelect.disabled = false;
                        const option = document.createElement('option');
                        option.value = res.group.id;
                        option.textContent = res.group.name;
                        option.selected = true;
                        suppressionGroupSelect.appendChild(option);
                        updateSummary();
                        suppressionGroupModal.hide();
                        newGroupName.value = '';
                        newGroupDescription.value = '';
                        newGroupError.style.display = 'none';
                    } else {
                        newGroupError.textContent = res.message || @js(__('email_marketing.campaigns.form.group_failed'));
                        newGroupError.style.display = 'block';
                    }
                })
                .catch(function () {
                    newGroupError.textContent = @js(__('email_marketing.campaigns.form.group_retry'));
                    newGroupError.style.display = 'block';
                });
        });

        // ------------------------------------------------------------
        // CAMPAIGN SUMMARY - real-time reflection of the form's current
        // state, persistent across all 4 steps (not just Details).
        // ------------------------------------------------------------
        function updateSummary() {
            const checkedType = document.querySelector('input[name="campaign_type"]:checked');
            document.getElementById('summaryType').textContent = checkedType
                ? (checkedType.closest('.campaign-type-card').querySelector('.campaign-type-card-title').textContent)
                : @js(__('email_marketing.campaign_types.one_time'));
            document.getElementById('summarySender').textContent = senderSelect.options[senderSelect.selectedIndex]?.text || '—';
            document.getElementById('summarySubject').textContent = subject.value || '—';
        }
        updateSummary();

        // ------------------------------------------------------------
        // PREVIEW DEVICE TOGGLE
        // ------------------------------------------------------------
        document.querySelectorAll('.device-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                document.querySelectorAll('.device-btn').forEach(function (b) { b.classList.remove('active'); });
                btn.classList.add('active');
                preview.style.width = btn.dataset.width;
                preview.style.margin = btn.dataset.width === '100%' ? '0' : '0 auto';
            });
        });

        // ------------------------------------------------------------
        // WIZARD STEP NAVIGATION - same show/hide-by-data-step mechanism
        // as admin/ads/google/campaigns/create.blade.php's own wizard.
        // ------------------------------------------------------------
        const wizardSteps = document.querySelectorAll('.wizard-step');
        const stepPills = document.querySelectorAll('.wizard-pill');
        const totalSteps = wizardSteps.length;
        let currentStep = 1;

        function showStep(step) {
            if (step < 1 || step > totalSteps) return;

            currentStep = step;

            wizardSteps.forEach(section => {
                section.classList.toggle('active', parseInt(section.dataset.step) === step);
            });

            stepPills.forEach(pill => {
                const pillStep = parseInt(pill.dataset.step);
                pill.classList.toggle('is-current', pillStep === step);
                pill.classList.toggle('is-done', pillStep < step);
            });

            document.getElementById('prevStep').style.display = step === 1 ? 'none' : 'inline-flex';
            document.getElementById('nextStep').style.display = step === totalSteps ? 'none' : 'inline-flex';

            if (step === totalSteps) {
                populateReviewSummary();
                runPreflight();
            }
        }

        function stepIsValid(stepNumber) {
            const stepEl = document.querySelector(`.wizard-step[data-step="${stepNumber}"]`);
            const fields = stepEl.querySelectorAll('input, select, textarea');

            for (const field of fields) {
                if (field.closest('[style*="display: none"]')) continue;
                if (!field.checkValidity()) {
                    showStep(stepNumber);
                    field.reportValidity();
                    return false;
                }
            }

            return true;
        }

        document.getElementById('nextStep').addEventListener('click', function () {
            if (!stepIsValid(currentStep)) return;
            showStep(currentStep + 1);
        });

        document.getElementById('prevStep').addEventListener('click', function () {
            showStep(currentStep - 1);
        });

        stepPills.forEach(pill => {
            pill.addEventListener('click', function () {
                const target = parseInt(this.dataset.step);

                if (target > currentStep) {
                    for (let s = currentStep; s < target; s++) {
                        if (!stepIsValid(s)) return;
                    }
                }

                showStep(target);
            });
        });

        function populateReviewSummary() {
            document.getElementById('reviewName').textContent = nameInput.value || '—';
            document.getElementById('reviewSubject').textContent = subject.value || '—';
            document.getElementById('reviewSender').textContent = senderSelect.options[senderSelect.selectedIndex]?.text || '—';
            document.getElementById('reviewAudience').textContent = audienceType.value === 'list'
                ? (audienceListSelect.options[audienceListSelect.selectedIndex]?.text || '—')
                : (audienceSegmentSelect.options[audienceSegmentSelect.selectedIndex]?.text || '—');
            document.getElementById('reviewSuppressionGroup').textContent = suppressionGroupSelect.options[suppressionGroupSelect.selectedIndex]?.text || '—';
        }

        // Real pre-flight check against actual infrastructure state -
        // only callable once a campaign row exists (the endpoint is
        // route-model-bound to a real EmailCampaign id), so a brand new,
        // unsaved campaign shows the informational note instead of
        // fabricating a checklist for a record that doesn't exist yet.
        function runPreflight() {
            const box = document.getElementById('preflightChecks');
            if (!box) return;

            fetch('{{ $isExisting ? route('admin.email.campaigns.preflight', $campaign) : '' }}', {
                headers: { 'Accept': 'application/json' },
            })
                .then(r => r.json())
                .then(data => {
                    box.innerHTML = data.checks.map(c => `
                        <div class="preflight-check ${c.pass ? 'is-pass' : 'is-fail'}">
                            <i class="bx ${c.pass ? 'bx-check-circle' : 'bx-x-circle'}"></i> ${c.label}
                        </div>
                    `).join('');

                    document.querySelectorAll('button[name="action"][value="send_now"], button[name="action"][value="schedule"]').forEach(btn => {
                        btn.disabled = !data.ready;
                        btn.title = data.ready ? '' : @js(__('email_marketing.campaigns.form.preflight_blocked'));
                    });
                })
                .catch(() => {
                    box.innerHTML = '<span class="text-danger">' + @js(__('email_marketing.campaigns.form.preflight_failed')) + '</span>';
                });
        }
    });
</script>
@endpush
