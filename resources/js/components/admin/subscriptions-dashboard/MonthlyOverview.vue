<template>
  <section class="sd-card sd-monthly-overview">
    <div class="sd-finance-toolbar"><div><span class="sd-eyebrow">{{ ar ? 'مؤشرات الاشتراكات' : 'SUBSCRIPTION PERFORMANCE' }}</span><h2>{{ ar ? 'نظرة شهرية' : 'Monthly Overview' }}</h2></div><label class="sd-period-picker"><span>{{ ar ? 'الفترة' : 'Period' }}</span><select :value="finance.month" :disabled="loading" @change="$emit('month-change', Number($event.target.value))"><option v-for="(month,index) in months.slice(0,finance.current_month)" :key="index" :value="index+1">{{ month }} {{ finance.year }}</option></select></label></div>
    <div class="sd-period-context"><span class="sd-status-dot"></span>{{ finance.is_mtd ? (ar ? 'الشهر حتى اليوم' : 'Month to date') : (ar ? 'الشهر بالكامل' : 'Full month') }}<span>·</span>{{ ar ? 'مقارنة مع نفس الفترة من' : 'Compared with the same period in' }} {{ finance.year - 1 }}<small>{{ finance.period_end }} / {{ finance.previous_period_end }}</small></div>
    <div class="sd-finance-metrics">
      <article v-for="card in cards" :key="card.key" class="sd-finance-metric" :class="['sd-tone-'+card.tone, {'sd-finance-featured':card.key==='revenue'}]">
        <div class="sd-finance-metric-head"><span class="sd-metric-icon" aria-hidden="true">{{ card.icon }}</span><span class="sd-finance-unit"><riyal-icon v-if="card.money" /><template v-else>#</template></span></div>
        <h3>{{ card.label }}</h3>
        <strong class="sd-finance-value" :title="value(card, finance.current[card.key])"><animated-number :value="Number(finance.current[card.key])" :ar="ar" :compact="card.money" :integer="!card.money" /></strong>
        <div class="sd-comparison"><span class="sd-delta" :class="deltaClass(card.key)">{{ delta(card.key) }}</span></div>
        <div class="sd-finance-baseline"><span>{{ finance.year - 1 }}</span><strong :title="value(card, finance.previous[card.key])">{{ card.money ? compact(finance.previous[card.key]) : Number(finance.previous[card.key]).toLocaleString(ar ? 'ar' : 'en') }}</strong></div>
      </article>
    </div>
  </section>
</template>
<script>
import AnimatedNumber from './AnimatedNumber.vue';
export default {
  components: { AnimatedNumber },
  props: { finance: Object, ar: Boolean, loading: Boolean },
  computed: {
    months() { return Array.from({ length: 12 }, (_, i) => new Intl.DateTimeFormat(this.ar ? 'ar' : 'en', { month: 'short' }).format(new Date(2020, i, 1))); },
    cards() {
      const ar = this.ar;
      return [
        { key: 'revenue', label: ar ? 'صافي الإيراد' : 'Net revenue', icon: '↗', tone: 'violet', money: true },
        { key: 'vat', label: ar ? 'ضريبة القيمة المضافة' : 'Total VAT', icon: '%', tone: 'slate', money: true },
        { key: 'paid', label: ar ? 'اشتراكات مدفوعة' : 'Paid subscriptions', icon: '◉', tone: 'blue', money: false },
        { key: 'monthly', label: ar ? 'الباقات الشهرية' : 'Monthly plans', icon: '▣', tone: 'teal', money: true },
        { key: 'yearly', label: ar ? 'الباقات السنوية' : 'Yearly plans', icon: '◇', tone: 'rose', money: true },
        { key: 'free', label: ar ? 'مستخدمون مجانيون جدد' : 'New free users', icon: '✧', tone: 'amber', money: false },
      ];
    },
  },
  methods: {
    compact(value) { return new Intl.NumberFormat(this.ar ? 'ar' : 'en', { notation: 'compact', maximumFractionDigits: 1 }).format(Number(value) || 0); },
    value(card, value) { return card.money ? 'SAR ' + new Intl.NumberFormat(this.ar ? 'ar' : 'en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value) || 0) : String(value); },
    delta(key) { const c = this.finance.comparison[key]; return c.percent === null ? '—' : (c.difference > 0 ? '↗ +' : c.difference < 0 ? '↘ ' : '') + c.percent.toLocaleString(this.ar ? 'ar' : 'en') + '%'; },
    deltaClass(key) { const c = this.finance.comparison[key]; if (c.percent === null || key === 'vat') return 'is-neutral'; return c.difference >= 0 ? 'is-up' : 'is-down'; },
  },
};
</script>
