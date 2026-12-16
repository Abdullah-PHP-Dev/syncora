<template>
  <section class="sd-card sd-daily-subscribers" :aria-busy="loading">
    <div class="sd-finance-toolbar">
      <div><span class="sd-eyebrow">{{ ar ? 'حركة الاشتراكات اليومية' : 'DAILY SUBSCRIBERS' }}</span><h2>{{ ar ? 'المدفوعة والمجانية' : 'Paid & free' }}</h2></div>
      <div class="sd-subscriber-date"><label class="sd-period-picker"><span>{{ ar ? 'التاريخ' : 'Date' }}</span><input type="date" :value="date" :max="today" @change="changeDate($event.target.value)"></label><button type="button" @click="changeDate(today)">{{ ar ? 'اليوم' : 'Today' }}</button></div>
    </div>
    <div v-if="error" class="sd-error" role="alert">{{ error }} <button type="button" @click="load()">{{ ar ? 'حاول مجدداً' : 'Try again' }}</button></div>
    <div v-if="stats" class="sd-subscriber-cards">
      <article v-for="type in ['paid','free']" :key="type" class="sd-finance-metric" :class="['sd-tone-'+(type==='paid'?'violet':'teal'),{'sd-subscriber-expanded':type==='paid' && expanded}]">
        <span class="sd-eyebrow">{{ type==='paid' ? (ar ? 'اشتراكات مدفوعة' : 'Paid subscriptions') : (ar ? 'مستخدمون مجانيون جدد' : 'New free users') }}</span>
        <div v-if="type==='paid' && expanded" id="sd-paid-breakdown" class="sd-subscriber-inline-breakdown">
          <div v-for="term in ['monthly','yearly']" :key="term" class="sd-subscriber-term">
            <span class="sd-subscriber-term-label">{{ term==='monthly' ? (ar ? 'شهري' : 'Monthly') : (ar ? 'سنوي' : 'Yearly') }}</span>
            <div class="sd-subscriber-term-values">
              <div class="sd-subscriber-count"><span>{{ ar ? 'العدد' : 'Count' }}</span><strong><animated-number :value="stats[term]" :ar="ar" integer /></strong></div>
              <div class="sd-subscriber-revenue"><span>{{ ar ? 'المبلغ بدون الضريبة' : 'Amount excl. VAT' }}</span><strong><riyal-icon />{{ money(stats.amounts[term]) }}</strong></div>
            </div>
          </div>
        </div>
        <div v-else class="sd-subscriber-count"><span v-if="type==='paid'">{{ ar ? 'العدد' : 'Count' }}</span><strong class="sd-finance-value"><animated-number :value="stats[type]" :ar="ar" integer /></strong></div>
        <div v-if="type==='paid'" class="sd-subscriber-revenue"><span>{{ ar ? 'المبلغ بدون الضريبة' : 'Amount excl. VAT' }}</span><strong><riyal-icon />{{ money(stats.amounts.total) }}</strong></div>
        <button v-if="type==='paid'" type="button" class="sd-subscriber-detail-toggle" :aria-expanded="expanded ? 'true' : 'false'" aria-controls="sd-paid-breakdown" @click="expanded=!expanded">{{ expanded ? (ar ? 'عرض الإجمالي' : 'Show total') : (ar ? 'عرض التفاصيل' : 'View details') }} <span aria-hidden="true">{{ expanded ? '↙' : '↗' }}</span></button>
      </article>
    </div>
    <p v-else-if="loading" role="status">{{ ar ? 'جار تحميل الاشتراكات…' : 'Loading subscribers…' }}</p>
    <p v-if="stats" class="sd-muted sd-subscriber-basis" aria-live="polite">
      <template v-if="stats.last_subscription_at">{{ ar ? 'آخر اشتراك مدفوع' : 'Last paid subscription' }}: <time :datetime="stats.last_subscription_at">{{ subscriptionTime(stats.last_subscription_at) }}</time></template>
      <template v-else>{{ ar ? 'لا توجد اشتراكات مدفوعة مسجلة لهذا التاريخ.' : 'No paid subscriptions recorded for this date.' }}</template>
    </p>
  </section>
</template>
<script>
import AnimatedNumber from './AnimatedNumber.vue';
export default {
  components: { AnimatedNumber },
  props: { endpoint: String, today: String, revision: String, ar: Boolean },
  data() { return { date: this.today, expanded: false, stats: null, loading: false, error: '', requestId: 0 }; },
  watch: { revision() { this.refresh(); }, today(value, previous) { if (this.date === previous) this.changeDate(value); } },
  mounted() { this.load(); },
  beforeDestroy() { this.requestId++; if (this.abort) this.abort.abort(); },
  methods: {
    subscriptionTime(value) { return new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true, timeZone: 'Asia/Riyadh' }).format(new Date(value)); },
    money(value) { return new Intl.NumberFormat(this.ar ? 'ar' : 'en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value) || 0); },
    refresh() { if (!document.hidden && navigator.onLine !== false && !this.loading) this.load(); },
    changeDate(value) { if (!value || value > this.today) return; this.date = value; this.stats = null; this.load(); },
    async load() {
      const id = ++this.requestId;
      if (this.abort) this.abort.abort();
      this.abort = new AbortController(); this.loading = true; this.error = '';
      try {
        const response = await window.axios.get(this.endpoint, { params: { date: this.date }, signal: this.abort.signal, headers: { Accept: 'application/json' } });
        if (id === this.requestId) this.stats = response.data;
      } catch (e) {
        if (id === this.requestId && !window.axios.isCancel(e)) this.error = this.ar ? 'تعذر تحديث الاشتراكات. حاول مجدداً.' : 'Unable to update subscribers. Try again.';
      } finally { if (id === this.requestId) this.loading = false; }
    },
  },
};
</script>
