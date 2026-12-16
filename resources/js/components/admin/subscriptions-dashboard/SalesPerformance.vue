<template>
  <section class="sd-card sd-sales-card" :aria-busy="loading">
    <div class="sd-sales-top-row">
      <div class="sd-sales-heading"><span class="sd-eyebrow">{{ ar ? 'المشهد العام' : 'THE BIG PICTURE' }}</span><h2>{{ title }}</h2><p class="sd-muted">{{ subtitle }}</p></div>
      <div class="sd-sales-top-controls">
        <div class="sd-sales-explorer-controls">
          <div class="sd-view-tabs" role="group" :aria-label="ar ? 'نوع البيانات' : 'Measure'"><button v-for="item in modes" :key="item.key" type="button" :class="{'is-active':mode===item.key}" :aria-pressed="mode===item.key" @click="setMode(item.key)">{{ item.label }}</button></div>
          <div class="sd-view-tabs" role="group" :aria-label="ar ? 'عرض الفترة' : 'Time view'"><button v-for="item in views" :key="item.key" type="button" :class="{'is-active':view===item.key}" :aria-pressed="view===item.key" @click="setView(item.key)">{{ item.label }}</button></div>
          <span v-if="view==='yearly'" class="sd-chip">{{ finance.year }}</span>
          <label v-else class="sd-chart-date"><span class="sr-only">{{ ar ? 'تاريخ الرسم البياني' : 'Chart date' }}</span><input v-if="view==='monthly'" type="month" :value="date.slice(0,7)" :min="finance.year+'-01'" :max="finance.today.slice(0,7)" @change="setMonth($event.target.value)"><input v-else type="date" :value="date" :min="finance.year+'-01-01'" :max="finance.today" @change="setDate($event.target.value)"></label>
        </div>
      </div>
    </div>
    <div v-if="error" class="sd-chart-error" role="alert">{{ error }} <button type="button" @click="load">{{ ar ? 'حاول مجدداً' : 'Retry' }}</button></div>
    <div class="sd-explorer-period"><span>{{ rangeLabel }}</span><small v-if="loading" role="status">{{ ar ? 'جار تحديث الرسم…' : 'Updating chart…' }}</small><small v-else>{{ allSelected ? (ar ? 'جميع السلاسل' : 'All series') : (ar ? 'السلاسل المحددة' : 'Selected series') }}</small></div>
    <div class="sd-sales-headline"><div><span>{{ summaryLabel }}</span><strong><riyal-icon v-if="mode==='revenue'" class="sd-headline-riyal" /><animated-number :value="currentTotal" :ar="ar" :integer="mode==='signups'" /></strong></div></div>
    <apex-chart :options="options" :label="title" />
    <p v-if="!activeStreams.length" class="sd-chart-empty" role="status">{{ ar ? 'اختر سلسلة واحدة على الأقل لعرض الرسم.' : 'Select at least one series to show the chart.' }}</p>
    <div class="sd-revenue-streams sd-streams-2">
      <button v-for="stream in streams" :key="stream.key" type="button" class="sd-stream-toggle" :class="{'sd-stream-muted':!selected.includes(stream.key)}" :aria-pressed="selected.includes(stream.key)" @click="toggle(stream.key)">
        <span class="sd-color-dot" :style="{background:stream.color}"></span><span>{{ stream.label }}</span>
        <strong><riyal-icon v-if="mode==='revenue'" /><animated-number :value="selected.includes(stream.key)?Number(chart.current[stream.key]||0):0" :ar="ar" :integer="mode==='signups'" /></strong>
        <small>{{ share(stream.key) }}% {{ mode==='revenue' ? (ar ? 'من الإيراد' : 'of revenue') : (ar ? 'من التسجيلات' : 'of sign-ups') }}</small>
      </button>
    </div>
    <p v-if="chart.view==='weekly'" class="sd-chart-note">{{ ar ? 'الأسابيع تبدأ يوم الأحد.' : 'Weeks start on Sunday.' }}</p>
  </section>
