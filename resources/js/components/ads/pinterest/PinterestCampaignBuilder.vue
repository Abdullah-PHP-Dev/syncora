<template>
  <div class="fb pb" :dir="i18n.dir">

    <!-- ===== Header ===== -->
    <header class="fb-head">
      <div class="fb-head-main">
        <span class="fb-head-icon pb-head-icon"><i class="bx bxl-pinterest"></i></span>
        <div>
          <h4>{{ t('header.title') }}</h4>
          <p>{{ t('header.subtitle') }}</p>
        </div>
      </div>
      <div class="fb-head-actions">
        <span v-if="boot" class="fb-acct" :title="boot.account.id"><i class="bx bx-briefcase-alt-2"></i> {{ boot.account.name }} · {{ currency }}</span>
        <a :href="urls.campaignsList" class="btn btn-sm fb-btn-ghost"><i class="bx bx-list-ul"></i> {{ t('header.campaigns') }}</a>
      </div>
    </header>

    <div v-if="draftOffer" class="fb-banner">
      <i class="bx bx-history"></i>
      <span>{{ t('draft.unfinished', { date: draftOffer.savedAt }) }}</span>
      <button type="button" class="btn btn-primary btn-sm" @click="resumeDraft">{{ t('draft.continue') }}</button>
      <button type="button" class="btn btn-sm fb-btn-ghost" @click="discardDraft">{{ t('draft.fresh') }}</button>
    </div>

    <div v-if="bootError" class="fb-card fb-empty">
      <span class="fb-empty-ic"><i class="bx bx-plug"></i></span>
      <h5>{{ t('boot.error_title') }}</h5>
      <p>{{ bootError }}</p>
      <a :href="urls.connections" class="btn btn-primary btn-sm"><i class="bx bx-link"></i> {{ t('boot.go_connections') }}</a>
    </div>
    <div v-else-if="!boot" class="fb-card fb-loading"><span class="spinner-border"></span> {{ t('boot.loading') }}</div>

    <template v-else>
      <div v-if="!boot.account.can_write" class="fb-alert is-warn"><i class="bx bx-lock-alt"></i> {{ t('boot.read_only') }}</div>

      <!-- ===== Stepper ===== -->
      <nav class="fb-steps" :aria-label="t('steps.aria')">
        <button v-for="(s, i) in steps" :key="s.key" type="button" class="fb-step"
                :class="{ 'is-current': step === i, 'is-done': i < step && !stepErrors[s.key], 'has-error': stepErrors[s.key] }"
                :disabled="i > maxReached" :aria-current="step === i ? 'step' : null" @click="goTo(i)">
          <span class="fb-step-n"><i v-if="stepErrors[s.key]" class="bx bx-error"></i><i v-else-if="i < step" class="bx bx-check"></i><template v-else>{{ i + 1 }}</template></span>
          <span class="fb-step-t"><strong>{{ s.label }}</strong><small>{{ s.summary }}</small></span>
        </button>
      </nav>

      <div class="fb-layout">
        <section class="fb-main">

          <!-- ============ 1. Campaign ============ -->
          <div v-show="current === 'campaign'" class="fb-card">
            <div class="fb-card-h">
              <h5>{{ t('campaign.title') }}</h5>
              <div class="fb-seg" role="tablist">
                <button type="button" role="tab" :class="{ on: campaign.mode === 'new' }" @click="setCampaignMode('new')"><i class="bx bx-plus"></i> {{ t('common.create_new') }}</button>
                <button type="button" role="tab" :class="{ on: campaign.mode === 'existing' }" @click="setCampaignMode('existing')"><i class="bx bx-folder-open"></i> {{ t('common.use_existing') }}</button>
              </div>
            </div>

            <template v-if="campaign.mode === 'existing'">
              <label class="fb-label">{{ t('campaign.choose') }}</label>
              <div class="fb-search"><i class="bx bx-search"></i><input v-model="campaignQuery" type="search" :placeholder="t('campaign.search')" :aria-label="t('campaign.search')"></div>
              <div v-if="lists.loading.campaigns" class="fb-inline-load"><span class="spinner-border spinner-border-sm"></span> {{ t('common.loading') }}</div>
              <p v-else-if="lists.errors.campaigns" class="fb-field-err">{{ lists.errors.campaigns }}</p>
              <div v-else class="fb-pick-list">
                <button v-for="c in filteredCampaigns" :key="c.id" type="button" class="fb-pick" :class="{ on: campaign.id === c.id, 'is-off': !c.supported }" :disabled="!c.supported" @click="chooseCampaign(c)">
                  <span class="fb-pick-ic"><i class="bx" :class="c.supported ? objectiveIcon(c.objective) : 'bx-folder'"></i></span>
                  <span class="fb-pick-main">
                    <strong>{{ c.name }}</strong>
                    <small>{{ c.supported ? t('objectives.' + c.objective + '.label') : t('campaign.unsupported') }} · {{ known('entity_status', c.status, humanize(c.status)) }}<template v-if="c.daily_cap"> · {{ money(c.daily_cap) }}{{ t('steps.per_day') }}</template><template v-if="c.cbo"> · {{ t('campaign.cbo_short') }}</template></small>
                  </span>
                  <i v-if="campaign.id === c.id" class="bx bxs-check-circle fb-pick-check"></i>
                </button>
                <div v-if="!filteredCampaigns.length" class="fb-mini-empty">
                  <i class="bx bx-folder"></i><span>{{ campaignQuery ? t('campaign.no_match') : t('campaign.none_yet') }}</span>
                  <button type="button" class="fb-link" @click="setCampaignMode('new')">{{ t('campaign.create_link') }}</button>
                </div>
              </div>
            </template>

            <label class="fb-label" :class="{ 'mt-3': campaign.mode === 'existing' }">{{ t('campaign.objective') }}</label>
            <div class="fb-goals">
              <button v-for="(o, key) in boot.objectives" :key="key" type="button" class="fb-goal" :class="{ on: objective === key }" :disabled="objectiveLocked && objective !== key" @click="setObjective(key)">
                <span class="fb-goal-ic"><i class="bx" :class="objectiveIcon(key)"></i></span>
                <strong>{{ t('objectives.' + key + '.label') }}</strong>
                <small>{{ t('objectives.' + key + '.summary') }}</small>
              </button>
            </div>
            <p v-if="objectiveLocked" class="fb-hint"><i class="bx bx-lock-alt"></i> {{ t('campaign.objective_locked') }}</p>
            <div v-if="objective" class="fb-guide"><i class="bx bx-bulb"></i><span><strong>{{ t('objectives.' + objective + '.label') }}:</strong> {{ t('objectives.' + objective + '.guidance') }}</span></div>

            <template v-if="campaign.mode === 'new'">
              <label class="fb-label" for="pbCampName">{{ t('campaign.name') }}</label>
              <input id="pbCampName" v-model.trim="campaign.name" class="form-control" maxlength="255" :placeholder="objective ? t('objectives.' + objective + '.label') + ' - ' + today : t('campaign.name_placeholder')">

              <div class="fb-group">
                <h6><i class="bx bx-wallet"></i> {{ t('campaign.budget_title') }}</h6>
                <div class="fb-seg">
                  <button type="button" :class="{ on: campaign.budget_mode === 'campaign' }" @click="campaign.budget_mode = 'campaign'">{{ t('campaign.budget_campaign') }}</button>
                  <button type="button" :class="{ on: campaign.budget_mode === 'adgroup' }" @click="campaign.budget_mode = 'adgroup'">{{ t('campaign.budget_adgroup') }}</button>
                </div>
                <p class="fb-hint"><i class="bx bx-info-circle"></i> {{ campaign.budget_mode === 'campaign' ? t('campaign.budget_campaign_hint') : t('campaign.budget_adgroup_hint') }}</p>
                <template v-if="campaign.budget_mode === 'campaign'">
                  <div class="fb-seg mt-2">
                    <button type="button" :class="{ on: campaign.budget_type === 'daily' }" @click="campaign.budget_type = 'daily'">{{ t('common.daily') }}</button>
                    <button type="button" :class="{ on: campaign.budget_type === 'lifetime' }" @click="campaign.budget_type = 'lifetime'">{{ t('common.lifetime') }}</button>
                  </div>
                  <div class="fb-grid-2 mt-2">
                    <div>
                      <label class="fb-label" for="pbCampBudget">{{ campaign.budget_type === 'daily' ? t('common.daily_budget', { currency }) : t('common.lifetime_budget', { currency }) }}</label>
                      <input id="pbCampBudget" v-model.number="campaign.budget" type="number" min="1" step="0.01" class="form-control">
                    </div>
                  </div>
                </template>
                <div class="fb-grid-2 mt-2">
                  <div><label class="fb-label" for="pbCampStart">{{ t('common.start') }}</label><input id="pbCampStart" v-model="campaign.start_time" type="datetime-local" class="form-control"></div>
                  <div><label class="fb-label" for="pbCampEnd">{{ t('common.end') }} <span v-if="!campaignNeedsEnd" class="fb-opt">{{ t('common.optional') }}</span></label><input id="pbCampEnd" v-model="campaign.end_time" type="datetime-local" class="form-control" :min="campaign.start_time"></div>
                </div>
                <p class="fb-hint"><i class="bx bx-time-five"></i> {{ t('common.timezone', { tz: boot.account.timezone }) }}</p>
              </div>
            </template>
            <p v-if="fieldErrors.campaign" class="fb-field-err">{{ fieldErrors.campaign }}</p>
          </div>

          <!-- ============ 2. Ad group (delivery) ============ -->
          <div v-show="current === 'adgroup'" class="fb-card">
            <div class="fb-card-h"><h5>{{ t('adgroup.title') }}</h5></div>
            <p class="fb-sub">{{ t('adgroup.sub') }}</p>

            <label class="fb-label" for="pbGroupName">{{ t('adgroup.name') }}</label>
            <input id="pbGroupName" v-model.trim="adgroup.name" class="form-control" maxlength="255" :placeholder="t('adgroup.default_name') + ' - ' + today">

            <div v-if="!usesCbo" class="fb-group">
              <h6><i class="bx bx-wallet"></i> {{ t('adgroup.budget_title') }}</h6>
              <div class="fb-seg">
                <button type="button" :class="{ on: adgroup.budget_type === 'daily' }" @click="adgroup.budget_type = 'daily'">{{ t('common.daily') }}</button>
                <button type="button" :class="{ on: adgroup.budget_type === 'lifetime' }" @click="adgroup.budget_type = 'lifetime'">{{ t('common.lifetime') }}</button>
              </div>
              <div class="fb-grid-2 mt-2">
                <div>
                  <label class="fb-label" for="pbGroupBudget">{{ adgroup.budget_type === 'daily' ? t('common.daily_budget', { currency }) : t('common.lifetime_budget', { currency }) }}</label>
                  <input id="pbGroupBudget" v-model.number="adgroup.budget" type="number" min="1" step="0.01" class="form-control">
                </div>
              </div>
              <label class="fb-label mt-2">{{ t('adgroup.pacing') }}</label>
              <div class="fb-seg">
                <button type="button" :class="{ on: adgroup.pacing === 'STANDARD' }" @click="adgroup.pacing = 'STANDARD'">{{ t('adgroup.standard') }}</button>
                <button type="button" :class="{ on: adgroup.pacing === 'ACCELERATED' }" @click="adgroup.pacing = 'ACCELERATED'">{{ t('adgroup.accelerated') }}</button>
              </div>
            </div>
            <p v-else class="fb-hint"><i class="bx bx-info-circle"></i> {{ t('adgroup.cbo_note') }}</p>

            <div class="fb-group">
              <h6><i class="bx bx-calendar"></i> {{ t('adgroup.schedule_title') }} <span class="fb-opt">{{ t('common.optional') }}</span></h6>
              <div class="fb-grid-2">
                <div><label class="fb-label" for="pbGroupStart">{{ t('common.start') }}</label><input id="pbGroupStart" v-model="adgroup.start_time" type="datetime-local" class="form-control"></div>
                <div><label class="fb-label" for="pbGroupEnd">{{ t('common.end') }}</label><input id="pbGroupEnd" v-model="adgroup.end_time" type="datetime-local" class="form-control" :min="adgroup.start_time"></div>
              </div>
              <p class="fb-hint"><i class="bx bx-info-circle"></i> {{ t('adgroup.schedule_hint') }}</p>
            </div>

            <div v-if="spec" class="fb-group">
              <h6><i class="bx bx-trending-up"></i> {{ t('adgroup.bidding') }}</h6>
              <p class="fb-hint mt-0"><i class="bx bx-receipt"></i> {{ t('adgroup.billed', { event: t('billable.' + spec.billable_event) }) }}</p>
              <div class="fb-seg fb-seg-wrap">
                <button v-for="b in spec.bid_strategies" :key="b" type="button" :class="{ on: adgroup.bid_strategy === b }" @click="adgroup.bid_strategy = b">{{ t('bids.' + b + '.label') }}</button>
              </div>
              <p class="fb-hint"><i class="bx bx-info-circle"></i> {{ t('bids.' + adgroup.bid_strategy + '.hint') }}</p>
              <div v-if="adgroup.bid_strategy === 'MAX_BID'" class="fb-grid-2">
                <div>
                  <label class="fb-label" for="pbBid">{{ t('adgroup.max_bid', { currency, event: t('billable_unit.' + spec.billable_event) }) }}</label>
                  <input id="pbBid" v-model.number="adgroup.bid_amount" type="number" min="0.01" step="0.01" class="form-control">
                </div>
              </div>
            </div>

            <div class="fb-group">
              <h6><i class="bx bx-layout"></i> {{ t('adgroup.placement_title') }}</h6>
              <div class="fb-seg fb-seg-wrap">
                <button v-for="p in opt.placements" :key="p" type="button" :class="{ on: adgroup.placement === p }" @click="adgroup.placement = p">{{ t('placements.' + p + '.label') }}</button>
              </div>
              <p class="fb-hint"><i class="bx bx-info-circle"></i> {{ t('placements.' + adgroup.placement + '.hint') }}</p>
            </div>
            <p v-if="fieldErrors.adgroup" class="fb-field-err">{{ fieldErrors.adgroup }}</p>
          </div>

          <!-- ============ 3. Audience ============ -->
          <div v-show="current === 'audience'" class="fb-card">
            <div class="fb-card-h"><h5>{{ t('audience.title') }}</h5></div>
            <p class="fb-sub">{{ t('audience.sub') }}</p>

            <div class="fb-group mt-0">
              <h6><i class="bx bx-map"></i> {{ t('audience.locations_title') }}</h6>
              <label class="fb-label">{{ t('audience.countries') }}</label>
              <search-picker v-model="targeting.countries" :options="lists.countries" :min-chars="0" :max="50" :placeholder="lists.loading.countries ? t('common.loading') : t('audience.search_countries')" />
              <p v-if="lists.errors.countries" class="fb-field-err">{{ lists.errors.countries }}</p>
              <label class="fb-label mt-2">{{ t('audience.languages') }} <span class="fb-opt">{{ t('common.optional') }}</span></label>
              <search-picker v-model="targeting.locales" :options="lists.locales" :min-chars="0" :max="24" :placeholder="lists.loading.locales ? t('common.loading') : t('audience.search_languages')" />
              <p v-if="lists.errors.locales" class="fb-field-err">{{ lists.errors.locales }}</p>
            </div>

            <div class="fb-group">
              <h6><i class="bx bx-user"></i> {{ t('audience.demographics_title') }}</h6>
              <label class="fb-label">{{ t('audience.gender') }}</label>
              <div class="fb-seg fb-seg-wrap">
                <button type="button" :class="{ on: !targeting.genders.length }" @click="targeting.genders = []">{{ t('genders.all') }}</button>
                <button v-for="g in opt.genders" :key="g" type="button" :class="{ on: targeting.genders.includes(g) }" @click="toggle(targeting.genders, g)">{{ t('genders.' + g) }}</button>
              </div>
              <label class="fb-label mt-2">{{ t('audience.age') }}</label>
              <div class="pb-age">
                <select v-model.number="targeting.min_age" class="form-control" :aria-label="t('audience.min_age')">
                  <option v-for="a in minAges" :key="a" :value="a">{{ a }}</option>
                </select>
                <span>–</span>
                <select v-model="targeting.max_age" class="form-control" :aria-label="t('audience.max_age')">
                  <option :value="null">65+</option>
                  <option v-for="a in maxAges" :key="a" :value="a">{{ a }}</option>
                </select>
              </div>
            </div>

            <div class="fb-group">
              <h6><i class="bx bx-heart"></i> {{ t('audience.interests_title') }} <span class="fb-opt">{{ t('common.optional') }}</span></h6>
              <search-picker v-model="targeting.interests" :options="lists.interests" :min-chars="0" :max="100" :placeholder="lists.loading.interests ? t('common.loading') : t('audience.search_interests')" />
              <p v-if="lists.errors.interests" class="fb-field-err">{{ lists.errors.interests }}</p>
              <label class="fb-toggle mt-2"><input v-model="adgroup.auto_targeting" type="checkbox"><span><strong>{{ t('audience.auto_targeting') }}</strong><small>{{ t('audience.auto_targeting_desc') }}</small></span></label>
            </div>

            <div class="fb-group">
              <h6><i class="bx bx-group"></i> {{ t('audience.audiences_title') }} <span class="fb-opt">{{ t('common.optional') }}</span></h6>
              <div class="fb-grid-2">
                <div>
                  <label class="fb-label">{{ t('audience.include') }}</label>
                  <search-picker v-model="targeting.audiences" :options="usableAudiences" :min-chars="0" :max="50" :placeholder="lists.loading.audiences ? t('common.loading') : t('audience.search_audiences')" />
                </div>
                <div>
                  <label class="fb-label">{{ t('audience.exclude') }}</label>
                  <search-picker v-model="targeting.excluded_audiences" :options="usableAudiences" :min-chars="0" :max="50" chip-tone="exclude" :placeholder="t('audience.search_audiences')" />
                </div>
              </div>
              <p v-if="lists.errors.audiences" class="fb-field-err">{{ lists.errors.audiences }}</p>
              <p v-else-if="notReadyAudiences" class="fb-hint"><i class="bx bx-info-circle"></i> {{ tc('audience.not_ready', notReadyAudiences) }}</p>
            </div>

            <div class="fb-group">
              <h6><i class="bx bx-mobile"></i> {{ t('audience.devices_title') }}</h6>
              <div class="fb-seg fb-seg-wrap">
                <button type="button" :class="{ on: !targeting.apptypes.length }" @click="targeting.apptypes = []">{{ t('apptypes.all') }}</button>
                <button v-for="a in opt.apptypes" :key="a" type="button" :class="{ on: targeting.apptypes.includes(a) }" @click="toggle(targeting.apptypes, a)">{{ t('apptypes.' + a) }}</button>
              </div>
            </div>
            <p v-if="fieldErrors.audience" class="fb-field-err">{{ fieldErrors.audience }}</p>
          </div>

          <!-- ============ 4. Pin (ad) ============ -->
          <div v-show="current === 'ad'" class="fb-card">
            <div class="fb-card-h">
              <h5>{{ t('ad.title') }}</h5>
              <div class="fb-seg" role="tablist">
                <button type="button" role="tab" :class="{ on: ad.source === 'existing' }" @click="setSource('existing')"><i class="bx bx-grid-alt"></i> {{ t('ad.existing') }}</button>
                <button type="button" role="tab" :class="{ on: ad.source === 'new' }" :disabled="videoOnly" @click="setSource('new')"><i class="bx bx-image-add"></i> {{ t('ad.new') }}</button>
              </div>
            </div>
            <p v-if="videoOnly" class="fb-hint"><i class="bx bx-video"></i> {{ t('ad.video_only') }}</p>

            <template v-if="ad.source === 'existing'">
              <div v-if="lists.loading.pins" class="fb-inline-load"><span class="spinner-border spinner-border-sm"></span> {{ t('common.loading') }}</div>
              <p v-else-if="lists.errors.pins" class="fb-field-err">{{ lists.errors.pins }}</p>
              <div v-else-if="!eligiblePins.length" class="fb-mini-empty"><i class="bx bx-image"></i><span>{{ videoOnly ? t('ad.no_video_pins') : t('ad.no_pins') }}</span></div>
              <div v-else class="pb-pins">
                <button v-for="p in eligiblePins" :key="p.id" type="button" class="pb-pin" :class="{ on: ad.pin_id === p.id }" @click="ad.pin_id = p.id">
                  <img v-if="p.image" :src="p.image" alt="" loading="lazy">
                  <span v-else class="pb-pin-ph"><i class="bx bx-image"></i></span>
                  <span v-if="p.type === 'video'" class="pb-pin-play"><i class="bx bx-play"></i></span>
                  <small>{{ p.title || t('ad.untitled') }}</small>
                  <i v-if="ad.pin_id === p.id" class="bx bxs-check-circle pb-pin-check"></i>
                </button>
              </div>
              <label class="fb-label mt-2" for="pbDest">{{ t('ad.destination_override') }} <span class="fb-opt">{{ t('common.optional') }}</span></label>
              <input id="pbDest" v-model.trim="ad.link" type="url" class="form-control" dir="ltr" placeholder="https://">
              <p class="fb-hint"><i class="bx bx-info-circle"></i> {{ t('ad.destination_hint') }}</p>
            </template>

            <template v-else>
              <label class="fb-label">{{ t('ad.board') }}</label>
              <div v-if="lists.loading.boards" class="fb-inline-load"><span class="spinner-border spinner-border-sm"></span> {{ t('common.loading') }}</div>
              <p v-else-if="lists.errors.boards" class="fb-field-err">{{ lists.errors.boards }}</p>
              <select v-else v-model="ad.board_id" class="form-control">
                <option :value="null" disabled>{{ lists.boards.length ? t('ad.choose_board') : t('ad.no_boards') }}</option>
                <option v-for="b in lists.boards" :key="b.id" :value="b.id">{{ b.name }}<template v-if="b.privacy === 'SECRET'"> ({{ t('ad.secret') }})</template></option>
              </select>

              <label class="fb-label mt-3">{{ t('ad.image') }}</label>
              <div class="fb-media-row">
                <div v-if="ad.media" class="fb-media">
                  <img :src="ad.media.thumbnail_url || ad.media.url" alt="">
                  <div><strong>{{ ad.media.original_name }}</strong><small><template v-if="ad.media.width">{{ ad.media.width }}×{{ ad.media.height }}</template><template v-if="ad.media.width && !isTall(ad.media)"> · <span class="pb-warn-t">{{ t('ad.not_2_3') }}</span></template></small></div>
                  <button type="button" class="fb-icon-btn" :aria-label="t('common.remove')" @click="ad.media = null"><i class="bx bx-trash"></i></button>
                </div>
                <div v-else class="fb-media-actions"><button type="button" class="btn btn-sm fb-btn-ghost" @click="openGallery"><i class="bx bx-images"></i> {{ t('ad.from_gallery') }}</button></div>
              </div>
              <p class="fb-hint"><i class="bx bx-info-circle"></i> {{ t('ad.image_specs', { mb: opt.max_image_mb }) }}</p>
              <p v-if="mediaError" class="fb-field-err">{{ mediaError }}</p>

              <label class="fb-label mt-2" for="pbTitle">{{ t('ad.pin_title') }}</label>
              <input id="pbTitle" v-model="ad.title" class="form-control" maxlength="100">
              <small class="fb-count">{{ ad.title.length }} / 100</small>
              <label class="fb-label" for="pbDesc">{{ t('ad.description') }} <span class="fb-opt">{{ t('common.optional') }}</span></label>
              <textarea id="pbDesc" v-model="ad.description" class="form-control" rows="3" maxlength="800"></textarea>
              <small class="fb-count">{{ ad.description.length }} / 800</small>
              <div class="fb-grid-2">
                <div>
                  <label class="fb-label" for="pbLink">{{ t('ad.link') }}</label>
                  <input id="pbLink" v-model.trim="ad.link" type="url" class="form-control" dir="ltr" placeholder="https://">
                </div>
                <div>
                  <label class="fb-label" for="pbAlt">{{ t('ad.alt_text') }} <span class="fb-opt">{{ t('common.optional') }}</span></label>
                  <input id="pbAlt" v-model="ad.alt_text" class="form-control" maxlength="500">
                </div>
              </div>
            </template>

            <label class="fb-label mt-2" for="pbAdName">{{ t('ad.name') }} <span class="fb-opt">{{ t('common.optional') }}</span></label>
            <input id="pbAdName" v-model.trim="ad.name" class="form-control" maxlength="255">
            <p class="fb-hint"><i class="bx bx-shield"></i> {{ t('ad.review_hint') }}</p>
            <p v-if="fieldErrors.ad" class="fb-field-err">{{ fieldErrors.ad }}</p>
          </div>

          <!-- ============ 5. Review ============ -->
          <div v-show="current === 'review'" class="fb-card">
            <div class="fb-card-h"><h5>{{ t('review.title') }}</h5></div>
            <div class="fb-review">
              <div v-for="row in reviewRows" :key="row.key" class="fb-review-row">
                <span class="fb-review-l"><i class="bx" :class="row.icon"></i> {{ row.label }}</span>
                <span class="fb-review-v">{{ row.value }}</span>
                <button type="button" class="fb-link" @click="goTo(row.step)">{{ t('common.edit') }}</button>
              </div>
            </div>

            <label class="fb-label mt-3">{{ t('review.when_ready') }}</label>
            <div class="fb-seg">
              <button type="button" :class="{ on: status === 'PAUSED' }" @click="status = 'PAUSED'"><i class="bx bx-pause-circle"></i> {{ t('review.save_paused') }}</button>
              <button type="button" :class="{ on: status === 'ACTIVE' }" @click="status = 'ACTIVE'"><i class="bx bx-play-circle"></i> {{ t('review.publish') }}</button>
            </div>
            <p class="fb-hint"><i class="bx bx-info-circle"></i> {{ status === 'ACTIVE' ? (campaign.mode === 'existing' ? t('review.publish_existing_hint') : t('review.publish_hint')) : t('review.paused_hint') }}</p>

            <div v-if="blockers.length" class="fb-blockers">
              <strong><i class="bx bx-error-circle"></i> {{ t('review.fix_before') }}</strong>
              <ul><li v-for="b in blockers" :key="b.text"><button type="button" class="fb-link" @click="goTo(b.step)">{{ b.text }}</button></li></ul>
            </div>

            <div v-if="result && result.success" class="fb-result is-ok">
              <i class="bx bx-check-circle"></i>
              <div>
                <strong>{{ result.message }}</strong>
                <p>{{ result.status === 'ACTIVE' ? t('result.live') : t('result.saved_paused') }}</p>
                <a :href="result.redirect_url || urls.campaignsList" class="btn btn-primary btn-sm">{{ t('result.go_campaigns') }}</a>
                <button type="button" class="btn btn-sm fb-btn-ghost" @click="startAnother">{{ t('result.another') }}</button>
              </div>
            </div>
            <div v-else-if="result" class="fb-result is-err">
              <i class="bx bx-error-circle"></i>
              <div>
                <strong>{{ result.step ? t('result.step_failed', { step: t('result_steps.' + result.step) }) : t('result.failed') }}</strong>
                <p>{{ result.message }}</p>
                <ul v-if="result.created && result.created.length" class="fb-created">
                  <li v-for="c in result.created" :key="c.type"><i class="bx bx-check"></i> {{ t('result.created_item', { step: t('result_steps.' + c.type), action: c.reused ? t('result.selected') : t('result.created'), id: c.id }) }}</li>
                </ul>
                <p class="fb-muted">{{ t('result.fix_retry') }}</p>
                <a v-if="result.reconnect" :href="urls.connections" class="btn btn-sm btn-primary">{{ t('boot.go_connections') }}</a>
              </div>
            </div>
          </div>

          <div class="fb-foot">
            <button type="button" class="btn btn-sm fb-btn-ghost" :disabled="step === 0 || submitting" @click="back"><i class="bx bx-chevron-left"></i> {{ t('common.back') }}</button>
            <span class="fb-saved" :class="{ on: savedAt }"><i class="bx bx-cloud-upload"></i> {{ savedAt ? t('draft.saved', { time: savedAt }) : t('draft.auto') }}</span>
            <button v-if="current !== 'review'" type="button" class="btn btn-primary btn-sm" @click="next">{{ t('common.continue') }} <i class="bx bx-chevron-right"></i></button>
            <button v-else type="button" class="btn btn-primary btn-sm" :disabled="submitting || blockers.length > 0 || (result && result.success)" @click="submit">
              <span v-if="submitting" class="spinner-border spinner-border-sm"></span><i v-else class="bx bx-rocket"></i>
              {{ submitting ? t('foot.creating') : (result && !result.success ? t('foot.try_again') : (status === 'ACTIVE' ? t('foot.publish') : t('foot.create'))) }}
            </button>
          </div>
        </section>

        <!-- ===== Side: preview & summary ===== -->
        <aside class="fb-side">
          <div class="fb-card">
            <div class="fb-side-h"><strong><i class="bx bx-show"></i> {{ t('side.preview') }}</strong><small>{{ t('side.approximate') }}</small></div>
            <div class="pb-preview">
              <div class="pb-preview-media">
                <img v-if="previewImage" :src="previewImage" alt="">
                <div v-else class="pb-preview-ph"><i class="bx bx-image"></i><small>{{ t('side.media_placeholder') }}</small></div>
                <span v-if="previewIsVideo" class="pb-pin-play"><i class="bx bx-play"></i></span>
              </div>
              <div class="pb-preview-body">
                <strong>{{ previewTitle || t('side.title_placeholder') }}</strong>
                <small><i class="bx bxl-pinterest"></i> {{ t('side.promoted_by', { name: boot.account.name }) }}</small>
              </div>
            </div>
          </div>
          <div class="fb-card">
            <div class="fb-side-h"><strong><i class="bx bx-target-lock"></i> {{ t('side.summary') }}</strong></div>
            <ul class="pb-sum">
              <li v-for="s in summaryLines" :key="s.icon + s.text"><i class="bx" :class="s.icon"></i> {{ s.text }}</li>
            </ul>
          </div>
        </aside>
      </div>

      <media-picker ref="picker" :urls="galleryUrls" :multiple="false" :max="1" type-lock="image" @select="onPicked" />
    </template>
  </div>
