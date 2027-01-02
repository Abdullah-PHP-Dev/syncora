<template>
  <!-- Styles: public/assets/css/growth-report.css -->
  <div class="gr" :class="'is-' + state.phase">
    <transition name="gr-swap" mode="out-in">
      <!-- Start: first visit, or an address that could not be analyzed -->
      <section v-if="state.phase === 'new' || state.phase === 'failed'" key="intro" class="gr-intro">
        <span class="gr-tag">{{ labels.free }}</span>
        <h1>{{ labels.intro.title }}</h1>
        <p class="gr-lead">{{ labels.intro.text }}</p>
        <div v-if="state.error" class="gr-alert" role="alert"><strong>{{ labels.intro.retry_title }}</strong><bdi v-if="state.submitted" dir="ltr">{{ state.submitted }}</bdi><span>{{ state.error }}</span></div>
        <form v-if="state.canStart" class="gr-form" @submit.prevent="start(url)">
          <label for="gr-url">{{ labels.intro.label }}</label>
          <div class="gr-form-row">
            <input id="gr-url" v-model.trim="url" type="text" inputmode="url" autocomplete="url" autocapitalize="none" spellcheck="false" dir="ltr" maxlength="500" placeholder="https://yourwebsite.com" required>
            <button type="submit" class="gr-btn is-light" :disabled="busy">{{ busy ? labels.intro.starting : (state.error ? labels.intro.again : labels.intro.start) }}</button>
          </div>
          <p v-if="message" class="gr-form-error" role="alert">{{ message }}</p>
          <small>{{ labels.intro.note }}</small>
        </form>
        <p v-else class="gr-lead">{{ labels.intro.used }}</p>
        <a class="gr-skip" :href="urls.connect">{{ labels.intro.skip }}</a>
      </section>

      <!-- Analysis running: every state shown here comes from the server -->
      <section v-else-if="state.phase === 'ready' || state.phase === 'running'" key="progress" class="gr-progress">
        <div class="gr-progress-main">
          <h1>{{ labels.progress.title }}</h1>
          <p class="gr-lead">{{ labels.progress.text }}</p>
          <p v-if="message" class="gr-alert" role="alert">{{ message }} <button type="button" class="gr-link" @click="retry">{{ labels.intro.again }}</button></p>
          <p class="gr-count" aria-live="polite">{{ fill(labels.progress.stages_done, { done: doneCount, count: stages.length }) }}</p>
          <ol class="gr-stages">
            <li v-for="stage in stages" :key="stage.key" :class="'is-' + stage.status" :aria-current="stage.status === 'processing' ? 'step' : null">
              <span class="gr-dot" aria-hidden="true">
                <svg v-if="stage.status === 'completed' || stage.status === 'partial'" viewBox="0 0 24 24"><path d="M5 12.500l4.500 4.500L19 7.500" /></svg>
                <svg v-else-if="stage.status === 'failed'" viewBox="0 0 24 24"><path d="M7 7l10 10M17 7 7 17" /></svg>
                <svg v-else-if="stage.status === 'skipped'" viewBox="0 0 24 24"><path d="M6 12h12" /></svg>
              </span>
              <span class="gr-stage-name">{{ labels.stages[stage.key] }}</span>
              <small>{{ labels.status[stage.status] }}<template v-if="stage.reason"> · {{ stage.reason }}</template></small>
            </li>
          </ol>
          <a class="gr-skip" :href="urls.connect">{{ labels.intro.skip }}</a>
        </div>
        <aside class="gr-found" aria-live="polite">
          <h2>{{ labels.progress.found }}</h2>
          <p v-if="!found.length" class="gr-muted">{{ labels.progress.waiting }}</p>
          <transition-group name="gr-rise" tag="dl">
            <div v-for="item in found" :key="item.key"><dt>{{ item.label }}</dt><dd><bdi>{{ item.value }}</bdi></dd></div>
          </transition-group>
        </aside>
      </section>

      <!-- Report -->
      <div v-else key="report" class="gr-report" :class="'text-' + d.dir">
        <header class="gr-header">
          <div>
            <span class="gr-tag">{{ labels.title }}</span>
            <h1>{{ labels.header.title }}</h1>
            <p class="gr-who">
              <strong><bdi>{{ business.name }}</bdi></strong>
              <a :href="d.url" target="_blank" rel="noopener noreferrer nofollow" dir="ltr">{{ d.host }}{{ d.source === 'social' ? '/' + business.name : '' }}</a>
              <span v-if="d.ai.industry">{{ d.ai.industry }}</span>
              <span v-if="d.analysed_at">{{ fill(labels.header.analysed, { date: d.analysed_at }) }}</span>
            </p>
          </div>
          <div class="gr-actions">
            <a class="gr-btn is-light" :href="urls.connect">{{ labels.cta.connect_full }}</a>
            <button type="button" class="gr-btn is-ghost" @click="explore">{{ labels.cta.explore }}</button>
          </div>
        </header>

        <p v-if="d.source === 'social'" class="gr-note">{{ labels.header.limited }}</p>
        <p v-else-if="d.thin" class="gr-note">{{ labels.header.thin }}</p>

        <div class="gr-top">
          <section id="gr-overview" class="gr-card" tabindex="-1">
            <h2>{{ labels.overview.title }}</h2>
            <template v-if="d.ai.summary"><p class="gr-summary">{{ d.ai.summary }}</p><span class="gr-badge is-ai">{{ labels.badges.ai }}</span></template>
            <template v-else-if="business.description"><p class="gr-summary">{{ business.description }}</p><span class="gr-badge">{{ labels.badges.verified }}</span></template>
            <p v-else class="gr-muted">{{ labels.overview.no_description }}</p>
            <dl v-if="facts.length" class="gr-facts">
              <div v-for="fact in facts" :key="fact.key"><dt>{{ labels.overview[fact.key] }}</dt><dd><bdi>{{ fact.value }}</bdi><small>{{ fact.ai ? labels.badges.estimated : labels.badges.verified }}</small></dd></div>
            </dl>
          </section>

          <section class="gr-card gr-score">
            <h2>{{ labels.score.title }}</h2>
            <template v-if="score && score.value !== null">
              <div class="gr-gauge" role="img" :aria-label="labels.score.title + ': ' + score.value + ' ' + labels.score.of">
                <svg viewBox="0 0 120 120" aria-hidden="true">
                  <defs><linearGradient id="grScore" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#004cff" /><stop offset="1" stop-color="#710bff" /></linearGradient></defs>
                  <circle cx="60" cy="60" r="52" class="gr-track" /><circle cx="60" cy="60" r="52" class="gr-arc" :style="{ strokeDashoffset: arc }" />
                </svg>
                <strong>{{ score.value }}</strong><small>{{ labels.score.of }}</small>
              </div>
            </template>
            <template v-else><strong class="gr-insufficient">{{ labels.score.insufficient }}</strong><p class="gr-muted">{{ labels.score.insufficient_text }}</p></template>
            <template v-if="score">
              <p class="gr-meta"><span>{{ labels.score.coverage }} <b>{{ score.coverage }}%</b></span><span>{{ labels.score.confidence }} <b>{{ labels.score[score.confidence] }}</b></span></p>
              <ul class="gr-bars">
                <li v-for="c in score.categories" :key="c.key">
                  <span>{{ labels.score.categories[c.key] }}</span><b>{{ c.score === null ? labels.score.no_data : c.score }}</b>
                  <i :class="{ 'is-empty': c.score === null }"><i :style="{ width: (c.score || 0) + '%' }"></i></i>
                </li>
              </ul>
              <details class="gr-how"><summary>{{ labels.score.how }}</summary><p>{{ labels.score.how_text }}</p>
                <p><span v-for="c in score.categories" :key="c.key">{{ labels.score.categories[c.key] }}: {{ fill(labels.score.weight, { value: c.weight }) }}<br></span></p></details>
            </template>
          </section>
        </div>

        <section class="gr-card">
          <h2>{{ labels.recommendations.title }}</h2>
          <div class="gr-recs" :class="{ 'is-even': d.recommendations.length % 3 === 1 }">
            <article v-for="(r, i) in d.recommendations" :key="i" class="gr-rec">
              <div class="gr-rec-head"><span class="gr-priority" :class="'is-' + r.priority">{{ labels.recommendations.priority[r.priority] }}</span><span class="gr-badge" :class="{ 'is-ai': r.source === 'ai' }">{{ labels.badges[r.source] }}</span></div>
              <h3>{{ r.title }}</h3>
              <dl>
                <dt>{{ labels.recommendations.discovered }}</dt><dd>{{ r.discovered }}</dd>
                <dt>{{ labels.recommendations.why }}</dt><dd>{{ r.why }}</dd>
                <dt>{{ labels.recommendations.action }}</dt><dd>{{ r.action }}</dd>
              </dl>
              <div class="gr-rec-foot"><strong>{{ r.feature_name }}</strong><p>{{ r.how }}</p>
                <a v-if="r.url" :href="r.url" class="gr-btn is-soft">{{ r.cta }}</a><small v-if="!r.included">{{ labels.recommendations.upgrade }}</small></div>
            </article>
          </div>
        </section>

        <section class="gr-card">
          <div class="gr-card-head"><h2>{{ labels.seo.title }}</h2><span v-if="d.seo" class="gr-badge">{{ labels.badges.verified }}</span></div>
          <template v-if="d.seo">
            <p class="gr-muted">{{ fill(labels.seo.scope, { count: d.seo.pages }) }}</p>
            <dl class="gr-stats">
              <div><dt>{{ labels.seo.health }}</dt><dd>{{ d.seo.score }}<small>/100</small></dd></div>
              <div v-if="d.website"><dt>{{ labels.seo.https }}</dt><dd>{{ d.website.https ? labels.seo.yes : labels.seo.no }}</dd></div>
              <div v-if="d.website"><dt>{{ labels.seo.response }}</dt><dd>{{ fill(labels.seo.seconds, { value: d.website.seconds }) }}</dd></div>
              <div v-if="speed"><dt>{{ labels.seo.speed }}</dt><dd>{{ speed }}<small v-if="d.pagespeed.score !== undefined">/100</small></dd></div>
            </dl>
            <h3>{{ labels.seo.issues }}</h3>
            <p v-if="!issues.length" class="gr-muted">{{ labels.seo.none }}</p>
            <div class="gr-issues">
              <details v-for="c in issues" :key="c.key">
                <summary><span class="gr-sev" :class="'is-' + c.severity">{{ labels.seo[c.severity] }}</span><span><strong>{{ c.label }}</strong><small>{{ c.text }}</small></span></summary>
                <p><b>{{ labels.seo.why }}:</b> {{ c.why }}</p><p><b>{{ labels.seo.fix }}:</b> {{ c.fix }}.</p>
                <ul v-if="c.urls.length" dir="ltr"><li v-for="u in c.urls" :key="u">{{ u }}</li></ul>
              </details>
            </div>
            <details v-if="passed.length" class="gr-how"><summary>{{ labels.seo.passed }} ({{ passed.length }})</summary><ul><li v-for="c in passed" :key="c.key">{{ c.label }}</li></ul></details>
          </template>
          <p v-else class="gr-muted">{{ d.source === 'social' ? labels.seo.not_website : labels.seo.unavailable }}</p>
        </section>

        <section class="gr-card">
          <h2>{{ labels.social.title }}</h2>
          <div v-if="d.social && d.social.length" class="gr-tiles">
            <article v-for="p in d.social" :key="p.url">
              <i class="bi" :class="icon(p.platform)" aria-hidden="true"></i>
              <strong>{{ labels.platforms[p.platform] }}</strong><bdi dir="ltr">@{{ p.handle }}</bdi>
              <p class="gr-muted">{{ labels.social.metrics }}</p>
              <span class="gr-tile-links"><a :href="p.url" target="_blank" rel="noopener noreferrer nofollow">{{ labels.social.open }}</a><a :href="urls.connect">{{ labels.social.connect }}</a></span>
            </article>
          </div>
          <p v-else class="gr-muted">{{ labels.social.none }}</p>
        </section>

        <div class="gr-pair">
          <section class="gr-card">
            <h2>{{ labels.products.title }}</h2>
            <ul v-if="d.products && d.products.length" class="gr-products">
              <li v-for="(p, i) in d.products" :key="i">
                <div><strong><bdi>{{ p.name }}</bdi></strong><small v-if="p.category">{{ p.category }}</small><p v-if="p.description">{{ p.description }}</p></div>
                <div class="gr-product-end"><b v-if="p.price"><bdi>{{ p.price }}</bdi></b><a v-if="p.url" :href="p.url" target="_blank" rel="noopener noreferrer nofollow">{{ labels.products.open }}</a></div>
              </li>
            </ul>
            <p v-else class="gr-muted">{{ d.source === 'social' ? labels.products.not_website : labels.products.none }}</p>
          </section>
          <section class="gr-card">
            <h2>{{ labels.competitors.title }}</h2>
            <p>{{ labels.competitors.text }}</p><p class="gr-muted">{{ labels.competitors.note }}</p>
          </section>
        </div>

        <section v-if="d.roadmap" class="gr-card">
          <h2>{{ labels.roadmap.title }}</h2>
          <div class="gr-roadmap">
            <div v-for="step in ['now', 'soon', 'next']" :key="step"><h3>{{ labels.roadmap[step] }}</h3>
              <ul v-if="d.roadmap[step].length"><li v-for="(t, i) in d.roadmap[step]" :key="i">{{ t }}</li></ul><p v-else class="gr-muted">{{ labels.roadmap.empty }}</p></div>
          </div>
        </section>

        <section v-if="d.source === 'social' && state.canStart" class="gr-card">
          <h2>{{ labels.website_form.title }}</h2><p class="gr-muted">{{ labels.website_form.text }}</p>
          <form class="gr-form" @submit.prevent="start(url)">
            <div class="gr-form-row">
              <input v-model.trim="url" type="text" inputmode="url" dir="ltr" maxlength="500" placeholder="https://yourwebsite.com" :aria-label="labels.intro.label" required>
              <button type="submit" class="gr-btn is-main" :disabled="busy">{{ busy ? labels.intro.starting : labels.intro.start }}</button>
            </div>
            <p v-if="message" class="gr-form-error" role="alert">{{ message }}</p>
          </form>
        </section>

        <section class="gr-final">
          <h2>{{ labels.cta.title }}</h2><p>{{ labels.cta.text }}</p>
          <div class="gr-actions"><a class="gr-btn is-light" :href="urls.connect">{{ labels.cta.connect }}</a><button type="button" class="gr-btn is-ghost" @click="explore">{{ labels.cta.explore }}</button></div>
        </section>
      </div>
    </transition>
  </div>
