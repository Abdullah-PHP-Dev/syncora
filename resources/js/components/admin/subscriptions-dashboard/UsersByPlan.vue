<template>
  <section class="sd-card sd-users-plan-card">
    <div class="sd-section-header"><div><span class="sd-eyebrow">{{ ar ? 'المستخدمون المسجلون' : 'REGISTERED USERS' }}</span><h2>{{ ar ? 'المستخدمون حسب الباقة' : 'Users by plan' }}</h2></div><span class="sd-chip">{{ total.toLocaleString(locale) }} {{ ar ? 'مستخدم' : 'users' }}</span></div>
    <p class="sd-muted sd-users-plan-note">{{ ar ? 'الباقة الحالية لكل حساب بائع. لا تشمل حسابات الفريق ومساحات العمل الفرعية.' : 'Each seller account’s current plan. Team and sub-workspace accounts are not included.' }}</p>
    <div class="sd-users-plan-grid">
      <article v-for="(plan, index) in plans" :key="plan.id" class="sd-users-plan" :style="{'--plan-color': plan.id === 0 ? '#9babc3' : colors[index % colors.length]}">
        <div class="sd-users-plan-head"><span class="sd-color-dot"></span><strong>{{ plan.name }}</strong><em v-if="plan.is_free" class="sd-free-tag">{{ ar ? 'مجاني' : 'Free' }}</em><small v-else-if="plan.price"><riyal-icon />{{ Number(plan.price).toLocaleString(locale) }}</small></div>
        <div class="sd-users-plan-total"><strong>{{ plan.users.toLocaleString(locale) }}</strong><span>{{ share(plan) }}%</span></div>
        <div class="sd-progress"><span :style="{width: share(plan) + '%'}"></span></div>
        <dl class="sd-users-plan-stats">
          <div><dt>{{ ar ? 'نشط' : 'Active' }}</dt><dd>{{ plan.active.toLocaleString(locale) }}</dd></div>
          <div><dt>{{ ar ? 'منتهي' : 'Expired' }}</dt><dd>{{ plan.expired.toLocaleString(locale) }}</dd></div>
          <div><dt>{{ ar ? 'جدد هذا الشهر' : 'New this month' }}</dt><dd>{{ plan.new_this_month.toLocaleString(locale) }}</dd></div>
        </dl>
      </article>
    </div>
  </section>
</template>
<script>
export default {
  props: { plans: Array, ar: Boolean },
  data() { return { colors: ['#6258e8', '#23baa5', '#f2b34b', '#80a1f5', '#c086e8', '#ef8699', '#447887'] }; },
  computed: {
    locale() { return this.ar ? 'ar' : 'en'; },
    total() { return this.plans.reduce((sum, p) => sum + p.users, 0); },
  },
  methods: { share(p) { return this.total ? Math.round(p.users / this.total * 100) : 0; } },
};
</script>