</template>

<script setup>
// Pinterest campaign builder (Pinterest API v5 through
// PinterestAdBuilderController). Same building blocks as the other
// builders: shared styles, SearchPicker, MediaPicker and localStorage
// drafts per ad account; every submission carries an idempotency key.
import { ref, reactive, computed, watch, onMounted, provide } from 'vue';
import SearchPicker from '../facebook/SearchPicker.vue';
import MediaPicker from '../../media/MediaPicker.vue';
import { createTranslator } from '../facebook/i18n';
import { setMediaTranslator } from '../../media/mediaShared';

const props = defineProps({
  urls: { type: Object, required: true },
  galleryUrls: { type: Object, required: true },
  accountId: { type: Number, required: true },
  messages: { type: Object, default: () => ({}) },
  mediaMessages: { type: Object, default: () => ({}) },
  locale: { type: String, default: 'en' },
});

const i18n = createTranslator(props.messages, props.locale);
const { t, tc } = i18n;
provide('fbI18n', i18n);
setMediaTranslator(createTranslator(props.mediaMessages, props.locale).t);

const boot = ref(null);
const bootError = ref('');
const step = ref(0);
const maxReached = ref(0);
const submitting = ref(false);
const result = ref(null);
const savedAt = ref('');
const draftOffer = ref(null);
const idempotencyKey = ref(newKey());
const campaignQuery = ref('');
const mediaError = ref('');
const picker = ref(null);
const stepErrors = reactive({});
const fieldErrors = reactive({});

