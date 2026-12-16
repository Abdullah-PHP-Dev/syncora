<template>
  <div class="sp-tl" :class="{ 'sp-tl-compact': compact }">
    <div v-if="!compact" class="sp-tl-toolbar">
      <div class="ov-period-tabs" role="group" :aria-label="t('Show events', 'عرض الأحداث')">
        <button v-for="f in filters" :key="f.key" type="button" :class="{ 'is-active': filter === f.key }" :aria-pressed="filter === f.key" @click="filter = f.key">{{ f.label }}<span class="sp-count">{{ f.count }}</span></button>
      </div>
    </div>

    <div v-if="!compact" class="ov-stream-totals sp-stream-4 sp-tl-summary">
      <div><span><i style="background:#42b9a4"></i>{{ t('Received', 'المستلم') }}</span><strong><riyal-icon />{{ money(summary.received) }}</strong><small>{{ number(summary.completed) }} {{ t('completed · excl. VAT', 'مكتملة · بدون ضريبة') }}</small></div>
      <div><span><i style="background:#efa0bf"></i>{{ t('Failed attempts', 'محاولات فاشلة') }}</span><strong>{{ number(summary.failed) }}</strong><small>{{ summary.failed ? t('Worth', 'بقيمة') + ' ' : t('None recorded', 'لا يوجد') }}<template v-if="summary.failed"><riyal-icon />{{ money(summary.failedAmount) }}</template></small></div>
      <div><span><i style="background:#efa94c"></i>{{ t('Pending', 'معلقة') }}</span><strong>{{ number(summary.pending) }}</strong><small>{{ t('Awaiting the gateway', 'بانتظار بوابة الدفع') }}</small></div>
      <div><span><i style="background:#6855ed"></i>{{ t('Plan changes', 'تغييرات الباقة') }}</span><strong>{{ number(summary.plans) }}</strong><small>{{ t('Purchases and renewals', 'شراء وتجديد') }}</small></div>
    </div>

    <div v-if="!months.length" class="ov-empty"><i class="bx bx-history"></i>{{ t('Nothing here yet.', 'لا يوجد شيء بعد.') }}</div>

    <section v-for="month in months" :key="month.key" class="sp-tl-month">
      <h3 v-if="!compact" class="sp-tl-month-label"><span>{{ month.label }}</span><small>{{ month.items.length }} {{ month.items.length === 1 ? t('event', 'حدث') : t('events', 'أحداث') }}</small></h3>
      <ol class="sp-tl-list">
        <li v-for="item in month.items" :key="item.id" class="sp-tl-item" :class="'sp-tl-' + item.tone">
          <div v-if="!compact" class="sp-tl-when"><template v-if="!item.sameDay"><strong>{{ day(item.at) }}</strong><small>{{ weekday(item.at) }}</small></template></div>
          <span class="sp-tl-dot"><i class="bx" :class="item.icon"></i></span>
          <div class="sp-tl-body">
            <div class="sp-tl-head">
              <div class="sp-tl-title">
                <component :is="item.url ? 'a' : 'strong'" :href="item.url || undefined" class="sp-tl-name">{{ item.title }}</component>
                <span v-if="item.pill" class="sp-status" :class="'sp-status-' + item.pill.tone">{{ item.pill.label }}</span>
              </div>
              <div v-if="item.amount !== null" class="sp-tl-amount" :class="{ 'is-muted': item.amountMuted }"><riyal-icon />{{ money(item.amount) }}<small v-if="item.amountNote">{{ item.amountNote }}</small></div>
              <div v-else-if="item.free" class="sp-tl-amount is-muted">{{ t('Free', 'مجاني') }}</div>
            </div>
            <div class="sp-tl-meta">
              <span v-if="compact">{{ shortDate(item.at) }}</span>
              <span v-else-if="item.showTime">{{ time(item.at) }}</span>
              <span v-for="(m, i) in item.meta" :key="i">{{ m }}</span>
            </div>
            <p v-if="item.reason && !compact" class="sp-tl-reason"><i class="bx bx-info-circle"></i>{{ item.reason }}</p>
            <template v-if="item.children && !compact">
              <button type="button" class="sp-tl-more" :aria-expanded="open[item.id] ? 'true' : 'false'" @click="$set(open, item.id, !open[item.id])">{{ open[item.id] ? t('Hide attempts', 'إخفاء المحاولات') : t('Show all ' + item.children.length + ' attempts', 'عرض كل المحاولات (' + item.children.length + ')') }}<i class="bx" :class="open[item.id] ? 'bx-chevron-up' : 'bx-chevron-down'"></i></button>
              <ul v-if="open[item.id]" class="sp-tl-children">
                <li v-for="c in item.children" :key="c.reference + c.at"><span>{{ time(c.at) }}</span><span>{{ c.reference }}</span><span class="sp-status" :class="'sp-status-' + c.status">{{ statusLabel(c.status) }}</span></li>
              </ul>
            </template>
          </div>
        </li>
      </ol>
    </section>
  </div>
</template>
<script>
import eventText from './eventText';

export default {
  mixins: [eventText],
  props: { events: { type: Array, default: () => [] }, ar: Boolean, compact: Boolean, limit: { type: Number, default: 0 } },
  data() { return { filter: 'all', open: {} }; },
  computed: {
    filters() {
      const count = g => this.events.filter(e => g === 'all' || e.group === g).length;
      return [
        { key: 'all', label: this.t('All', 'الكل') },
        { key: 'payment', label: this.t('Payments', 'المدفوعات') },
        { key: 'plan', label: this.t('Plan', 'الباقة') },
        { key: 'connection', label: this.t('Connections', 'الاتصالات') },
        { key: 'support', label: this.t('Support', 'الدعم') },
      ].map(f => Object.assign(f, { count: count(f.key) }));
    },
    summary() {
      const pays = this.events.filter(e => e.type === 'payment' && e.category !== 'refund');
      const sum = list => list.reduce((n, e) => n + Number(e.amount || 0) - Number(e.vat || 0), 0);
      const done = pays.filter(e => e.status === 'completed'); const failed = pays.filter(e => ['rejected', 'failed'].includes(e.status));
      return { received: sum(done), completed: done.length, failed: failed.length, failedAmount: failed.reduce((n, e) => n + Number(e.amount || 0), 0), pending: pays.filter(e => e.status === 'pending').length, plans: this.events.filter(e => e.type.startsWith('plan_')).length };
    },
    items() {
      const list = this.events.filter(e => this.compact || this.filter === 'all' || e.group === this.filter);
      const out = [];
      list.forEach((e, index) => {
        const key = e.type === 'payment' ? [e.at.slice(0, 10), e.status, e.amount, e.plan].join('|') : null;
        const last = out[out.length - 1];
        if (key && last && last.collapseKey === key) { last.children.push(e); return; }
        out.push({ collapseKey: key, children: key ? [e] : null, event: e, id: index + ':' + e.type + ':' + e.at });
      });
      const built = out.map(row => this.describe(row));
      return this.limit ? built.slice(0, this.limit) : built;
    },
    months() {
      const groups = [];
      this.items.forEach(item => {
        const key = this.compact ? 'all' : item.at.slice(0, 7);
        let g = groups.find(x => x.key === key);
        if (!g) { g = { key, label: this.monthLabel(item.at), items: [] }; groups.push(g); }
        const prev = g.items[g.items.length - 1];
        g.items.push(Object.assign({}, item, { sameDay: !!prev && prev.at.slice(0, 10) === item.at.slice(0, 10) }));
      });
      return groups;
    },
  },
};
</script>
