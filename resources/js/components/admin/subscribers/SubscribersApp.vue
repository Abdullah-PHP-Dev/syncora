<template>
  <div class="sb-page" :dir="ar ? 'rtl' : 'ltr'">
    <!-- Detail: loaded in place, the URL does not change. -->
    <div v-if="detail.open" ref="detail" class="sb-detail" :aria-busy="detail.loading" @click="detailClick">
      <button v-if="detail.loading || detail.error" type="button" class="sb-back" @click="closeDetail"><i class="bx bx-arrow-back"></i> {{ t('All subscribers', 'كل المشتركين') }}</button>
      <div v-if="detail.loading" class="sb-card sb-loading"><span class="sb-spinner" aria-hidden="true"></span>{{ t('Loading subscriber…', 'جار تحميل المشترك…') }}</div>
      <div v-else-if="detail.error" class="sb-card sb-error" role="alert">{{ detail.error }} <button type="button" class="sb-btn" @click="openDetail(detail.id)">{{ t('Try again', 'حاول مجدداً') }}</button></div>
      <div v-else v-html="detail.html"></div>
    </div>

    <div v-show="!detail.open">
      <header class="sb-header">
        <div><span class="sb-eyebrow">SOCIALEAZ / {{ t('Customers', 'العملاء') }}</span><h1>{{ t('Subscribers', 'المشتركون') }}</h1><p>{{ t('Every seller on the platform, their plan and how they use Socialeaz. Select a subscriber to see everything about them.', 'جميع البائعين على المنصة وباقاتهم واستخدامهم. اختر مشتركاً لعرض كل تفاصيله.') }}</p></div>
        <div v-if="summary" class="sb-chip"><i class="bx bx-wallet"></i> {{ t('Lifetime subscription revenue', 'إجمالي إيراد الاشتراكات') }}: <strong>SAR {{ money(summary.revenue) }}</strong> <span class="sb-muted">({{ t('excl. VAT', 'بدون الضريبة') }})</span></div>
      </header>

      <div v-if="summary" class="sb-stats">
        <button v-for="tile in tiles" :key="tile.key || 'all'" type="button" class="sb-stat" :class="['sb-tone-' + tile.tone, { 'is-current': filters.status === tile.key }]" :aria-pressed="filters.status === tile.key" @click="setStatus(tile.key)">
          <div class="sb-stat-top"><span class="sb-stat-icon"><i class="bx" :class="tile.icon"></i></span><small v-if="tile.key && summary.total">{{ Math.round(tile.value / summary.total * 100) }}%</small></div>
          <span class="sb-stat-label">{{ tile.label }}</span><strong>{{ number(tile.value) }}</strong><small>{{ tile.note }}</small>
        </button>
      </div>

      <section class="sb-card">
        <form class="sb-filters" @submit.prevent="reload(1)">
          <label class="sb-field"><span>{{ t('Search', 'بحث') }}</span><input v-model="filters.search" type="search" :placeholder="t('Name, email or mobile', 'الاسم أو البريد أو الجوال')" @input="debouncedSearch"></label>
          <label class="sb-field"><span>{{ t('Plan', 'الباقة') }}</span><select v-model="filters.plan" @change="reload(1)"><option value="">{{ t('All plans', 'كل الباقات') }}</option><option v-for="plan in plans" :key="plan.id" :value="String(plan.id)">{{ plan.name }}</option><option value="none">{{ t('No plan', 'بدون باقة') }}</option></select></label>
          <label class="sb-field"><span>{{ t('Status', 'الحالة') }}</span><select v-model="filters.status" @change="reload(1)"><option :value="null">{{ t('All statuses', 'كل الحالات') }}</option><option v-for="(label, key) in statusLabels" :key="key" :value="key">{{ label }}</option></select></label>
          <label class="sb-field"><span>{{ t('Sort by', 'ترتيب حسب') }}</span><select v-model="filters.sort" @change="reload(1)"><option v-for="option in sorts" :key="option.key" :value="option.key">{{ option.label }}</option></select></label>
          <div class="sb-field sb-date-range"><span>{{ t('Date', 'التاريخ') }}</span><div class="sb-date-inputs"><select v-model="filters.date_field" :aria-label="t('Date to filter by', 'التاريخ المستخدم للتصفية')" @change="dateChanged"><option v-for="field in dateFields" :key="field.key" :value="field.key">{{ field.label }}</option></select><input v-model="filters.from" type="date" :max="filters.to || undefined" :aria-label="t('From', 'من')" @change="dateChanged"><span aria-hidden="true">–</span><input v-model="filters.to" type="date" :min="filters.from || undefined" :aria-label="t('To', 'إلى')" @change="dateChanged"></div><div class="sb-date-presets"><button v-for="preset in presets" :key="preset.key" type="button" :class="{ 'is-active': activePreset === preset.key }" @click="applyPreset(preset)">{{ preset.label }}</button></div></div>
          <div class="sb-filter-actions"><button v-if="hasFilters" type="button" class="sb-btn" @click="clearFilters">{{ t('Clear', 'مسح') }}</button></div>
        </form>

        <div class="sb-card-head"><h2>{{ number(pagination.total) }} {{ t('subscribers', 'مشترك') }}</h2><span v-if="loading" class="sb-muted" role="status"><span class="sb-spinner" aria-hidden="true"></span> {{ t('Updating…', 'جار التحديث…') }}</span><span v-else-if="pagination.total" class="sb-muted">{{ pagination.from }}–{{ pagination.to }}</span></div>
        <div v-if="error" class="sb-error" role="alert">{{ error }} <button type="button" class="sb-btn" @click="reload()">{{ t('Try again', 'حاول مجدداً') }}</button></div>
        <div class="sb-table-wrap" :class="{ 'is-loading': loading }">
          <table class="sb-table">
            <thead><tr><th>{{ t('Subscriber', 'المشترك') }}</th><th>{{ t('Plan', 'الباقة') }}</th><th>{{ t('Status', 'الحالة') }}</th><th>{{ t('Renews / expires', 'التجديد / الانتهاء') }}</th><th>{{ t('Total paid', 'إجمالي المدفوع') }}</th><th>{{ t('Accounts', 'الحسابات') }}</th><th>{{ t('Posts', 'المنشورات') }}</th><th>{{ t('Joined', 'الانضمام') }}</th><th><span class="visually-hidden">{{ t('Open', 'فتح') }}</span></th></tr></thead>
            <tbody>
              <tr v-for="item in items" :key="item.id" class="sb-row" tabindex="0" @click="openDetail(item.id)" @keydown.enter="openDetail(item.id)">
                <td><div class="sb-person"><span class="sb-avatar">{{ initial(item) }}</span><div><strong class="sb-person-name">{{ item.name || '—' }}</strong><small>{{ item.email }}<template v-if="item.mobile"> · {{ item.mobile }}</template></small></div></div></td>
                <td><span v-if="item.plan" class="sb-plan">{{ item.plan }} <small v-if="item.status !== 'trial'">· {{ item.cycle === 'yearly' ? t('Yearly', 'سنوي') : t('Monthly', 'شهري') }}</small></span><span v-else class="sb-muted">—</span></td>
                <td><span class="sb-pill" :class="'sb-pill-' + item.status">{{ statusLabels[item.status] }}</span></td>
                <td class="sb-term"><template v-if="item.end_date">{{ date(item.end_date) }}<small :class="item.days_left < 0 ? 'is-over' : (item.days_left <= 7 ? 'is-soon' : '')">{{ daysText(item.days_left) }}</small></template><span v-else class="sb-muted">—</span></td>
                <td class="sb-num sb-term">SAR {{ money(item.total_paid) }}<small v-if="item.last_paid_at">{{ t('Last paid', 'آخر دفعة') }} {{ date(item.last_paid_at) }}</small></td>
                <td class="sb-num">{{ number(item.accounts) }}</td>
                <td class="sb-num">{{ number(item.posts) }}</td>
                <td class="sb-term">{{ date(item.joined_at) }}<small>{{ item.last_seen_at ? t('Seen', 'آخر ظهور') + ' ' + ago(item.last_seen_at) : ago(item.joined_at) }}</small></td>
                <td><span class="sb-open" aria-hidden="true"><i class="bx" :class="ar ? 'bx-chevron-left' : 'bx-chevron-right'"></i></span></td>
              </tr>
              <tr v-if="!items.length && !loading"><td colspan="9"><div class="sb-empty"><i class="bx bx-search-alt"></i>{{ t('No subscribers match these filters.', 'لا يوجد مشتركون مطابقون.') }}</div></td></tr>
            </tbody>
          </table>
        </div>
        <nav v-if="pagination.pages > 1" class="sb-pager" :aria-label="t('Pages', 'الصفحات')">
          <button type="button" class="sb-btn" :disabled="pagination.page <= 1 || loading" @click="reload(pagination.page - 1)"><i class="bx" :class="ar ? 'bx-chevron-right' : 'bx-chevron-left'"></i> {{ t('Previous', 'السابق') }}</button>
          <span class="sb-muted">{{ t('Page', 'صفحة') }} {{ pagination.page }} / {{ pagination.pages }}</span>
          <button type="button" class="sb-btn" :disabled="pagination.page >= pagination.pages || loading" @click="reload(pagination.page + 1)">{{ t('Next', 'التالي') }} <i class="bx" :class="ar ? 'bx-chevron-left' : 'bx-chevron-right'"></i></button>
        </nav>
      </section>
    </div>
  </div>