const objective = ref(null);
const status = ref('PAUSED');
const campaign = reactive({ mode: 'new', id: null, name: '', budget_mode: 'campaign', budget_type: 'daily', budget: null, start_time: '', end_time: '' });
const adgroup = reactive({ name: '', budget_type: 'daily', budget: null, bid_strategy: 'AUTOMATIC_BID', bid_amount: null, placement: 'ALL', pacing: 'STANDARD', auto_targeting: true, start_time: '', end_time: '' });
const targeting = reactive({ countries: [], locales: [], genders: [], min_age: 18, max_age: null, interests: [], audiences: [], excluded_audiences: [], apptypes: [] });
const ad = reactive({ source: 'existing', pin_id: null, board_id: null, media: null, title: '', description: '', link: '', alt_text: '', name: '' });

const lists = reactive({ campaigns: [], countries: [], locales: [], interests: [], audiences: [], boards: [], pins: [], loading: {}, errors: {} });

const opt = computed(() => (boot.value ? boot.value.options : {}));
const spec = computed(() => (objective.value && boot.value ? boot.value.objectives[objective.value] : null));
const selectedCampaign = computed(() => lists.campaigns.find((c) => c.id === campaign.id) || null);
const currency = computed(() => (boot.value ? boot.value.account.currency : 'USD'));
const objectiveLocked = computed(() => campaign.mode === 'existing' && !!selectedCampaign.value);
const filteredCampaigns = computed(() => { const q = campaignQuery.value.toLowerCase(); return lists.campaigns.filter((c) => !q || c.name.toLowerCase().includes(q)); });
const usesCbo = computed(() => (campaign.mode === 'existing' ? !!(selectedCampaign.value && selectedCampaign.value.cbo) : campaign.budget_mode === 'campaign'));
const campaignNeedsEnd = computed(() => campaign.budget_mode === 'campaign' && campaign.budget_type === 'lifetime');
const videoOnly = computed(() => !!(spec.value && !spec.value.pin_types.includes('image')));
const eligiblePins = computed(() => (spec.value ? lists.pins.filter((p) => spec.value.pin_types.includes(p.type)) : lists.pins));
const selectedPin = computed(() => lists.pins.find((p) => p.id === ad.pin_id) || null);
const minAges = computed(() => (boot.value ? range(opt.value.min_age, opt.value.max_age) : []));
const maxAges = computed(() => (boot.value ? range(Math.max(opt.value.min_age, targeting.min_age || 18), opt.value.max_age - 1) : []));
const usableAudiences = computed(() => lists.audiences.filter((a) => a.usable));
const notReadyAudiences = computed(() => lists.audiences.filter((a) => !a.usable).length);
const previewImage = computed(() => (ad.source === 'existing' ? (selectedPin.value ? selectedPin.value.image : null) : (ad.media ? ad.media.thumbnail_url || ad.media.url : null)));
const previewIsVideo = computed(() => ad.source === 'existing' && !!selectedPin.value && selectedPin.value.type === 'video');
const previewTitle = computed(() => (ad.source === 'existing' ? (selectedPin.value ? selectedPin.value.title : '') : ad.title));
const today = new Date().toISOString().slice(0, 10);