</template>

<script>
const ICONS = { x: 'bi-twitter-x' };

export default {
  name: 'GrowthReport',
  props: {
    initial: { type: Object, required: true },
    labels: { type: Object, required: true },
    locale: { type: String, default: 'en' },
    urls: { type: Object, required: true },
  },
  data() {
    return { state: this.initial, url: this.initial.phase === 'failed' ? this.initial.submitted || '' : '', busy: false, message: '', timer: null, errors: 0, drawn: false };
  },
  computed: {
    d() { return this.state.data || {}; },
    business() { return this.d.business || {}; },
    score() { return this.d.score; },
    arc() { const length = 2 * Math.PI * 52; return this.drawn && this.score ? length * (1 - this.score.value / 100) : length; },
    stages() { return this.state.stages.length ? this.state.stages : Object.keys(this.labels.stages).map((key) => ({ key, status: 'pending', reason: null })); },
    doneCount() { return this.stages.filter((s) => !['pending', 'processing'].includes(s.status)).length; },
    found() {
      const d = this.d;
      const l = this.labels.progress;
      const list = [];
      if (d.business) list.push({ key: 'name', label: l.name, value: d.business.name });
      if (d.website) list.push({ key: 'pages', label: l.pages, value: d.website.pages.length });
      if (d.seo) list.push({ key: 'seo', label: l.seo, value: `${d.seo.score}/100` });
      if (d.social) list.push({ key: 'profiles', label: l.profiles, value: d.social.map((p) => this.labels.platforms[p.platform]).filter((p, i, all) => all.indexOf(p) === i).join(' · ') || l.none });
      if (d.products) list.push({ key: 'products', label: l.products, value: d.products.map((p) => p.name).join(' · ') || l.none });
      return list;
    },
    facts() {
      const b = this.business;
      const ai = this.d.ai || {};
      const contact = [...(b.phones || []), ...(b.emails || []), ...(b.whatsapp ? ['WhatsApp'] : [])].join(' · ');
      return [
        { key: 'industry', value: ai.industry || b.type, ai: !!ai.industry }, { key: 'audience', value: ai.audience, ai: true }, { key: 'market', value: ai.market, ai: true },
        { key: 'positioning', value: ai.positioning, ai: true }, { key: 'location', value: b.location || b.area }, { key: 'contact', value: contact },
      ].filter((fact) => fact.value);
    },
    issues() { return this.d.seo.checks.filter((c) => c.status === 'fail' || c.status === 'warning'); },
    passed() { return this.d.seo.checks.filter((c) => c.status === 'pass'); },
    speed() {
      const p = this.d.pagespeed || {};
      if (p.score !== undefined) return String(p.score);
      return ['pending', 'processing'].includes(p.status) ? this.labels.seo.speed_pending : null;
    },
  },
  mounted() {
    this.draw();
    if (this.state.phase === 'ready') this.start(null);
    else if (this.state.pending) this.poll(1500);
    document.addEventListener('visibilitychange', this.onVisible);
  },
  beforeDestroy() {
    clearTimeout(this.timer);
    document.removeEventListener('visibilitychange', this.onVisible);
  },
  methods: {
    fill(text, values) { return Object.keys(values).reduce((t, k) => t.replace(`:${k}`, values[k]), text); },
    icon(platform) { return ICONS[platform] || `bi-${platform}`; },
    draw() { if (this.state.phase === 'report') setTimeout(() => { this.drawn = true; }, 120); },
    apply(state) {
      if (!state) return;
      this.state = state;
      if (state.phase === 'failed') this.url = state.submitted || '';
      this.draw();
      if (state.pending) this.poll(state.phase === 'running' ? 1800 : 5000);
    },
    async request(url, body) {
      const token = document.querySelector('meta[name="csrf-token"]');
      // Some servers keep a status answer open while they continue the analysis: don't wait, ask again.
      const abort = new AbortController();
      const limit = setTimeout(() => abort.abort(), body ? 30000 : 6000);
      const response = await fetch(url, {
        signal: abort.signal,
        method: body ? 'POST' : 'GET', credentials: 'same-origin', body: body ? JSON.stringify(body) : undefined,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token ? token.content : '' },
      });
      const data = await response.json().catch((e) => { if (abort.signal.aborted) throw e; return {}; });
      clearTimeout(limit);
      return { ok: response.ok, status: response.status, data };
    },
    async start(url) {
      if (this.busy) return;
      this.busy = true;
      this.message = '';
      try {
        const { ok, data } = await this.request(this.urls.start, { url });
        if (data.state) this.apply(data.state);
        if (!ok) this.message = data.state && data.state.error ? '' : data.message || this.labels.intro.failed_request;
        else window.scrollTo({ top: 0 });
      } catch (e) { this.message = this.labels.intro.failed_request; }
      this.busy = false;
    },
    retry() { if (this.state.phase === 'ready') this.start(null); else { this.message = ''; this.poll(0); } },
    poll(wait) {
      clearTimeout(this.timer);
      this.timer = setTimeout(async () => {
        if (document.hidden) return; // onVisible continues
        try {
          const { ok, status, data } = await this.request(this.urls.status);
          if (status === 401 || status === 419) { window.location.reload(); return; }
          if (!ok) throw new Error(String(status));
          this.errors = 0;
          this.message = '';
          this.apply(data.state);
        } catch (e) {
          if (e && e.name === 'AbortError' && this.errors < 5) { this.errors += 1; this.poll(300); return; }
          this.errors += 1;
          if (this.errors > 1) this.message = this.labels.progress.reconnecting;
          this.poll(Math.min(30000, 2000 * 2 ** this.errors));
        }
      }, wait);
    },
    onVisible() { if (!document.hidden && this.state.pending) this.poll(0); },
    explore() {
      const target = document.getElementById('gr-overview');
      if (!target) return;
      target.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
      target.focus({ preventScroll: true });
    },
  },
};
</script>
