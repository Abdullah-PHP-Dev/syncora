<template>
  <main class="sd-dashboard" :dir="ar ? 'rtl' : 'ltr'" :aria-busy="loading">
    <div class="sd-activity-flight" role="status" aria-live="polite" aria-atomic="false">
      <div v-for="notice in notices" :key="notice.id" class="sd-activity-notice" :class="'sd-activity-'+notice.stream">
        <span class="sd-activity-icon" aria-hidden="true">↗</span><strong>+{{ notice.count }}</strong><span>{{ activityLabel(notice.stream, notice.count) }}</span>
      </div>
    </div>
    <header class="sd-header"><div><span class="sd-eyebrow">{{ ar ? 'سوشياليز / مركز الإدارة' : 'SOCIALEAZ / ADMIN WORKSPACE' }}</span><h1>{{ ar ? 'أداء الاشتراكات' : 'Subscription performance' }}</h1><p>{{ ar ? 'الاشتراكات المدفوعة والمستخدمون المجانيون الجدد في مكان واحد.' : 'Paid subscriptions and new free users. Know where your growth stands.' }}</p></div></header>
    <div v-if="error" class="sd-error" role="alert">{{ error }} <button type="button" :disabled="loading" @click="load()">{{ ar ? 'حاول مجدداً' : 'Try again' }}</button></div>
    <p v-if="loading && !snapshot" role="status">{{ ar ? 'جار تحميل بيانات لوحة التحكم…' : 'Loading dashboard data…' }}</p>
    <template v-if="snapshot">
      <div class="sd-status-line"><span class="sd-status-dot" :class="{'sd-status-disconnected':!!syncError}"></span><span>{{ syncError || (ar ? 'يتم التحديث تلقائياً كل دقيقة' : 'Refreshes automatically every minute') }}</span><small>{{ updated }}</small></div>
      <section class="sd-financial">
        <div class="sd-finance-layout">
          <sales-performance :finance="snapshot.finance" :endpoint="chartEndpoint" :revision="snapshot.generated_at" :ar="ar" />
          <section class="sd-monthly-panel">
            <div class="sd-monthly-content">
              <daily-subscribers :endpoint="subscribersEndpoint" :today="snapshot.finance.today" :revision="snapshot.generated_at" :ar="ar" />
              <hr class="sd-summary-divider">
              <monthly-overview :finance="snapshot.finance" :ar="ar" :loading="loading" @month-change="load" />
            </div>
          </section>
        </div>
      </section>
      <users-by-plan :plans="snapshot.users_by_plan || []" :ar="ar" />
      <div class="sd-commerce-row">
        <subscription-mix :plans="snapshot.plans" :ar="ar" />
        <recent-subscribers :items="snapshot.recent" :ar="ar" />
      </div>
    </template>
  </main>
</template>
<script>
import SalesPerformance from './SalesPerformance.vue';
import DailySubscribers from './DailySubscribers.vue';
import MonthlyOverview from './MonthlyOverview.vue';
import SubscriptionMix from './SubscriptionMix.vue';
import RecentSubscribers from './RecentSubscribers.vue';
import UsersByPlan from './UsersByPlan.vue';
const REFRESH_MS = 60000;
export default {
  components: { SalesPerformance, DailySubscribers, MonthlyOverview, SubscriptionMix, RecentSubscribers, UsersByPlan },
  props: { endpoint: String, chartEndpoint: String, subscribersEndpoint: String, locale: String },
  data() { return { snapshot: null, notices: [], sequence: 0, loading: false, error: '', syncError: '', requestId: 0, stopped: false }; },
  computed: {
    ar() { return this.locale === 'ar'; },
    updated() { return new Date(this.snapshot.generated_at).toLocaleString(this.ar ? 'ar' : 'en-GB'); },
  },
  mounted() {
    this.timers = [];
    this.resume = () => { if (this.canRefresh() && this.snapshot) this.load(undefined, true); };
    document.addEventListener('visibilitychange', this.resume);
    window.addEventListener('online', this.resume);
    this.interval = setInterval(() => { if (this.canRefresh() && !this.loading) this.load(undefined, true); }, REFRESH_MS);
    this.load();
  },
  beforeDestroy() {
    this.stopped = true; this.requestId++;
    clearInterval(this.interval);
    this.timers.forEach(clearTimeout);
    if (this.abort) this.abort.abort();
    document.removeEventListener('visibilitychange', this.resume);
    window.removeEventListener('online', this.resume);
  },
  methods: {
    canRefresh() { return !this.stopped && !document.hidden && navigator.onLine !== false; },
    activityLabel(stream, count) {
      const labels = this.ar
        ? { subscriptions: ['اشتراك مدفوع جديد', 'اشتراكات مدفوعة جديدة'], free: ['مستخدم مجاني جديد', 'مستخدمون مجانيون جدد'] }
        : { subscriptions: ['new paid subscription', 'new paid subscriptions'], free: ['new free user', 'new free users'] };
      return labels[stream][count === 1 ? 0 : 1];
    },
    announce(counts, background) {
      const previous = this.snapshot && this.snapshot.activity_counts;
      if (!background || !previous || !counts) return;
      ['subscriptions', 'free'].forEach(stream => {
        const count = Number(counts[stream]) - Number(previous[stream]);
        if (!(count > 0)) return;
        const id = ++this.sequence;
        this.notices = [...this.notices, { id, stream, count }].slice(-6);
        const timer = setTimeout(() => { this.notices = this.notices.filter(n => n.id !== id); }, 4200);
        this.timers.push(timer);
      });
    },
    async load(month, background = false) {
      const id = ++this.requestId;
      if (this.abort) this.abort.abort();
      this.abort = new AbortController();
      this.loading = !background;
      if (!background) this.error = '';
      try {
        const response = await window.axios.get(this.endpoint, {
          params: { month: typeof month === 'number' ? month : (this.snapshot ? this.snapshot.finance.month : undefined) },
          signal: this.abort.signal, headers: { Accept: 'application/json' },
        });
        if (id !== this.requestId) return;
        if (!response.data || !response.data.finance) throw new Error('Invalid dashboard response');
        this.announce(response.data.activity_counts, background);
        this.snapshot = response.data;
        this.error = ''; this.syncError = '';
      } catch (e) {
        if (id !== this.requestId || window.axios.isCancel(e)) return;
        if (e.response && [401, 403, 419].includes(e.response.status)) {
          this.stopped = true;
          this.error = this.ar ? 'انتهت الجلسة أو تغيرت صلاحياتك. أعد تسجيل الدخول.' : 'Your session or access has expired. Please sign in again.';
        } else if (background && this.snapshot) {
          this.syncError = this.ar ? 'تعذر تحميل آخر تحديث.' : 'Could not load the latest update.';
        } else {
          this.error = this.ar ? 'تعذر تحميل البيانات. حاول مجدداً.' : 'Unable to load dashboard data. Try again.';
        }
      } finally {
        if (id === this.requestId) this.loading = false;
      }
    },
  },
};
</script>
<style src="./dashboard.css"></style>