const steps = computed(() => [
  { key: 'campaign', label: t('steps.campaign'), summary: objective.value ? t('objectives.' + objective.value + '.label') : t('steps.pick_objective') },
  { key: 'adgroup', label: t('steps.adgroup'), summary: t('bids.' + adgroup.bid_strategy + '.label') },
  { key: 'audience', label: t('steps.audience'), summary: targeting.countries.length ? tc('steps.countries', targeting.countries.length) : t('steps.who') },
  { key: 'ad', label: t('steps.ad'), summary: ad.source === 'existing' ? t('ad.existing') : t('ad.new') },
  { key: 'review', label: t('steps.review'), summary: t('steps.review_sub') },
]);
const current = computed(() => steps.value[step.value].key);

const budgetLine = computed(() => {
  if (usesCbo.value) {
    if (campaign.mode === 'existing') return selectedCampaign.value && selectedCampaign.value.daily_cap ? money(selectedCampaign.value.daily_cap) + t('steps.per_day') : t('summary.campaign_budget');
    return campaign.budget ? money(campaign.budget) + (campaign.budget_type === 'daily' ? t('steps.per_day') : ' ' + t('summary.lifetime')) : '';
  }
  return adgroup.budget ? money(adgroup.budget) + (adgroup.budget_type === 'daily' ? t('steps.per_day') : ' ' + t('summary.lifetime')) : '';
});
const summaryLines = computed(() => {
  const out = [];
  const where = targeting.countries.map((c) => c.name).slice(0, 3).join(', ') + (targeting.countries.length > 3 ? ' +' + (targeting.countries.length - 3) : '');
  out.push({ icon: 'bx-map', text: where || t('summary.no_location') });
  const who = [targeting.genders.length ? targeting.genders.map((g) => t('genders.' + g)).join(', ') : t('genders.all'), targeting.min_age + '–' + (targeting.max_age || '65+')];
  if (targeting.locales.length) who.push(targeting.locales.map((l) => l.name).join(', '));
  out.push({ icon: 'bx-user', text: who.join(' · ') });
  const include = [];
  if (targeting.interests.length) include.push(tc('summary.interests', targeting.interests.length));
  if (targeting.audiences.length) include.push(tc('summary.audiences', targeting.audiences.length));
  if (include.length) out.push({ icon: 'bx-heart', text: include.join(' · ') });
  if (targeting.excluded_audiences.length) out.push({ icon: 'bx-block', text: tc('summary.excluding', targeting.excluded_audiences.length) });
  if (targeting.apptypes.length) out.push({ icon: 'bx-mobile', text: targeting.apptypes.map((a) => t('apptypes.' + a)).join(', ') });
  if (adgroup.auto_targeting) out.push({ icon: 'bx-expand-alt', text: t('summary.auto_targeting') });
  if (budgetLine.value) out.push({ icon: 'bx-wallet', text: budgetLine.value });
  return out;
});
const reviewRows = computed(() => [
  { key: 'objective', step: 0, icon: 'bx-flag', label: t('review.objective'), value: objective.value ? t('objectives.' + objective.value + '.label') : '-' },
  { key: 'campaign', step: 0, icon: 'bx-folder', label: t('review.campaign'), value: campaign.mode === 'existing' ? (selectedCampaign.value ? selectedCampaign.value.name : '-') : (campaign.name || t('review.auto_name')) },
  { key: 'budget', step: usesCbo.value && campaign.mode === 'new' ? 0 : 1, icon: 'bx-wallet', label: t('review.budget'), value: (budgetLine.value || '-') + ' · ' + (usesCbo.value ? t('campaign.cbo_short') : t('campaign.budget_adgroup')) },
  { key: 'bid', step: 1, icon: 'bx-trending-up', label: t('review.bidding'), value: t('bids.' + adgroup.bid_strategy + '.label') + (adgroup.bid_strategy === 'MAX_BID' ? ' ' + money(adgroup.bid_amount) : '') + ' · ' + t('placements.' + adgroup.placement + '.label') },
  { key: 'audience', step: 2, icon: 'bx-group', label: t('review.audience'), value: summaryLines.value.filter((s) => s.icon !== 'bx-wallet').map((s) => s.text).join(' · ') },
  { key: 'creative', step: 3, icon: 'bx-image', label: t('review.creative'), value: ad.source === 'existing' ? (selectedPin.value ? (selectedPin.value.title || t('ad.untitled')) : '-') : (ad.title || '-') + (ad.media ? ' · ' + ad.media.original_name : '') },
  { key: 'destination', step: 3, icon: 'bx-link', label: t('review.destination'), value: ad.link || (selectedPin.value && selectedPin.value.link) || '-' },
]);

