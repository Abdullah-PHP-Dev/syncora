<template>
  <section class="sd-card sd-recent-card">
    <div class="sd-section-header"><div><span class="sd-eyebrow">{{ ar ? 'آخر النشاط' : 'LATEST ACTIVITY' }}</span><h2>{{ ar ? 'أحدث المشتركين' : 'Recent subscribers' }}</h2></div><span class="sd-chip">{{ ar ? 'مدفوع ومجاني' : 'Paid & free' }}</span></div>
    <ul v-if="items.length" class="sd-recent-list">
      <li v-for="item in items" :key="item.key" class="sd-recent-item">
        <span class="sd-recent-avatar" :class="'sd-recent-'+item.type" aria-hidden="true">{{ initial(item) }}</span>
        <div class="sd-recent-copy"><strong>{{ item.name || item.email || '—' }}</strong><small>{{ item.email }}<template v-if="item.plan"> · {{ item.plan }}</template><template v-if="item.cycle"> · {{ cycle(item.cycle) }}</template></small></div>
        <div class="sd-recent-meta"><span class="sd-recent-badge" :class="'sd-recent-'+item.type">{{ item.type==='paid' ? (ar ? 'مدفوع' : 'Paid') : (ar ? 'مجاني' : 'Free') }}</span><strong v-if="item.type==='paid'"><riyal-icon />{{ money(item.amount) }}</strong><time :datetime="item.created_at">{{ when(item.created_at) }}</time></div>
      </li>
    </ul>
    <p v-else class="sd-muted">{{ ar ? 'لا يوجد مشتركون بعد.' : 'No subscribers yet.' }}</p>
  </section>
</template>
<script>
export default {
  props: { items: Array, ar: Boolean },
  methods: {
    initial(item) { return String(item.name || item.email || '?').trim().charAt(0).toUpperCase(); },
    cycle(value) { return value === 'yearly' ? (this.ar ? 'سنوي' : 'Yearly') : (this.ar ? 'شهري' : 'Monthly'); },
    money(value) { return new Intl.NumberFormat(this.ar ? 'ar' : 'en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value) || 0); },
    when(value) { return new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Riyadh' }).format(new Date(value)); },
  },
};
</script>
