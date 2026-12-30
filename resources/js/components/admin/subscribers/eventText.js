// Wording, formatting and status tones for subscriber history events (shared by the timeline and history table).
export default {
  methods: {
    t(en, ar) { return this.ar ? ar : en; },
    cap(v) { return v ? String(v).charAt(0).toUpperCase() + String(v).slice(1).replace(/_/g, ' ') : ''; },
    number(v) { return Number(v || 0).toLocaleString(this.ar ? 'ar' : 'en'); },
    money(v) { return new Intl.NumberFormat(this.ar ? 'ar' : 'en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(v) || 0); },
    fmt(v, o) { return new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', o).format(new Date(v.length === 10 ? v + 'T00:00:00' : v)); },
    day(v) { return this.fmt(v, { day: '2-digit' }); },
    weekday(v) { return this.fmt(v, { weekday: 'short' }); },
    time(v) { return this.fmt(v, { hour: '2-digit', minute: '2-digit' }); },
    shortDate(v) { return this.fmt(v, { day: '2-digit', month: 'short', year: 'numeric' }); },
    monthLabel(v) { return this.fmt(v, { month: 'long', year: 'numeric' }); },
    statusLabel(s) { return { completed: this.t('Paid', 'مدفوعة'), pending: this.t('Pending', 'معلقة'), rejected: this.t('Failed', 'فاشلة'), failed: this.t('Failed', 'فاشلة'), refunded: this.t('Refunded', 'مستردة') }[s] || this.cap(s); },
    statusTone(s) { return { completed: 'completed', paid: 'completed', active: 'active', pending: 'pending', open: 'pending', in_progress: 'pending', rejected: 'rejected', failed: 'rejected', expired: 'expired', closed: 'none', resolved: 'active' }[s] || 'none'; },
    period(start, end) {
      if (!start || !end) return null;
      const s = new Date(start + 'T00:00:00'), e = new Date(end + 'T00:00:00');
      const months = Math.round((e - s) / (86400000 * 30.44));
      const length = months >= 12 && months % 12 === 0 ? (months / 12) + ' ' + (months === 12 ? this.t('year', 'سنة') : this.t('years', 'سنوات')) : (months >= 1 ? months + ' ' + (months === 1 ? this.t('month', 'شهر') : this.t('months', 'أشهر')) : Math.round((e - s) / 86400000) + ' ' + this.t('days', 'يوم'));
      return this.shortDate(start) + ' – ' + this.shortDate(end) + ' · ' + length;
    },
    method(e) { const parts = [this.cap(e.method), e.gateway ? this.t('via', 'عبر') + ' ' + this.cap(e.gateway) : ''].filter(Boolean); return parts.length ? parts.join(' ') : null; },
    describe(row) {
      const e = row.event; const n = row.children ? row.children.length : 1;
      const base = { id: row.id, at: e.at, icon: 'bx-radio-circle', tone: 'neutral', title: '', meta: [], pill: null, amount: null, amountNote: null, amountMuted: false, free: false, reason: null, url: null, showTime: false, children: n > 1 ? row.children : null };
      switch (e.type) {
        case 'joined': return Object.assign(base, { icon: 'bx-user-plus', tone: 'brand', title: this.t('Joined Socialeaz', 'انضم إلى سوشيال إيز'), meta: [this.t('Account created', 'تم إنشاء الحساب')] });
        case 'payment': {
          const failed = ['rejected', 'failed'].includes(e.status);
          const title = n > 1
            ? (failed ? this.t(n + ' payment attempts failed', n + ' محاولات دفع فاشلة') : e.status === 'pending' ? this.t(n + ' payments pending', n + ' دفعات معلقة') : this.t(n + ' payments received', n + ' دفعات مستلمة'))
            : (failed ? this.t('Payment failed', 'فشل الدفع') : e.status === 'pending' ? this.t('Payment started', 'بدأ الدفع') : e.status === 'completed' ? this.t('Payment received', 'تم استلام الدفعة') : this.cap(e.status));
          return Object.assign(base, {
            icon: failed ? 'bx-x-circle' : e.status === 'completed' ? 'bx-check-circle' : 'bx-time-five', tone: failed ? 'bad' : e.status === 'completed' ? 'good' : 'warn',
            title, pill: { label: this.statusLabel(e.status), tone: this.statusTone(e.status) }, showTime: n === 1,
            amount: e.amount, amountMuted: failed, amountNote: n > 1 ? this.t('each', 'لكل محاولة') : (e.vat ? this.t('incl. VAT', 'شامل الضريبة') : null),
            meta: [e.plan ? e.plan + (e.cycle ? ' · ' + (e.cycle === 'yearly' ? this.t('Yearly', 'سنوي') : this.t('Monthly', 'شهري')) : '') : this.cap(e.category), this.method(e), n === 1 ? e.reference : null].filter(Boolean),
            reason: e.reason,
          });
        }
        case 'account': return Object.assign(base, { icon: 'bx-link', tone: 'blue', title: this.t('Connected ', 'ربط ') + this.cap(e.platform), meta: [e.name].filter(Boolean), pill: e.valid ? null : { label: this.t('Needs reconnect', 'يحتاج إعادة ربط'), tone: 'expired' } });
        case 'ticket': return Object.assign(base, { icon: 'bx-support', tone: 'teal', title: e.subject, url: e.url, meta: [e.reference, e.priority ? this.cap(e.priority) + ' ' + this.t('priority', 'أولوية') : null].filter(Boolean), pill: { label: this.cap(e.status), tone: this.statusTone(e.status) } });
        case 'cancelled': return Object.assign(base, { icon: 'bx-block', tone: 'bad', title: this.t('Turned off auto-renew', 'أوقف التجديد التلقائي'), meta: [e.plan].filter(Boolean) });
        case 'renewal_failed': return Object.assign(base, { icon: 'bx-error', tone: 'bad', title: this.t('Automatic renewal failed', 'فشل التجديد التلقائي'), meta: [e.plan].filter(Boolean) });
        default: {
          const kind = e.type.replace('plan_', '');
          const titles = { purchase: this.t('Subscribed to ', 'اشترك في ') + (e.plan || ''), renewal: this.t('Renewed ', 'جدد ') + (e.plan || ''), trial: this.t('Started free trial', 'بدأ التجربة المجانية') + (e.plan ? ' · ' + e.plan : ''), upgrade: this.t('Upgraded to ', 'ترقية إلى ') + (e.plan || ''), downgrade: this.t('Moved to ', 'انتقل إلى ') + (e.plan || ''), admin_change: this.t('Admin changed plan to ', 'غيّر المسؤول الباقة إلى ') + (e.plan || '') };
          return Object.assign(base, { icon: kind === 'admin_change' ? 'bx-shield-quarter' : kind === 'trial' ? 'bx-gift' : kind === 'renewal' ? 'bx-revision' : 'bx-crown', tone: 'brand', title: titles[kind] || this.cap(kind) + (e.plan ? ' · ' + e.plan : ''),
            meta: [this.period(e.period_start, e.period_end)].filter(Boolean), free: e.free,
            pill: e.status ? { label: this.cap(e.status), tone: this.statusTone(e.status) } : null });
        }
      }
    },
  },
};