// ---------------------------------------------------------------- validation
function validate() {
  const p = [];
  const add = (s, key, params) => p.push({ step: s, text: t('errors.' + key, params) });
  if (!objective.value) add(0, 'objective');
  if (campaign.mode === 'existing' && !campaign.id) add(0, 'campaign');
  if (campaign.mode === 'new') {
    if (campaign.budget_mode === 'campaign' && !(campaign.budget >= 1)) add(0, 'budget');
    if (campaignNeedsEnd.value && !campaign.end_time) add(0, 'lifetime_end');
    if (campaign.end_time && campaign.start_time && campaign.end_time <= campaign.start_time) add(0, 'end_after');
  }
  if (!usesCbo.value) {
    if (!(adgroup.budget >= 1)) add(1, 'budget');
    if (adgroup.budget_type === 'lifetime' && !adgroup.end_time && !campaign.end_time) add(1, 'lifetime_end');
  }
  if (adgroup.end_time && adgroup.start_time && adgroup.end_time <= adgroup.start_time) add(1, 'end_after');
  if (adgroup.bid_strategy === 'MAX_BID' && !(adgroup.bid_amount > 0)) add(1, 'bid');
  if (!targeting.countries.length) add(2, 'countries');
  if (targeting.max_age && targeting.max_age < targeting.min_age) add(2, 'age_range');
  if (ad.source === 'existing') {
    if (!ad.pin_id) add(3, 'pin');
    else if (!eligiblePins.value.some((x) => x.id === ad.pin_id)) add(3, 'pin_type');
  } else {
    if (!ad.board_id) add(3, 'board');
    if (!ad.media) add(3, 'image');
    if (!ad.title.trim()) add(3, 'title');
  }
  if ((ad.source === 'new' || ad.link) && !/^https?:\/\/\S+\.\S+/.test(ad.link)) add(3, 'link');
  return p;
}
const blockers = computed(() => validate());