</template>
<script>
import { riyalHtml } from '../shared/riyal';
import ApexChart from './ApexChart.vue';
import AnimatedNumber from './AnimatedNumber.vue';
const STREAMS = {
  revenue: [{ key: 'monthly', en: 'Monthly plans', ar: 'الباقات الشهرية', color: '#6855ed' }, { key: 'yearly', en: 'Yearly plans', ar: 'الباقات السنوية', color: '#24b5a5' }],
  signups: [{ key: 'paid', en: 'Paid subscriptions', ar: 'اشتراكات مدفوعة', color: '#6855ed' }, { key: 'free', en: 'New free users', ar: 'مستخدمون مجانيون جدد', color: '#f2ae48' }],
};
export default {
  components: { ApexChart, AnimatedNumber },
  props: { finance: Object, endpoint: String, ar: Boolean, revision: String },
  data() { return { mode: 'revenue', view: 'monthly', date: this.finance.today, selected: ['monthly', 'yearly'], result: null, loading: false, error: '', requestId: 0 }; },
  computed: {
    modes() { return [{ key: 'revenue', label: this.ar ? 'الإيراد' : 'Revenue' }, { key: 'signups', label: this.ar ? 'التسجيلات' : 'Sign-ups' }]; },
    views() { return [{ key: 'yearly', label: this.ar ? 'سنوي' : 'Yearly' }, { key: 'monthly', label: this.ar ? 'شهري' : 'Monthly' }, { key: 'weekly', label: this.ar ? 'أسبوعي' : 'Weekly' }, { key: 'daily', label: this.ar ? 'يومي' : 'Daily' }]; },
    streams() { return STREAMS[this.mode].map(s => ({ key: s.key, label: this.ar ? s.ar : s.en, color: s.color })); },
    activeStreams() { return this.streams.filter(s => this.selected.includes(s.key)); },
    allSelected() { return this.activeStreams.length === this.streams.length; },
    chart() {
      if (this.result) return this.result;
      return { view: 'yearly', start: this.finance.year + '-01-01', end: this.finance.year + '-12-31', current: this.finance.ytd,
        buckets: this.finance.monthly.map((current, i) => ({ date: this.finance.year + '-' + String(i + 1).padStart(2, '0') + '-01 00:00:00', current })) };
    },
    title() {
      const revenue = { yearly: ['Annual subscription revenue', 'إيراد الاشتراكات السنوي'], monthly: ['Monthly subscription revenue', 'إيراد الاشتراكات الشهري'], weekly: ['Weekly subscription revenue', 'إيراد الاشتراكات الأسبوعي'], daily: ['Daily subscription revenue', 'إيراد الاشتراكات اليومي'] };
      const signups = { yearly: ['Annual sign-ups', 'التسجيلات السنوية'], monthly: ['Monthly sign-ups', 'التسجيلات الشهرية'], weekly: ['Weekly sign-ups', 'التسجيلات الأسبوعية'], daily: ['Daily sign-ups', 'التسجيلات اليومية'] };
      return (this.mode === 'revenue' ? revenue : signups)[this.chart.view][this.ar ? 1 : 0];
    },
    subtitle() {
      return this.mode === 'revenue'
        ? (this.ar ? 'المدفوعات المكتملة للاشتراكات. جميع المبالغ بدون ضريبة.' : 'Completed subscription payments. All amounts exclude VAT.')
        : (this.ar ? 'الاشتراكات المدفوعة مقابل المستخدمين المجانيين الجدد.' : 'Paid subscriptions against new free users.');
    },
    summaryLabel() {
      if (this.mode === 'signups') return this.chart.view === 'yearly' ? (this.ar ? 'التسجيلات منذ بداية العام' : 'Year-to-date sign-ups') : (this.ar ? 'تسجيلات الفترة' : 'Period sign-ups');
      return this.chart.view === 'yearly' ? (this.ar ? 'الإيراد منذ بداية العام' : 'Year-to-date net revenue') : (this.ar ? 'صافي إيراد الفترة' : 'Period net revenue');
    },
    rangeLabel() { return this.chart.view === 'daily' ? this.formatDate(this.chart.start, { year: 'numeric', month: 'short', day: 'numeric' }) : this.formatDate(this.chart.start, { month: 'short', day: 'numeric' }) + ' – ' + this.formatDate(this.chart.end, { year: 'numeric', month: 'short', day: 'numeric' }); },
    labels() { return this.chart.buckets.map(b => this.formatDate(b.date, this.chart.view === 'yearly' ? { month: 'short' } : this.chart.view === 'daily' ? { hour: '2-digit', hour12: false } : this.chart.view === 'weekly' ? { weekday: 'short', day: 'numeric' } : { day: 'numeric' })); },
    currentTotal() { return this.selected.reduce((total, key) => total + Number((this.chart.current || {})[key] || 0), 0); },
    options() {
      const compact = value => new Intl.NumberFormat(this.ar ? 'ar' : 'en', { notation: 'compact', maximumFractionDigits: 1 }).format(value);
      const format = value => this.mode === 'revenue' ? riyalHtml(this.money(value)) : Number(value || 0).toLocaleString(this.ar ? 'ar' : 'en');
      return {
        chart: { type: 'bar', height: 300, toolbar: { show: false }, fontFamily: 'inherit', foreColor: '#929db0', animations: { enabled: !window.matchMedia('(prefers-reduced-motion: reduce)').matches, speed: 600 } },
        colors: this.activeStreams.map(s => s.color),
        series: this.activeStreams.map(s => ({ name: s.label, data: this.chart.buckets.map(b => b.current ? Number(b.current[s.key] || 0) : null) })),
        xaxis: { categories: this.labels, axisBorder: { show: false }, axisTicks: { show: false } },
        yaxis: { min: 0, forceNiceScale: true, labels: { formatter: value => compact(value) } },
        plotOptions: { bar: { borderRadius: 3, borderRadiusApplication: 'end', columnWidth: '55%', dataLabels: { position: 'top' } } },
        dataLabels: { enabled: true, offsetY: -16, style: { fontSize: '9px', fontWeight: 500, colors: this.activeStreams.map(s => s.color) }, formatter: value => Number(value) > 0 ? compact(value) : '' },
        grid: { borderColor: '#edf0f6', strokeDashArray: 4, padding: { left: 8, right: 8 } },
        legend: { show: false }, tooltip: { shared: true, intersect: false, y: { formatter: format } },
        noData: { text: '' },
      };
    },
  },
  watch: { revision() { this.load(); } },
  mounted() { this.load(); },
  beforeDestroy() { this.requestId++; if (this.abort) this.abort.abort(); },
  methods: {
    toggle(key) { this.selected = this.selected.includes(key) ? this.selected.filter(k => k !== key) : this.streams.filter(s => s.key === key || this.selected.includes(s.key)).map(s => s.key); },
    setMode(mode) { if (this.mode === mode) return; this.mode = mode; this.selected = STREAMS[mode].map(s => s.key); },
    formatDate(value, options) { const local = value.length === 10 ? value + 'T00:00:00' : value.replace(' ', 'T'); return new Intl.DateTimeFormat(this.ar ? 'ar' : 'en', options).format(new Date(local)); },
    money(value) { return new Intl.NumberFormat(this.ar ? 'ar' : 'en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value) || 0); },
    share(key) { return this.selected.includes(key) && this.currentTotal ? Math.round(Number(this.chart.current[key] || 0) / this.currentTotal * 100) : 0; },
    setView(view) { if (this.view === view) return; this.view = view; this.load(); },
    setMonth(value) { if (!value) return; this.date = value === this.finance.today.slice(0, 7) ? this.finance.today : value + '-01'; this.load(); },
    setDate(value) { if (!value) return; this.date = value; this.load(); },
    async load() {
      const id = ++this.requestId;
      if (this.abort) this.abort.abort();
      this.abort = new AbortController();
      this.loading = true; this.error = '';
      try {
        const response = await window.axios.get(this.endpoint, { params: { view: this.view, date: this.date }, signal: this.abort.signal, headers: { Accept: 'application/json' } });
        if (id === this.requestId) this.result = response.data;
      } catch (e) {
        if (id === this.requestId && !window.axios.isCancel(e)) this.error = this.ar ? 'تعذر تحديث الرسم. البيانات السابقة ما زالت معروضة.' : 'Could not update the chart. Previous data is still displayed.';
      } finally { if (id === this.requestId) this.loading = false; }
    },
  },
};
</script>
