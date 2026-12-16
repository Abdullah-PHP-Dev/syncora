<template>
  <div class="sp-history" :aria-busy="loading">
    <p v-if="error" class="sp-range-error" role="alert">{{ error }} <a href="#" @click.prevent="load(page)">{{ t('Try again', 'حاول مجدداً') }}</a></p>
    <div class="ov-table-scroll sp-table" :class="{ 'is-loading': loading }">
      <table>
        <thead><tr><th>{{ t('Date', 'التاريخ') }}</th><th>{{ t('Changed by', 'بواسطة') }}</th><th>{{ t('Plan', 'الباقة') }}</th><th>{{ t('Expiry date', 'تاريخ الانتهاء') }}</th><th>{{ t('Reason', 'السبب') }}</th><th>{{ t('Verified', 'التحقق') }}</th></tr></thead>
        <tbody>
          <tr v-for="row in items" :key="row.id">
            <td>{{ date(row.at) }}<small>{{ time(row.at) }}</small></td>
            <td><b>{{ row.by ? row.by.name : t('Unknown', 'غير معروف') }}</b><small v-if="row.by">{{ row.by.email }}</small></td>
            <td><change-pair :from="row.old.plan" :to="row.new.plan" :ar="ar" /></td>
            <td><change-pair :from="day(row.old.end_date)" :to="day(row.new.end_date)" :ar="ar" /></td>
            <td class="sp-details">{{ row.reason || '—' }}</td>
            <td><span v-if="row.verified" class="sp-status sp-status-completed"><i class="bx bx-check-shield"></i> {{ t('Email code', 'رمز البريد') }}</span><span v-else class="sp-muted">—</span></td>
          </tr>
        </tbody>
      </table>
      <div v-if="!loading && !items.length" class="ov-empty"><i class="bx bx-shield-quarter"></i>{{ t('No admin changes yet. Changes to the plan or expiry date will be listed here.', 'لا توجد تغييرات بعد. ستظهر هنا تغييرات الباقة أو تاريخ الانتهاء.') }}</div>
    </div>
    <div v-if="pagination.pages > 1" class="sp-pager">
      <span>{{ t('Showing', 'عرض') }} {{ pagination.from }}–{{ pagination.to }} {{ t('of', 'من') }} {{ pagination.total }}</span>
      <div>
        <button type="button" class="btn btn-sm btn-outline-primary" :disabled="loading || pagination.page <= 1" @click="load(pagination.page - 1)">{{ t('Previous', 'السابق') }}</button>
        <span class="sp-page-no">{{ pagination.page }} / {{ pagination.pages }}</span>
        <button type="button" class="btn btn-sm btn-outline-primary" :disabled="loading || pagination.page >= pagination.pages" @click="load(pagination.page + 1)">{{ t('Next', 'التالي') }}</button>
      </div>
    </div>
  </div>
</template>
<script>
const ChangePair = {
  props: { from: String, to: String, ar: Boolean },
  render(h) {
    if ((this.from || '') === (this.to || '')) return h('span', { class: 'sp-muted' }, (this.to || '—') + ' · ' + (this.ar ? 'بدون تغيير' : 'unchanged'));
    return h('span', { class: 'sp-change' }, [h('s', this.from || '—'), h('i', { class: 'bx ' + (this.ar ? 'bx-left-arrow-alt' : 'bx-right-arrow-alt') }), h('b', this.to || '—')]);
  },
};

export default {
  components: { ChangePair },
  props: { endpoint: String, ar: Boolean },
  data() { return { items: [], page: 1, pagination: { page: 1, pages: 1, total: 0, from: 0, to: 0 }, loading: false, error: '', request: 0 }; },
  mounted() { this.load(1); },
  methods: {
    t(en, ar) { return this.ar ? ar : en; },
    fmt(v, o) { return new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', o).format(new Date(v.length === 10 ? v + 'T00:00:00' : v)); },
    date(v) { return v ? this.fmt(v, { day: '2-digit', month: 'short', year: 'numeric' }) : '—'; },
    day(v) { return v ? this.date(v) : null; },
    time(v) { return v ? this.fmt(v, { hour: '2-digit', minute: '2-digit' }) : ''; },
    async load(page) {
      const id = ++this.request; this.loading = true; this.error = '';
      try {
        const { data } = await window.axios.get(this.endpoint, { params: { page }, headers: { Accept: 'application/json' } });
        if (id !== this.request) return;
        this.items = data.items; this.pagination = data.pagination; this.page = data.pagination.page;
        this.$emit('total', data.pagination.total);
      } catch (e) {
        if (id === this.request) this.error = this.t('Could not load the change log.', 'تعذر تحميل سجل التغييرات.');
      } finally { if (id === this.request) this.loading = false; }
    },
  },
};
</script>