// ---------------------------------------------------------------- helpers
function newKey() {
  return (window.crypto && window.crypto.randomUUID) ? window.crypto.randomUUID() : 'k' + Date.now().toString(36) + Math.random().toString(36).slice(2, 14) + Math.random().toString(36).slice(2, 10);
}
function range(a, b) { const out = []; for (let i = a; i <= b; i++) out.push(i); return out; }
function money(v) {
  if (v === null || v === undefined || v === '') return '-';
  try { return new Intl.NumberFormat(i18n.intl, { style: 'currency', currency: currency.value }).format(v); } catch (e) { return v + ' ' + currency.value; }
}
const humanize = (v) => (v || '').replace(/_/g, ' ').toLowerCase().replace(/^./, (x) => x.toUpperCase());
const known = (key, code, fallback) => { const v = t(key + '.' + code); return v === key + '.' + code ? fallback : v; };
function toggle(list, value) { const i = list.indexOf(value); if (i >= 0) list.splice(i, 1); else list.push(value); }
function objectiveIcon(key) { return ({ AWARENESS: 'bx-broadcast', CONSIDERATION: 'bx-pointer', VIDEO_COMPLETION: 'bx-play-circle' })[key] || 'bx-flag'; }
function isTall(m) { return !m.width || !m.height || Math.abs(m.width / m.height - 2 / 3) < 0.03; }

