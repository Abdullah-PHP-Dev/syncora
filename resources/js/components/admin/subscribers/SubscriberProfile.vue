<template>
  <div class="sb-page sp-page" :dir="ar ? 'rtl' : 'ltr'" :aria-busy="loading">
    <a class="sb-back" :href="backUrl"><i class="bx bx-arrow-back"></i> {{ t('All subscribers', 'كل المشتركين') }}</a>

    <div v-if="error" class="sb-error" role="alert">{{ error }} <button type="button" class="sb-btn" @click="load">{{ t('Try again', 'حاول مجدداً') }}</button></div>
    <div v-else-if="!p" class="sp-skeleton"><div class="sp-sk sp-sk-hero"></div><div class="sp-sk-row"><div class="sp-sk"></div><div class="sp-sk"></div><div class="sp-sk"></div><div class="sp-sk"></div></div><div class="sp-sk sp-sk-body"></div></div>

    <template v-else>
      <!-- Hero -->
      <section class="sp-hero" :class="'sp-hero-' + p.status">
        <div class="sp-hero-main">
          <span class="sp-avatar">{{ initial }}</span>
          <div class="sp-hero-copy">
            <span class="sb-eyebrow">{{ t('Subscriber', 'مشترك') }} #{{ p.subscriber.id }}</span>
            <div class="sp-title"><h1>{{ p.subscriber.name || p.subscriber.email }}</h1><span class="sb-pill sb-pill-lg" :class="'sb-pill-' + p.status">{{ statusLabel }}</span><span v-if="!p.subscriber.is_active" class="sb-pill sb-pill-expired">{{ t('Account disabled', 'الحساب معطل') }}</span></div>
            <div class="sp-meta">
              <a :href="'mailto:' + p.subscriber.email"><i class="bx bx-envelope"></i>{{ p.subscriber.email }}<i v-if="p.subscriber.verified" class="bx bxs-badge-check sp-verified" :title="t('Email verified', 'البريد موثق')"></i></a>
              <a v-if="p.subscriber.mobile" :href="'tel:' + p.subscriber.mobile"><i class="bx bx-phone"></i>{{ p.subscriber.mobile }}</a>
              <span><i class="bx bx-calendar"></i>{{ t('Member for', 'عضو منذ') }} {{ duration(p.subscriber.member_days) }}</span>
              <span v-if="p.subscriber.last_seen_at"><i class="bx bx-time-five"></i>{{ t('Last seen', 'آخر ظهور') }} {{ ago(p.subscriber.last_seen_at) }}</span>
            </div>
          </div>
          <div class="sp-hero-actions">
            <a class="sb-btn" :href="'mailto:' + p.subscriber.email"><i class="bx bx-envelope"></i> {{ t('Email', 'بريد') }}</a>
            <a v-if="p.subscriber.mobile" class="sb-btn" :href="'https://wa.me/' + p.subscriber.mobile.replace(/\D/g, '')" target="_blank" rel="noopener noreferrer"><i class="bx bxl-whatsapp"></i> WhatsApp</a>
            <button type="button" class="sb-btn" :disabled="loading" :title="t('Refresh', 'تحديث')" @click="load"><i class="bx bx-refresh" :class="{ 'bx-spin': loading }"></i></button>
          </div>
        </div>
        <div class="sp-kpis">
          <div><span>{{ t('Lifetime value', 'القيمة الإجمالية') }}</span><strong>SAR {{ money(p.billing.total_paid) }}</strong><small>{{ number(p.billing.payments) }} {{ t('payments', 'دفعات') }}</small></div>
          <div><span>{{ t('Current plan', 'الباقة الحالية') }}</span><strong>{{ p.plan ? p.plan.name : t('None', 'لا يوجد') }}</strong><small>{{ planNote }}</small></div>
          <div><span>{{ t('Connected accounts', 'الحسابات المتصلة') }}</span><strong>{{ number(p.usage.accounts) }}</strong><small>{{ brokenAccounts ? number(brokenAccounts) + ' ' + t('need reconnecting', 'تحتاج إعادة ربط') : t('All healthy', 'كلها سليمة') }}</small></div>
          <div><span>{{ t('Posts', 'المنشورات') }}</span><strong>{{ number(p.usage.posts) }}</strong><small>{{ number(p.usage.published) }} {{ t('published', 'منشور') }} · {{ number(p.usage.scheduled) }} {{ t('scheduled', 'مجدول') }}</small></div>
          <div class="sp-kpi-health"><span>{{ t('Health', 'الصحة') }}</span><strong :class="healthClass">{{ p.health.score }}<small>/100</small></strong><small>{{ healthLabel }}</small></div>
        </div>
      </section>

      <!-- Tabs: switch in place, the URL does not change -->
      <nav class="sp-tabs" role="tablist" :aria-label="t('Subscriber sections', 'أقسام المشترك')">
        <button v-for="item in tabs" :key="item.key" type="button" role="tab" :aria-selected="tab === item.key" :class="{ 'is-active': tab === item.key }" @click="tab = item.key"><i class="bx" :class="item.icon"></i>{{ item.label }}<span v-if="item.count !== undefined" class="sp-tab-count">{{ item.count }}</span></button>
      </nav>

      <!-- Overview -->
      <div v-if="tab === 'overview'" class="sp-grid" role="tabpanel">
        <div class="sp-col">
          <section class="sb-card sb-plan-hero">
            <div class="sb-card-head"><div><span class="sb-eyebrow">{{ t('Subscription', 'الاشتراك') }}</span><div class="sb-plan-name">{{ p.plan ? p.plan.name : t('No plan', 'بدون باقة') }}</div></div><span v-if="p.plan" class="sb-chip">{{ p.plan.cycle }}</span></div>
            <template v-if="p.plan">
              <div class="sp-term"><span>{{ date(p.plan.start) }}</span><span class="sp-term-left" :class="termClass">{{ planNote }}</span><span>{{ date(p.plan.end) }}</span></div>
              <div class="sb-progress"><span :style="{ width: termUsed + '%' }"></span></div>
              <div class="sb-plan-grid">
                <div class="sb-kv"><span>{{ t('Price', 'السعر') }}</span><strong>{{ p.plan.is_free ? t('Free', 'مجاني') : (p.plan.price !== null ? 'SAR ' + money(p.plan.price) : '—') }}</strong></div>
                <div class="sb-kv"><span>{{ t('Auto-renew', 'التجديد التلقائي') }}</span><strong>{{ p.plan.auto_renew ? t('On', 'مفعل') : t('Off', 'متوقف') }}</strong></div>
                <div class="sb-kv"><span>{{ t('Last payment', 'آخر دفعة') }}</span><strong>{{ date(p.billing.last_payment_at) }}</strong></div>
                <div class="sb-kv"><span>{{ t('Failed payments', 'دفعات فاشلة') }}</span><strong>{{ number(p.billing.failed) }}</strong></div>
              </div>
              <p v-if="p.plan.cancelled_at || p.plan.renewal_failed_at" class="sp-warning"><i class="bx bx-error-circle"></i><span v-if="p.plan.cancelled_at">{{ t('Auto-renew cancelled on', 'أُلغي التجديد في') }} {{ date(p.plan.cancelled_at) }}. </span><span v-if="p.plan.renewal_failed_at">{{ t('Last renewal failed on', 'فشل آخر تجديد في') }} {{ date(p.plan.renewal_failed_at) }}.</span></p>
            </template>
            <p v-else class="sb-muted">{{ t('This seller has never subscribed.', 'هذا البائع لم يشترك قط.') }}</p>
          </section>

          <section class="sb-card">
            <div class="sb-card-head"><h2>{{ t('Activity in the last 12 months', 'النشاط خلال 12 شهراً') }}</h2><div class="sp-chart-toggle" role="group"><button v-for="m in chartModes" :key="m.key" type="button" :class="{ 'is-active': chartMode === m.key }" @click="chartMode = m.key">{{ m.label }}</button></div></div>
            <apex-chart :options="chartOptions" :label="t('Monthly activity', 'النشاط الشهري')" />
          </section>

          <section class="sb-card">
            <div class="sb-card-head"><h2>{{ t('Platform usage', 'استخدام المنصة') }}</h2><span class="sb-chip">{{ t('Includes their workspaces', 'يشمل مساحات العمل') }}</span></div>
            <div class="sp-usage">
              <div v-for="u in usageTiles" :key="u.key" class="sp-usage-tile" :class="{ 'is-warn': u.warn }"><span class="sp-usage-icon"><i class="bx" :class="u.icon"></i></span><div><strong>{{ number(u.value) }}</strong><span>{{ u.label }}</span><small v-if="u.note">{{ u.note }}</small></div></div>
            </div>
          </section>
        </div>

        <aside class="sp-col">
          <section class="sb-card">
            <div class="sb-card-head"><h2>{{ t('Health check', 'فحص الحالة') }}</h2><span class="sp-score" :class="healthClass">{{ p.health.score }}</span></div>
            <div class="sp-gauge"><span :class="healthClass" :style="{ width: p.health.score + '%' }"></span></div>
            <ul class="sp-checks"><li v-for="check in p.health.checks" :key="check.key" :class="check.ok ? 'is-ok' : 'is-bad'"><i class="bx" :class="check.ok ? 'bx-check-circle' : 'bx-error-circle'"></i>{{ check.label }}</li></ul>
          </section>

          <section class="sb-card">
            <div class="sb-card-head"><h2>{{ t('Recent events', 'آخر الأحداث') }}</h2><button v-if="p.events.length > 8" type="button" class="sp-link" @click="tab = 'timeline'">{{ t('View all', 'عرض الكل') }}</button></div>
            <timeline :events="p.events.slice(0, 8)" :ar="ar" />
          </section>

          <section class="sb-card">
            <div class="sb-card-head"><h2>{{ t('Profile', 'الملف') }}</h2></div>
            <dl class="sb-dl">
              <dt>{{ t('Business', 'النشاط التجاري') }}</dt><dd>{{ (p.business && p.business.name) || '—' }}</dd>
              <dt>{{ t('Phone', 'الهاتف') }}</dt><dd>{{ (p.business && p.business.phone) || p.subscriber.mobile || '—' }}</dd>
              <dt>{{ t('Joined', 'الانضمام') }}</dt><dd>{{ date(p.subscriber.joined_at) }}</dd>
              <dt>{{ t('Language', 'اللغة') }}</dt><dd>{{ (p.subscriber.language || '—').toUpperCase() }}</dd>
              <dt>{{ t('Time zone', 'المنطقة الزمنية') }}</dt><dd>{{ p.subscriber.timezone || '—' }}</dd>
              <dt>{{ t('Marketing emails', 'رسائل تسويقية') }}</dt><dd>{{ p.subscriber.marketing ? t('Opted in', 'موافق') : t('Not opted in', 'غير موافق') }}</dd>
            </dl>
          </section>
        </aside>
      </div>

      <!-- Payments -->
      <section v-else-if="tab === 'payments'" class="sb-card" role="tabpanel">
        <div class="sp-usage sp-usage-4">
          <div class="sp-usage-tile"><span class="sp-usage-icon"><i class="bx bx-wallet"></i></span><div><strong>SAR {{ money(p.billing.total_paid) }}</strong><span>{{ t('Total paid (excl. VAT)', 'إجمالي المدفوع بدون ضريبة') }}</span></div></div>
          <div class="sp-usage-tile"><span class="sp-usage-icon"><i class="bx bx-receipt"></i></span><div><strong>SAR {{ money(p.billing.vat) }}</strong><span>{{ t('VAT paid', 'الضريبة المدفوعة') }}</span></div></div>
          <div class="sp-usage-tile"><span class="sp-usage-icon"><i class="bx bx-check-double"></i></span><div><strong>{{ number(p.billing.payments) }}</strong><span>{{ t('Completed payments', 'دفعات مكتملة') }}</span></div></div>
          <div class="sp-usage-tile" :class="{ 'is-warn': p.billing.failed }"><span class="sp-usage-icon"><i class="bx bx-x-circle"></i></span><div><strong>{{ number(p.billing.failed) }}</strong><span>{{ t('Failed payments', 'دفعات فاشلة') }}</span></div></div>
        </div>
        <div class="sp-filter-row"><div class="sp-chart-toggle" role="group"><button v-for="f in paymentFilters" :key="f.key" type="button" :class="{ 'is-active': paymentFilter === f.key }" @click="paymentFilter = f.key">{{ f.label }}</button></div></div>
        <div class="sb-table-wrap">
          <table class="sb-table">
            <thead><tr><th>{{ t('Date', 'التاريخ') }}</th><th>{{ t('Reference', 'المرجع') }}</th><th>{{ t('For', 'مقابل') }}</th><th>{{ t('Method', 'الطريقة') }}</th><th>{{ t('Amount', 'المبلغ') }}</th><th>{{ t('Status', 'الحالة') }}</th></tr></thead>
            <tbody>
              <tr v-for="pay in filteredPayments" :key="pay.number + pay.created_at">
                <td class="sb-term">{{ date(pay.created_at) }}<small>{{ time(pay.created_at) }}</small></td>
                <td>{{ pay.number }}</td>
                <td class="sb-term">{{ pay.plan || cap(pay.category) }}<small v-if="pay.cycle">{{ cap(pay.cycle) }}</small></td>
                <td class="sb-term">{{ cap(pay.gateway || '—') }}<small>{{ pay.method }}</small></td>
                <td class="sb-num sb-term">SAR {{ money(pay.amount) }}<small v-if="pay.discount > 0">{{ t('Discount', 'خصم') }} SAR {{ money(pay.discount) }}</small></td>
                <td><span class="sb-pill" :class="'sb-pill-' + pay.status" :title="pay.remarks || ''">{{ cap(pay.status) }}</span></td>
              </tr>
              <tr v-if="!filteredPayments.length"><td colspan="6"><div class="sb-empty"><i class="bx bx-receipt"></i>{{ t('No payments here.', 'لا توجد دفعات.') }}</div></td></tr>
            </tbody>
          </table>
        </div>
        <template v-if="p.coupons.length">
          <h2 class="sp-subhead">{{ t('Coupons used', 'الكوبونات المستخدمة') }}</h2>
          <ul class="sb-list"><li v-for="c in p.coupons" :key="c.code + c.at"><span class="sb-icon"><i class="bx bx-purchase-tag"></i></span><div class="sb-list-main"><strong>{{ c.code }}</strong><small>{{ t('Saved', 'وفر') }} {{ c.currency }} {{ money(c.discount) }} · {{ date(c.at) }}</small></div><span class="sb-chip">{{ cap(c.status) }}</span></li></ul>
        </template>
      </section>

      <!-- Accounts -->
      <section v-else-if="tab === 'accounts'" role="tabpanel">
        <div v-if="p.accounts.length" class="sp-accounts">
          <article v-for="(a, i) in p.accounts" :key="i" class="sp-account" :class="{ 'is-broken': !a.valid }">
            <div class="sp-account-head"><span class="sp-account-avatar"><img v-if="a.avatar" :src="a.avatar" alt="" loading="lazy" referrerpolicy="no-referrer"><i v-else class="bx" :class="platformIcon(a.platform)"></i><span class="sp-platform"><i class="bx" :class="platformIcon(a.platform)"></i></span></span><div><strong>{{ a.name || a.username || '—' }}</strong><small>{{ cap(a.platform.replace('_', ' ')) }}<template v-if="a.username"> · @{{ a.username.replace(/^@/, '') }}</template></small></div></div>
            <div class="sb-tags"><span class="sb-tag" :class="{ 'is-on': a.posting }">{{ t('Posting', 'النشر') }}</span><span class="sb-tag" :class="{ 'is-on': a.inbox }">{{ t('Inbox', 'الرسائل') }}</span><span class="sb-tag" :class="{ 'is-on': a.ads }">{{ t('Ads', 'الإعلانات') }}</span></div>
            <div class="sp-account-foot"><span class="sb-pill" :class="a.valid ? 'sb-pill-active' : 'sb-pill-expired'">{{ a.valid ? t('Connected', 'متصل') : t('Needs reconnect', 'يحتاج إعادة ربط') }}</span><small>{{ t('Since', 'منذ') }} {{ date(a.connected_at) }}</small></div>
          </article>
        </div>
        <div v-else class="sb-card"><div class="sb-empty"><i class="bx bx-link"></i>{{ t('No social accounts connected.', 'لا توجد حسابات متصلة.') }}</div></div>
      </section>

      <!-- Team & workspaces -->
      <div v-else-if="tab === 'team'" class="sp-grid sp-grid-even" role="tabpanel">
        <section class="sb-card">
          <div class="sb-card-head"><h2>{{ t('Workspaces', 'مساحات العمل') }}</h2><span class="sb-chip">{{ p.workspaces.length }}</span></div>
          <ul v-if="p.workspaces.length" class="sb-list"><li v-for="(w, i) in p.workspaces" :key="i"><span class="sb-icon"><i class="bx bx-briefcase"></i></span><div class="sb-list-main"><strong>{{ w.name }}</strong><small>{{ [w.industry, w.country].filter(Boolean).join(' · ') || t('Created', 'أُنشئت') + ' ' + date(w.created_at) }}</small></div><small class="sb-muted" v-if="w.last_opened_at">{{ t('Opened', 'فُتحت') }} {{ ago(w.last_opened_at) }}</small></li></ul>
          <p v-else class="sb-muted">{{ t('No workspaces yet.', 'لا توجد مساحات عمل.') }}</p>
        </section>
        <section class="sb-card">
          <div class="sb-card-head"><h2>{{ t('Team members', 'أعضاء الفريق') }}</h2><span class="sb-chip">{{ p.team.length }}</span></div>
          <ul v-if="p.team.length" class="sb-list"><li v-for="(m, i) in p.team" :key="i"><span class="sb-icon"><i class="bx bx-user"></i></span><div class="sb-list-main"><strong>{{ m.name || m.email }}</strong><small>{{ m.email }} · {{ cap(m.role || '') }}</small></div><span class="sb-pill" :class="m.joined ? 'sb-pill-active' : 'sb-pill-trial'">{{ m.joined ? t('Joined', 'انضم') : t('Invited', 'مدعو') }}</span></li></ul>
          <p v-else class="sb-muted">{{ t('No team members.', 'لا يوجد أعضاء.') }}</p>
        </section>
      </div>

      <!-- Support -->
      <div v-else-if="tab === 'support'" class="sp-grid sp-grid-even" role="tabpanel">
        <section class="sb-card">
          <div class="sb-card-head"><h2>{{ t('Support tickets', 'تذاكر الدعم') }}</h2><span class="sb-chip">{{ p.tickets.length }}</span></div>
          <ul v-if="p.tickets.length" class="sb-list"><li v-for="tk in p.tickets" :key="tk.id"><span class="sb-icon"><i class="bx bx-support"></i></span><div class="sb-list-main"><strong><a :href="tk.url">{{ tk.subject }}</a></strong><small>{{ tk.number }} · {{ ago(tk.updated_at) }}<template v-if="tk.priority"> · {{ cap(tk.priority) }}</template></small></div><span class="sb-chip">{{ cap(tk.status.replace(/_/g, ' ')) }}</span></li></ul>
          <p v-else class="sb-muted">{{ t('No support tickets.', 'لا توجد تذاكر.') }}</p>
        </section>
        <section class="sb-card">
          <div class="sb-card-head"><h2>{{ t('Sign-in devices', 'أجهزة الدخول') }}</h2><span class="sb-chip">{{ p.devices.length }}</span></div>
          <ul v-if="p.devices.length" class="sb-list"><li v-for="(v, i) in p.devices" :key="i"><span class="sb-icon"><i class="bx bx-devices"></i></span><div class="sb-list-main"><strong>{{ v.label || t('Unknown device', 'جهاز غير معروف') }}</strong><small>{{ t('Last seen', 'آخر ظهور') }} {{ v.last_seen_at ? ago(v.last_seen_at) : '—' }} · {{ t('First seen', 'أول ظهور') }} {{ date(v.first_seen_at) }}</small></div></li></ul>
          <p v-else class="sb-muted">{{ t('No sign-ins recorded.', 'لا توجد عمليات دخول.') }}</p>
        </section>
      </div>

      <!-- Timeline -->
      <section v-else-if="tab === 'timeline'" class="sb-card" role="tabpanel">
        <div class="sb-card-head"><h2>{{ t('Everything that happened', 'كل الأحداث') }}</h2><span class="sb-chip">{{ p.events.length }}</span></div>
        <timeline :events="p.events" :ar="ar" />
      </section>
    </template>
  </div>
