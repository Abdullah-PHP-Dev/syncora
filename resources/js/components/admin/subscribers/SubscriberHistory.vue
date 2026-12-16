<template>
  <div class="sp-history" :aria-busy="loading">
    <div class="sp-history-bar">
      <div class="ov-period-tabs" role="group" :aria-label="t('Show events', 'عرض الأحداث')">
        <button v-for="f in filters" :key="f.key" type="button" :class="{ 'is-active': type === f.key }" :aria-pressed="type === f.key" @click="setType(f.key)">{{ f.label }}<span class="sp-count">{{ number(counts[f.key || 'all'] || 0) }}</span></button>
      </div>
      <span v-if="loading" class="sp-range-status" role="status"><i class="bx bx-loader-alt bx-spin" aria-hidden="true"></i></span>
    </div>

    <p v-if="error" class="sp-range-error" role="alert">{{ error }} <a href="#" @click.prevent="load(page)">{{ t('Try again', 'حاول مجدداً') }}</a></p>

    <div class="ov-table-scroll sp-table" :class="{ 'is-loading': loading }">
      <table>
        <thead><tr><th>{{ t('Date', 'التاريخ') }}</th><th>{{ t('Event', 'الحدث') }}</th><th>{{ t('Details', 'التفاصيل') }}</th><th class="sp-num">{{ t('Amount', 'المبلغ') }}</th><th>{{ t('Status', 'الحالة') }}</th></tr></thead>
        <tbody>
          <tr v-for="row in rows" :key="row.id">
            <td>{{ shortDate(row.at) }}<small>{{ time(row.at) }}</small></td>
            <td><div class="sp-event"><span class="sp-event-icon" :class="'sp-tone-' + row.tone"><i class="bx" :class="row.icon"></i></span><a v-if="row.url" :href="row.url">{{ row.title }}</a><span v-else>{{ row.title }}</span></div></td>
            <td class="sp-details">{{ row.meta.join(' · ') || '—' }}<small v-if="row.reason" class="sp-reason">{{ row.reason }}</small></td>
            <td class="sp-num"><template v-if="row.amount !== null"><b><riyal-icon />{{ money(row.amount) }}</b></template><template v-else-if="row.free">{{ t('Free', 'مجاني') }}</template><template v-else>—</template></td>
            <td><span v-if="row.pill" class="sp-status" :class="'sp-status-' + row.pill.tone">{{ row.pill.label }}</span><span v-else class="sp-muted">—</span></td>
          </tr>
        </tbody>
      </table>
      <div v-if="!loading && !rows.length" class="ov-empty"><i class="bx bx-history"></i>{{ t('Nothing here yet.', 'لا يوجد شيء بعد.') }}</div>
    </div>

    <div v-if="pagination.total" class="sp-pager">
      <span>{{ t('Showing', 'عرض') }} {{ number(pagination.from) }}–{{ number(pagination.to) }} {{ t('of', 'من') }} {{ number(pagination.total) }}</span>
      <div>
        <button type="button" class="btn btn-sm btn-outline-primary" :disabled="loading || pagination.page <= 1" @click="load(pagination.page - 1)"><i class="bx" :class="ar ? 'bx-chevron-right' : 'bx-chevron-left'"></i> {{ t('Previous', 'السابق') }}</button>
        <span class="sp-page-no">{{ number(pagination.page) }} / {{ number(pagination.pages) }}</span>
        <button type="button" class="btn btn-sm btn-outline-primary" :disabled="loading || pagination.page >= pagination.pages" @click="load(pagination.page + 1)">{{ t('Next', 'التالي') }} <i class="bx" :class="ar ? 'bx-chevron-left' : 'bx-chevron-right'"></i></button>
      </div>
    </div>
  </div>
</template>
<script>
import eventText from './eventText';

export default {
  mixins: [eventText],
  props: { endpoint: String, ar: Boolean },
  data() { return { type: '', page: 1, items: [], counts: {}, pagination: { page: 1, pages: 1, total: 0, from: 0, to: 0 }, loading: false, error: '', request: 0 }; },
  computed: {
    filters() {
      return [
        { key: '', label: this.t('All', 'الكل') },
        { key: 'payment', label: this.t('Payments', 'المدفوعات') },
        { key: 'plan', label: this.t('Plan', 'الباقة') },
        { key: 'connection', label: this.t('Connections', 'الاتصالات') },
        { key: 'support', label: this.t('Support', 'الدعم') },
      ];
    },
    rows() { return this.items.map((e, i) => this.describe({ event: e, children: null, id: this.page + ':' + i })); },
  },
  mounted() { this.load(1); },
  methods: {
    setType(key) { if (this.type !== key) { this.type = key; this.load(1); } },
    async load(page) {
      const id = ++this.request; this.loading = true; this.error = '';
      try {
        const { data } = await window.axios.get(this.endpoint, { params: { type: this.type || undefined, page }, headers: { Accept: 'application/json' } });
        if (id !== this.request) return;
        this.items = data.items; this.counts = data.counts; this.pagination = data.pagination; this.page = data.pagination.page;
        this.$emit('total', data.counts.all || 0);
      } catch (e) {
        if (id === this.request) this.error = this.t('Could not load the history.', 'تعذر تحميل السجل.');
      } finally { if (id === this.request) this.loading = false; }
    },
  },
};
</script>