function errorMessage(e) {
  return (e.response && e.response.data && (e.response.data.message || Object.values(e.response.data.errors || {}).flat()[0])) || e.message || t('client.request_failed');
}
async function api(url, params = {}) {
  try {
    const { data } = await window.axios.get(url, { params });
    if (!data.success) throw new Error(data.message || t('client.pinterest_error'));
    return data.data;
  } catch (e) {
    throw new Error(errorMessage(e));
  }
}
async function load(name, url, params = {}) {
  lists.loading = { ...lists.loading, [name]: true };
  lists.errors = { ...lists.errors, [name]: '' };
  try {
    lists[name] = await api(url, params);
  } catch (e) {
    lists.errors = { ...lists.errors, [name]: e.message };
  } finally {
    lists.loading = { ...lists.loading, [name]: false };
  }
}
const loadedOnce = new Set();
function ensure(name, url) {
  if (loadedOnce.has(name)) return;
  loadedOnce.add(name);
  load(name, url);
}
const loadCampaigns = () => ensure('campaigns', props.urls.campaigns);

function setCampaignMode(mode) {
  campaign.mode = mode;
  if (mode === 'existing') loadCampaigns();
  else campaign.id = null;
}
function chooseCampaign(c) {
  campaign.id = c.id;
  setObjective(c.objective);
}
function setObjective(key) {
  objective.value = key;
  const allowed = boot.value.objectives[key].bid_strategies;
  if (!allowed.includes(adgroup.bid_strategy)) adgroup.bid_strategy = allowed[0];
  if (!boot.value.objectives[key].pin_types.includes('image')) ad.source = 'existing';
}
function setSource(source) {
  ad.source = source;
  if (source === 'new') ensure('boards', props.urls.boards);
  else ensure('pins', props.urls.pins);
}
function openGallery() {
  mediaError.value = '';
  if (picker.value) picker.value.open();
}
function onPicked(assets) {
  const asset = (assets || [])[0];
  if (!asset) return;
  if (asset.type !== 'image') { mediaError.value = t('errors.image_type'); return; }
  if (asset.size > opt.value.max_image_mb * 1048576) { mediaError.value = t('errors.image_size', { mb: opt.value.max_image_mb }); return; }
  ad.media = asset;
}

function goTo(i) {
  if (i > maxReached.value) return;
  step.value = i;
  window.scrollTo({ top: 0, behavior: 'smooth' });
}
function showStepErrors(i) {
  const key = steps.value[i].key;
  const msgs = validate().filter((v) => v.step === i).map((v) => v.text);
  stepErrors[key] = msgs.length > 0;
  fieldErrors[key] = msgs.join(' ');
}
function next() {
  showStepErrors(step.value);
  if (stepErrors[current.value]) return;
  step.value = Math.min(step.value + 1, steps.value.length - 1);
  maxReached.value = Math.max(maxReached.value, step.value);
  window.scrollTo({ top: 0, behavior: 'smooth' });
}
function back() { step.value = Math.max(0, step.value - 1); }

function payload() {
  const ids = (list) => list.map((x) => x.id);
  const newCampaign = campaign.mode === 'new';
  return {
    idempotency_key: idempotencyKey.value,
    objective: objective.value,
    status: status.value,
    campaign: {
      mode: campaign.mode,
      id: campaign.mode === 'existing' ? campaign.id : null,
      name: newCampaign ? campaign.name || null : null,
      budget_mode: newCampaign ? campaign.budget_mode : null,
      budget_type: newCampaign && campaign.budget_mode === 'campaign' ? campaign.budget_type : null,
      budget: newCampaign && campaign.budget_mode === 'campaign' ? campaign.budget : null,
      start_time: newCampaign ? campaign.start_time || null : null,
      end_time: newCampaign ? campaign.end_time || null : null,
    },
    adgroup: {
      name: adgroup.name || null,
      budget_type: usesCbo.value ? null : adgroup.budget_type,
      budget: usesCbo.value ? null : adgroup.budget,
      bid_strategy: adgroup.bid_strategy,
      bid_amount: adgroup.bid_strategy === 'MAX_BID' ? adgroup.bid_amount : null,
      placement: adgroup.placement,
      pacing: usesCbo.value ? 'STANDARD' : adgroup.pacing,
      auto_targeting: adgroup.auto_targeting,
      start_time: adgroup.start_time || null,
      end_time: adgroup.end_time || null,
      targeting: {
        countries: ids(targeting.countries),
        locales: ids(targeting.locales),
        genders: targeting.genders,
        min_age: targeting.min_age,
        max_age: targeting.max_age,
        interests: ids(targeting.interests),
        audiences: ids(targeting.audiences),
        excluded_audiences: ids(targeting.excluded_audiences),
        apptypes: targeting.apptypes,
      },
    },
    ad: {
      source: ad.source,
      pin_id: ad.source === 'existing' ? ad.pin_id : null,
      board_id: ad.source === 'new' ? ad.board_id : null,
      media_id: ad.source === 'new' && ad.media ? ad.media.id : null,
      title: ad.source === 'new' ? ad.title : null,
      description: ad.source === 'new' ? ad.description || null : null,
      link: ad.link || null,
      alt_text: ad.source === 'new' ? ad.alt_text || null : null,
      name: ad.name || null,
    },
  };
}

