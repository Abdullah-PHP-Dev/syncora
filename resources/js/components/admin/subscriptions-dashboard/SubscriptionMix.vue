<template>
  <section class="sd-card sd-plan-card">
    <div class="sd-section-header"><div><span class="sd-eyebrow">{{ ar ? 'قاعدة العملاء' : 'CUSTOMER BASE' }}</span><h2>{{ ar ? 'توزيع الاشتراكات' : 'Subscription mix' }}</h2></div><span class="sd-chip">{{ plans.length }} {{ ar ? 'باقات' : 'plans' }}</span></div>
    <div class="sd-mix-body">
      <div class="sd-donut-wrap"><apex-chart :options="options" :label="ar ? 'الاشتراكات النشطة حسب الباقة' : 'Active subscriptions by plan'" /><div class="sd-donut-center"><strong>{{ active.toLocaleString(ar ? 'ar' : 'en') }}</strong><span>{{ ar ? 'اشتراك نشط' : 'active subscriptions' }}</span></div></div>
      <div class="sd-plan-legend"><div v-for="(plan, index) in plans" :key="plan.id"><span class="sd-color-dot" :style="{background:colors[index % colors.length]}"></span><span>{{ plan.name }}<em v-if="plan.is_free" class="sd-free-tag">{{ ar ? 'مجاني' : 'Free' }}</em></span><strong>{{ plan.active.toLocaleString(ar ? 'ar' : 'en') }}</strong><small>{{ share(plan) }}%</small></div><p v-if="!plans.length" class="sd-muted">{{ ar ? 'لا توجد اشتراكات بعد.' : 'No subscriptions yet.' }}</p></div>
    </div>
    <details class="sd-details"><summary>{{ ar ? 'عرض النشط والمنتهي' : 'View active & expired breakdown' }}</summary><div class="sd-table"><table><thead><tr><th>{{ ar ? 'الباقة' : 'Plan' }}</th><th>{{ ar ? 'نشط' : 'Active' }}</th><th>{{ ar ? 'منتهي' : 'Expired' }}</th></tr></thead><tbody><tr v-for="plan in plans" :key="plan.id"><td>{{ plan.name }}</td><td>{{ plan.active.toLocaleString() }}</td><td>{{ plan.expired.toLocaleString() }}</td></tr></tbody></table></div></details>
  </section>
</template>
<script>
import ApexChart from './ApexChart.vue';
export default {
  components: { ApexChart },
  props: { plans: Array, ar: Boolean },
  data() { return { colors: ['#6258e8', '#23baa5', '#f2b34b', '#80a1f5', '#c086e8', '#ef8699', '#9babc3', '#447887'] }; },
  computed: {
    active() { return this.plans.reduce((sum, p) => sum + p.active, 0); },
    options() {
      const empty = !this.active;
      return {
        chart: { type: 'donut', height: 220, fontFamily: 'inherit', animations: { enabled: !window.matchMedia('(prefers-reduced-motion: reduce)').matches } },
        colors: empty ? ['#edf0f6'] : this.colors,
        series: empty ? [1] : this.plans.map(p => p.active),
        labels: empty ? ['—'] : this.plans.map(p => p.name),
        legend: { show: false }, dataLabels: { enabled: false },
        stroke: { width: 4, colors: ['#fff'] },
        plotOptions: { pie: { donut: { size: '78%', labels: { show: false } } } },
        tooltip: { enabled: !empty },
      };
    },
  },
  methods: { share(p) { return this.active ? Math.round(p.active / this.active * 100) : 0; } },
};
</script>