</template>
<script>
export default {
  props: { endpoint: String, panelEndpoint: String, locale: String },
  data() {
    return {
      filters: { search: '', plan: '', status: null, sort: 'newest', date_field: 'joined', from: '', to: '' },
      summary: null, plans: [], items: [], pagination: { page: 1, pages: 1, total: 0, from: null, to: null },
      loading: false, error: '', requestId: 0,
      detail: { open: false, id: null, html: '', loading: false, error: '' }, scrollY: 0,
    };
  },
  computed: {
    ar() { return this.locale === 'ar'; },
    statusLabels() { return { active: this.t('Paid & active', 'مدفوع ونشط'), trial: this.t('Free trial', 'تجربة مجانية'), expired: this.t('Expired', 'منتهي'), none: this.t('No plan', 'بدون باقة') }; },
    sorts() { return [{ key: 'newest', label: this.t('Join date: newest first', 'تاريخ الانضمام: الأحدث أولاً') }, { key: 'oldest', label: this.t('Join date: oldest first', 'تاريخ الانضمام: الأقدم أولاً') }, { key: 'expiring', label: this.t('Expiry date: soonest first', 'تاريخ الانتهاء: الأقرب أولاً') }, { key: 'expires_latest', label: this.t('Expiry date: latest first', 'تاريخ الانتهاء: الأبعد أولاً') }, { key: 'last_payment', label: this.t('Last payment date', 'تاريخ آخر دفعة') }, { key: 'top_paying', label: this.t('Top paying', 'الأعلى دفعاً') }, { key: 'name', label: this.t('Name', 'الاسم') }]; },
    hasFilters() { return !!(this.filters.search || this.filters.plan || this.filters.status || this.filters.from || this.filters.to || this.filters.sort !== 'newest'); },
    dateFields() { return [{ key: 'joined', label: this.t('Joined', 'تاريخ الانضمام') }, { key: 'expires', label: this.t('Renews / expires', 'التجديد / الانتهاء') }, { key: 'paid', label: this.t('Paid', 'تاريخ الدفع') }]; },
    presets() {
      const today = new Date(); const day = n => { const d = new Date(today); d.setDate(d.getDate() + n); return this.iso(d); };
      const future = this.filters.date_field === 'expires';
      return [
        { key: 'today', label: this.t('Today', 'اليوم'), range: () => [day(0), day(0)] },
        { key: '7', label: future ? this.t('Next 7 days', 'الأيام 7 القادمة') : this.t('Last 7 days', 'آخر 7 أيام'), range: () => future ? [day(0), day(7)] : [day(-6), day(0)] },
        { key: '30', label: future ? this.t('Next 30 days', 'الأيام 30 القادمة') : this.t('Last 30 days', 'آخر 30 يوماً'), range: () => future ? [day(0), day(30)] : [day(-29), day(0)] },
        { key: 'month', label: this.t('This month', 'هذا الشهر'), range: () => [this.iso(new Date(today.getFullYear(), today.getMonth(), 1)), this.iso(new Date(today.getFullYear(), today.getMonth() + 1, 0))] },
        { key: 'year', label: this.t('This year', 'هذه السنة'), range: () => [today.getFullYear() + '-01-01', today.getFullYear() + '-12-31'] },
      ];
    },
    activePreset() { const p = this.presets.find(p => { const [f, t] = p.range(); return f === this.filters.from && t === this.filters.to; }); return p ? p.key : null; },
    tiles() {
      const s = this.summary;
      return [
        { key: null, label: this.t('All subscribers', 'كل المشتركين'), value: s.total, icon: 'bx-group', tone: 'violet', note: this.number(s.new_this_month) + ' ' + this.t('new this month', 'جدد هذا الشهر') },
        { key: 'active', label: this.statusLabels.active, value: s.paid, icon: 'bx-crown', tone: 'teal', note: this.number(s.expiring_soon) + ' ' + this.t('expire within 7 days', 'تنتهي خلال 7 أيام') },
        { key: 'trial', label: this.statusLabels.trial, value: s.trial, icon: 'bx-gift', tone: 'amber', note: this.t('On the free plan', 'على الباقة المجانية') },
        { key: 'expired', label: this.statusLabels.expired, value: s.expired, icon: 'bx-time-five', tone: 'rose', note: this.t('Plan ended or cancelled', 'انتهت الباقة أو أُلغيت') },
        { key: 'none', label: this.statusLabels.none, value: s.none, icon: 'bx-user-x', tone: 'slate', note: this.t('Never subscribed', 'لم يشترك قط') },
      ];
    },
  },
  mounted() {
    this.onKey = e => { if (e.key === 'Escape' && this.detail.open) this.closeDetail(); };
    document.addEventListener('keydown', this.onKey);
    this.reload(1);
  },
  beforeDestroy() { document.removeEventListener('keydown', this.onKey); clearTimeout(this.searchTimer); if (this.abort) this.abort.abort(); },
  methods: {
    t(en, ar) { return this.ar ? ar : en; },
    number(value) { return Number(value || 0).toLocaleString(this.ar ? 'ar' : 'en'); },
    money(value) { return new Intl.NumberFormat(this.ar ? 'ar' : 'en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value) || 0); },
    date(value) { return value ? new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(value.length === 10 ? value + 'T00:00:00' : value)) : '—'; },
    ago(value) {
      const seconds = (new Date(value).getTime() - Date.now()) / 1000;
      const units = [['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60]];
      const [unit, size] = units.find(([, s]) => Math.abs(seconds) >= s) || ['second', 1];
      return new Intl.RelativeTimeFormat(this.ar ? 'ar' : 'en', { numeric: 'auto' }).format(Math.round(seconds / size), unit);
    },
    daysText(days) { if (days === 0) return this.t('Today', 'اليوم'); return days < 0 ? this.t(Math.abs(days) + ' days ago', 'منذ ' + Math.abs(days) + ' يوم') : this.t('in ' + days + ' days', 'خلال ' + days + ' يوم'); },
    initial(item) { return String(item.name || item.email || '?').trim().charAt(0).toUpperCase(); },
    setStatus(status) { this.filters.status = this.filters.status === status ? null : status; this.reload(1); },
    clearFilters() { this.filters = { search: '', plan: '', status: null, sort: 'newest', date_field: 'joined', from: '', to: '' }; this.reload(1); },
    dateChanged() { if (this.filters.from && this.filters.to && this.filters.from > this.filters.to) [this.filters.from, this.filters.to] = [this.filters.to, this.filters.from]; this.reload(1); },
    applyPreset(preset) { const [from, to] = preset.range(); this.filters.from = from; this.filters.to = to; this.reload(1); },
    iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); },
    debouncedSearch() { clearTimeout(this.searchTimer); this.searchTimer = setTimeout(() => this.reload(1), 350); },
    async reload(page) {
      const id = ++this.requestId;
      if (this.abort) this.abort.abort();
      this.abort = new AbortController();
      this.loading = true; this.error = '';
      const params = { page: page || this.pagination.page, sort: this.filters.sort };
      if (this.filters.from || this.filters.to) params.date_field = this.filters.date_field;
      ['search', 'plan', 'status', 'from', 'to'].forEach(key => { if (this.filters[key]) params[key] = this.filters[key]; });
      try {
        const { data } = await window.axios.get(this.endpoint, { params, signal: this.abort.signal, headers: { Accept: 'application/json' } });
        if (id !== this.requestId) return;
        Object.assign(this, { summary: data.summary, plans: data.plans, items: data.items, pagination: data.pagination });
      } catch (e) {
        if (id === this.requestId && !window.axios.isCancel(e)) this.error = this.t('Could not load subscribers.', 'تعذر تحميل المشتركين.');
      } finally { if (id === this.requestId) this.loading = false; }
    },
    async openDetail(id) {
      if (!this.detail.open) this.scrollY = window.scrollY;
      this.detail = { open: true, id, html: '', loading: true, error: '' };
      window.scrollTo({ top: 0 });
      try {
        const { data } = await window.axios.get(this.panelEndpoint.replace('__ID__', id), { headers: { Accept: 'text/html' }, responseType: 'text' });
        if (this.detail.id === id) this.detail = { ...this.detail, html: data, loading: false };
      } catch (e) {
        if (this.detail.id === id) this.detail = { ...this.detail, loading: false, error: this.t('Could not load this subscriber.', 'تعذر تحميل هذا المشترك.') };
      }
    },
    closeDetail() {
      this.detail = { open: false, id: null, html: '', loading: false, error: '' };
      this.$nextTick(() => window.scrollTo({ top: this.scrollY }));
    },
    detailClick(event) { if (event.target.closest('[data-sb-back]')) this.closeDetail(); },
  },
};
</script>