async function submit() {
  if (submitting.value) return;
  const problems = validate();
  if (problems.length) {
    problems.forEach((p) => showStepErrors(p.step));
    return goTo(problems[0].step);
  }
  submitting.value = true;
  result.value = null;
  try {
    const { data } = await window.axios.post(props.urls.submit, payload());
    result.value = data;
    if (data.success) clearDraft();
  } catch (e) {
    const data = (e.response && e.response.data) || {};
    if (data.errors && !Array.isArray(data.errors)) {
      const stepFor = (f) => (f.startsWith('campaign') || f === 'objective' ? 0 : f.startsWith('adgroup.targeting') ? 2 : f.startsWith('adgroup') ? 1 : 3);
      Object.entries(data.errors).forEach(([field, msgs]) => {
        const key = steps.value[stepFor(field)].key;
        fieldErrors[key] = [fieldErrors[key], ...msgs].filter(Boolean).join(' ');
        stepErrors[key] = true;
      });
      result.value = { success: false, message: Object.values(data.errors).flat().join(' ') };
    } else {
      result.value = { success: false, ...data, message: data.message || (e.response ? t('client.server_error') : t('client.network')) };
    }
  } finally {
    submitting.value = false;
  }
}
function startAnother() {
  result.value = null;
  idempotencyKey.value = newKey();
  Object.assign(ad, { pin_id: null, media: null, title: '', description: '', alt_text: '', name: '' });
  step.value = 3;
}

// ---------------------------------------------------------------- drafts
const draftKey = computed(() => `pinterest-ad-builder:${props.accountId}`);
function snapshot() {
  return JSON.parse(JSON.stringify({ step: step.value, maxReached: maxReached.value, objective: objective.value, status: status.value, campaign, adgroup, targeting, ad, key: idempotencyKey.value }));
}
let saveTimer = null;
function saveDraft() {
  clearTimeout(saveTimer);
  saveTimer = setTimeout(() => {
    try {
      localStorage.setItem(draftKey.value, JSON.stringify({ ...snapshot(), savedAt: new Date().toISOString() }));
      savedAt.value = new Date().toLocaleTimeString(i18n.intl, { hour: '2-digit', minute: '2-digit' });
    } catch (e) { /* private mode - drafts just aren't kept */ }
  }, 800);
}
function clearDraft() {
  try { localStorage.removeItem(draftKey.value); } catch (e) { /* ignore */ }
  savedAt.value = '';
}
function readDraft() {
  try { return JSON.parse(localStorage.getItem(draftKey.value) || 'null'); } catch (e) { return null; }
}
function resumeDraft() {
  const d = readDraft();
  draftOffer.value = null;
  if (!d) return;
  objective.value = d.objective && boot.value.objectives[d.objective] ? d.objective : null;
  status.value = d.status === 'ACTIVE' ? 'ACTIVE' : 'PAUSED';
  Object.assign(campaign, d.campaign || {});
  Object.assign(adgroup, d.adgroup || {});
  Object.assign(targeting, d.targeting || {});
  Object.assign(ad, d.ad || {});
  if (objective.value) setObjective(objective.value);
  idempotencyKey.value = d.key || newKey();
  step.value = d.step || 0;
  maxReached.value = d.maxReached || 0;
  if (campaign.mode === 'existing') loadCampaigns();
  setSource(ad.source);
}
function discardDraft() {
  clearDraft();
  draftOffer.value = null;
}

// ---------------------------------------------------------------- watchers
watch(current, (c) => {
  if (c === 'audience') {
    ensure('locales', props.urls.options.replace('TYPE', 'locale'));
    ensure('interests', props.urls.options.replace('TYPE', 'interest'));
    ensure('audiences', props.urls.audiences);
  }
  if (c === 'ad') setSource(ad.source);
});
watch(() => targeting.min_age, (v) => { if (targeting.max_age && targeting.max_age < v) targeting.max_age = null; });
watch(() => JSON.stringify(snapshot()), () => { if (boot.value && !(result.value && result.value.success)) saveDraft(); });
watch(() => JSON.stringify(validate()), () => {
  steps.value.forEach((s, i) => { if (stepErrors[s.key] && !validate().some((v) => v.step === i)) { stepErrors[s.key] = false; fieldErrors[s.key] = ''; } });
});

onMounted(async () => {
  try {
    boot.value = await api(props.urls.bootstrap);
  } catch (e) {
    bootError.value = e.message;
    return;
  }
  load('countries', props.urls.countries);
  const draft = readDraft();
  if (draft) draftOffer.value = { savedAt: new Date(draft.savedAt).toLocaleString(i18n.intl, { dateStyle: 'medium', timeStyle: 'short' }) };
});
</script>

<style scoped src="../facebook/builder.css"></style>
<style scoped>
.pb-head-icon { background: #E60023; color: #fff; font-size: 22px; }
.pb-age { display: flex; align-items: center; gap: 8px; max-width: 320px; }
.pb-age select { flex: 1; min-width: 0; }
.pb-pins { display: grid; grid-template-columns: repeat(auto-fill, minmax(118px, 1fr)); gap: 10px; max-height: 420px; overflow-y: auto; padding: 2px; }
.pb-pin { position: relative; display: flex; flex-direction: column; gap: 6px; padding: 6px; border: 1px solid var(--line); border-radius: 14px; background: #fff; text-align: start; transition: border-color .15s ease, box-shadow .15s ease; }
.pb-pin img, .pb-pin-ph { width: 100%; aspect-ratio: 2 / 3; object-fit: cover; border-radius: 10px; background: #f1f2f5; }
.pb-pin-ph { display: grid; place-items: center; color: #9aa0aa; font-size: 28px; }
.pb-pin small { font-size: .74rem; color: var(--ink); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pb-pin:hover { border-color: #c9ced8; }
.pb-pin.on { border-color: #E60023; box-shadow: 0 0 0 3px rgba(230, 0, 35, .14); }
.pb-pin-check { position: absolute; top: 10px; inset-inline-end: 10px; color: #E60023; font-size: 20px; background: #fff; border-radius: 50%; }
.pb-pin-play { position: absolute; top: 38%; left: 50%; transform: translate(-50%, -50%); width: 40px; height: 40px; border-radius: 50%; display: grid; place-items: center; background: rgba(0, 0, 0, .45); color: #fff; font-size: 22px; }
.pb-warn-t { color: #B45309; }
.pb-preview { max-width: 236px; margin: 0 auto; }
.pb-preview-media { position: relative; width: 100%; aspect-ratio: 2 / 3; border-radius: 16px; overflow: hidden; background: #f1f2f5; }
.pb-preview-media img { width: 100%; height: 100%; object-fit: cover; }
.pb-preview-ph { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; gap: 6px; color: #9aa0aa; }
.pb-preview-ph i { font-size: 40px; }
.pb-preview-ph small { font-size: .72rem; padding: 0 18px; text-align: center; }
.pb-preview-body { display: flex; flex-direction: column; gap: 3px; padding: 8px 4px 0; }
.pb-preview-body strong { font-size: .84rem; color: var(--ink); line-height: 1.3; }
.pb-preview-body small { font-size: .72rem; color: #6b7280; display: flex; align-items: center; gap: 4px; }
.pb-preview-body small i { color: #E60023; }
.pb-sum { list-style: none; margin: 0; padding: 0; display: grid; gap: 7px; font-size: .82rem; color: var(--text); }
.pb-sum li { display: flex; gap: 7px; align-items: flex-start; line-height: 1.35; }
.pb-sum li i { color: #E60023; font-size: 15px; margin-top: 1px; }
</style>