</template>
<script>
import ApexChart from '../subscriptions-dashboard/ApexChart.vue';

const Timeline = {
  props: { events: Array, ar: Boolean },
  methods: {
    icon(type) { return { joined: 'bx-user-plus', plan: 'bx-crown', payment_completed: 'bx-check-circle', payment_pending: 'bx-time', payment_rejected: 'bx-x-circle', account: 'bx-link', ticket: 'bx-support', cancelled: 'bx-block' }[type] || 'bx-radio-circle'; },
    when(value) { return new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(value)); },
  },
  template: `<ul v-if="events.length" class="sp-timeline"><li v-for="(e, i) in events" :key="i" :class="'sp-ev-' + e.type"><span class="sp-ev-icon"><i class="bx" :class="icon(e.type)"></i></span><div><strong>{{ e.title }}</strong><small><time :datetime="e.at">{{ when(e.at) }}</time><template v-if="e.detail"> · {{ e.detail }}</template></small></div></li></ul><p v-else class="sb-muted">—</p>`,
};

export default {
  components: { ApexChart, Timeline },
  props: { endpoint: String, backUrl: String, locale: String },
  data() { return { p: null, loading: false, error: '', tab: 'overview', chartMode: 'posts', paymentFilter: 'all' }; },
  computed: {
    ar() { return this.locale === 'ar'; },
    initial() { const s = this.p.subscriber; return String(s.name || s.email || '?').trim().charAt(0).toUpperCase(); },
    statusLabel() { return { active: this.t('Paid & active', 'مدفوع ونشط'), trial: this.t('Free trial', 'تجربة مجانية'), expired: this.t('Expired', 'منتهي'), none: this.t('No plan', 'بدون باقة') }[this.p.status]; },
    brokenAccounts() { return this.p.accounts.filter(a => !a.valid).length; },
    planNote() {
      const plan = this.p.plan;
      if (!plan) return this.t('Never subscribed', 'لم يشترك');
      if (plan.days_left === null) return this.t('No end date', 'بدون تاريخ انتهاء');
      if (plan.days_left < 0) return this.t('Ended ' + Math.abs(plan.days_left) + ' days ago', 'انتهت منذ ' + Math.abs(plan.days_left) + ' يوم');
      return plan.days_left === 0 ? this.t('Ends today', 'تنتهي اليوم') : this.t(plan.days_left + ' days left', 'متبقي ' + plan.days_left + ' يوم');
    },
    termClass() { const d = this.p.plan && this.p.plan.days_left; return d === null ? '' : (d < 0 ? 'is-over' : (d <= 7 ? 'is-soon' : 'is-ok')); },
    termUsed() {
      const plan = this.p.plan; if (!plan || !plan.start || !plan.end) return 0;
      const total = (new Date(plan.end) - new Date(plan.start)) / 86400000; const used = (Date.now() - new Date(plan.start)) / 86400000;
      return Math.max(0, Math.min(100, Math.round(used / Math.max(total, 1) * 100)));
    },
    healthClass() { const s = this.p.health.score; return s >= 70 ? 'is-good' : (s >= 40 ? 'is-fair' : 'is-poor'); },
    healthLabel() { const s = this.p.health.score; return s >= 70 ? this.t('Healthy', 'جيد') : (s >= 40 ? this.t('Needs attention', 'يحتاج متابعة') : this.t('At risk', 'معرض للخطر')); },
    tabs() {
      return [
        { key: 'overview', label: this.t('Overview', 'نظرة عامة'), icon: 'bx-grid-alt' },
        { key: 'payments', label: this.t('Payments', 'المدفوعات'), icon: 'bx-credit-card', count: this.p.payments.length },
        { key: 'accounts', label: this.t('Accounts', 'الحسابات'), icon: 'bx-link', count: this.p.accounts.length },
        { key: 'team', label: this.t('Workspaces & team', 'المساحات والفريق'), icon: 'bx-group', count: this.p.workspaces.length + this.p.team.length },
        { key: 'support', label: this.t('Support', 'الدعم'), icon: 'bx-support', count: this.p.tickets.length },
        { key: 'timeline', label: this.t('Timeline', 'السجل'), icon: 'bx-history', count: this.p.events.length },
      ];
    },
    usageTiles() {
      const u = this.p.usage;
      return [
        { key: 'posts', label: this.t('Posts', 'المنشورات'), value: u.posts, icon: 'bx-edit', note: this.number(u.published) + ' ' + this.t('published', 'منشور') },
        { key: 'scheduled', label: this.t('Scheduled', 'مجدولة'), value: u.scheduled, icon: 'bx-calendar-event' },
        { key: 'failed', label: this.t('Failed posts', 'منشورات فاشلة'), value: u.failed_posts, icon: 'bx-error', warn: u.failed_posts > 0 },
        { key: 'comments', label: this.t('Comments managed', 'تعليقات مُدارة'), value: u.comments, icon: 'bx-message-rounded-dots' },
        { key: 'media', label: this.t('Media files', 'ملفات الوسائط'), value: u.media, icon: 'bx-image' },
        { key: 'ads', label: this.t('Ad campaigns', 'حملات إعلانية'), value: u.ad_campaigns, icon: 'bx-target-lock', note: this.number(u.ads) + ' ' + this.t('ads', 'إعلان') },
        { key: 'email', label: this.t('Email campaigns', 'حملات البريد'), value: u.email_campaigns, icon: 'bx-mail-send', note: this.number(u.email_subscribers) + ' ' + this.t('contacts', 'جهة اتصال') },
        { key: 'crm', label: this.t('CRM contacts', 'جهات CRM'), value: u.crm_contacts, icon: 'bx-id-card' },
      ];
    },
    chartModes() { return [{ key: 'posts', label: this.t('Posts', 'المنشورات') }, { key: 'paid', label: this.t('Payments', 'المدفوعات') }]; },
    chartOptions() {
      const months = this.p.months;
      const labels = months.map(m => new Intl.DateTimeFormat(this.ar ? 'ar' : 'en', { month: 'short' }).format(new Date(m.month + 'T00:00:00')));
      const posts = this.chartMode === 'posts';
      const series = posts
        ? [{ name: this.t('Published', 'منشور'), data: months.map(m => m.published) }, { name: this.t('Other', 'أخرى'), data: months.map(m => Math.max(0, m.posts - m.published - m.failed)) }, { name: this.t('Failed', 'فاشل'), data: months.map(m => m.failed) }]
        : [{ name: this.t('Paid (excl. VAT)', 'المدفوع بدون ضريبة'), data: months.map(m => m.paid) }];
      return {
        chart: { type: 'bar', height: 260, stacked: posts, toolbar: { show: false }, fontFamily: 'inherit', foreColor: '#929db0', animations: { enabled: !window.matchMedia('(prefers-reduced-motion: reduce)').matches } },
        colors: posts ? ['#6558e8', '#b9b1f5', '#ef8699'] : ['#23baa5'],
        series, xaxis: { categories: labels, axisBorder: { show: false }, axisTicks: { show: false } },
        yaxis: { min: 0, forceNiceScale: true, labels: { formatter: v => posts ? Math.round(v) : new Intl.NumberFormat('en', { notation: 'compact' }).format(v) } },
        plotOptions: { bar: { borderRadius: 3, columnWidth: '50%' } }, dataLabels: { enabled: false },
        grid: { borderColor: '#edf0f6', strokeDashArray: 4 }, legend: { show: posts, position: 'top', horizontalAlign: 'right', fontSize: '11px' },
        tooltip: { shared: true, intersect: false, y: { formatter: v => posts ? this.number(v) : 'SAR ' + this.money(v) } },
      };
    },
    paymentFilters() { return [{ key: 'all', label: this.t('All', 'الكل') }, { key: 'completed', label: this.t('Completed', 'مكتملة') }, { key: 'pending', label: this.t('Pending', 'معلقة') }, { key: 'rejected', label: this.t('Failed', 'فاشلة') }]; },
    filteredPayments() { return this.paymentFilter === 'all' ? this.p.payments : this.p.payments.filter(x => x.status === this.paymentFilter); },
  },
  mounted() { this.load(); },
  methods: {
    t(en, ar) { return this.ar ? ar : en; },
    cap(value) { return value ? String(value).charAt(0).toUpperCase() + String(value).slice(1) : ''; },
    number(value) { return Number(value || 0).toLocaleString(this.ar ? 'ar' : 'en'); },
    money(value) { return new Intl.NumberFormat(this.ar ? 'ar' : 'en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value) || 0); },
    date(value) { return value ? new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(value.length === 10 ? value + 'T00:00:00' : value)) : '—'; },
    time(value) { return new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', { hour: '2-digit', minute: '2-digit' }).format(new Date(value)); },
    ago(value) {
      const seconds = (new Date(value).getTime() - Date.now()) / 1000;
      const units = [['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60]];
      const [unit, size] = units.find(([, s]) => Math.abs(seconds) >= s) || ['second', 1];
      return new Intl.RelativeTimeFormat(this.ar ? 'ar' : 'en', { numeric: 'auto' }).format(Math.round(seconds / size), unit);
    },
    duration(days) {
      if (days < 31) return this.t(days + ' days', days + ' يوم');
      if (days < 365) return this.t(Math.floor(days / 30) + ' months', Math.floor(days / 30) + ' شهر');
      return this.t((days / 365).toFixed(1) + ' years', (days / 365).toFixed(1) + ' سنة');
    },
    platformIcon(platform) { return 'bxl-' + ({ x: 'twitter', twitter: 'twitter', google_ads: 'google', google: 'google', meta: 'meta' }[platform] || platform); },
    async load() {
      this.loading = true; this.error = '';
      try {
        const { data } = await window.axios.get(this.endpoint, { headers: { Accept: 'application/json' } });
        this.p = data;
      } catch (e) {
        this.error = this.t('Could not load this subscriber.', 'تعذر تحميل هذا المشترك.');
      } finally { this.loading = false; }
    },
  },
};
</script>
