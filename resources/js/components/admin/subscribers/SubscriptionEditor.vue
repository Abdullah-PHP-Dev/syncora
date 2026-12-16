<template>
  <div class="sp-modal" role="dialog" aria-modal="true" :aria-label="t('Change subscription', 'تعديل الاشتراك')" @keydown.esc="close" @click.self="close">
    <div class="sp-modal-card">
      <div class="sp-modal-head">
        <div><span class="ov-eyebrow">{{ step === 'form' ? t('Step 1 of 2', 'الخطوة 1 من 2') : t('Step 2 of 2', 'الخطوة 2 من 2') }}</span><h2>{{ step === 'form' ? t('Change subscription', 'تعديل الاشتراك') : t('Confirm with code', 'التأكيد بالرمز') }}</h2></div>
        <button type="button" class="sp-modal-x" :aria-label="t('Close', 'إغلاق')" @click="close"><i class="bx bx-x"></i></button>
      </div>

      <form v-if="step === 'form'" class="sp-form" @submit.prevent="sendCode">
        <label><span>{{ t('Plan', 'الباقة') }}</span>
          <select v-model.number="form.bundle_id" class="form-select" required>
            <option v-for="plan in plans" :key="plan.id" :value="plan.id">{{ plan.name }}{{ plan.free ? ' · ' + t('Free', 'مجاني') : '' }}{{ plan.active ? '' : ' · ' + t('inactive', 'غير مفعلة') }}</option>
          </select>
        </label>
        <label><span>{{ t('Expiry date', 'تاريخ الانتهاء') }}</span>
          <input v-model="form.end_date" type="date" class="form-control" required>
          <span class="sp-quick">
            <button v-for="q in quick" :key="q.label" type="button" @click="extend(q.months)">{{ q.label }}</button>
          </span>
        </label>
        <label><span>{{ t('Reason', 'السبب') }}</span>
          <textarea v-model.trim="form.reason" class="form-control" rows="2" maxlength="500" required :placeholder="t('For example: compensation for downtime, sales deal, refund', 'مثال: تعويض عن انقطاع، اتفاق مبيعات، استرداد')"></textarea>
        </label>

        <div class="sp-diff">
          <div><span>{{ t('Plan', 'الباقة') }}</span><b :class="{ 'is-same': !planChanged }">{{ current.plan || '—' }}</b><i class="bx" :class="ar ? 'bx-left-arrow-alt' : 'bx-right-arrow-alt'"></i><b :class="{ 'is-new': planChanged }">{{ selectedPlan ? selectedPlan.name : '—' }}</b></div>
          <div><span>{{ t('Expiry', 'الانتهاء') }}</span><b :class="{ 'is-same': !dateChanged }">{{ fmt(current.end_date) }}</b><i class="bx" :class="ar ? 'bx-left-arrow-alt' : 'bx-right-arrow-alt'"></i><b :class="{ 'is-new': dateChanged }">{{ fmt(form.end_date) }}</b></div>
          <small v-if="form.end_date && expiredDate" class="sp-warn"><i class="bx bx-error"></i>{{ t('This date is in the past, so the subscription will be expired.', 'هذا التاريخ في الماضي، لذا سينتهي الاشتراك.') }}</small>
        </div>

        <p v-if="error" class="sp-form-error" role="alert">{{ error }}</p>
        <div class="sp-modal-foot">
          <span class="sp-muted"><i class="bx bx-shield-quarter"></i> {{ t('We will email you a 6-digit code to confirm.', 'سنرسل إليك رمزاً من 6 أرقام للتأكيد.') }}</span>
          <div><button type="button" class="btn btn-outline-primary" @click="close">{{ t('Cancel', 'إلغاء') }}</button><button type="submit" class="btn btn-primary" :disabled="busy || !changed || form.reason.length < 3">{{ busy ? t('Sending…', 'جارٍ الإرسال…') : t('Send code', 'إرسال الرمز') }}</button></div>
        </div>
      </form>

      <form v-else class="sp-form" @submit.prevent="confirm">
        <p class="sp-sent"><i class="bx bx-envelope"></i>{{ t('We sent a 6-digit code to', 'أرسلنا رمزاً من 6 أرقام إلى') }} <b>{{ sentTo }}</b>. {{ t('It expires in', 'ينتهي خلال') }} {{ minutes }} {{ t('minutes.', 'دقائق.') }}</p>
        <div class="sp-diff">
          <div><span>{{ t('Plan', 'الباقة') }}</span><b class="is-same">{{ current.plan || '—' }}</b><i class="bx" :class="ar ? 'bx-left-arrow-alt' : 'bx-right-arrow-alt'"></i><b :class="{ 'is-new': planChanged }">{{ selectedPlan.name }}</b></div>
          <div><span>{{ t('Expiry', 'الانتهاء') }}</span><b class="is-same">{{ fmt(current.end_date) }}</b><i class="bx" :class="ar ? 'bx-left-arrow-alt' : 'bx-right-arrow-alt'"></i><b :class="{ 'is-new': dateChanged }">{{ fmt(form.end_date) }}</b></div>
        </div>
        <label><span>{{ t('Code', 'الرمز') }}</span>
          <input ref="code" v-model="code" class="form-control sp-code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required placeholder="••••••">
        </label>
        <p v-if="error" class="sp-form-error" role="alert">{{ error }}</p>
        <div class="sp-modal-foot">
          <span><button type="button" class="sp-link" @click="step = 'form'; error = ''">{{ t('Back', 'رجوع') }}</button> · <button type="button" class="sp-link" :disabled="wait > 0 || busy" @click="sendCode">{{ wait > 0 ? t('Resend in', 'إعادة الإرسال بعد') + ' ' + wait + 's' : t('Resend code', 'إعادة إرسال الرمز') }}</button></span>
          <div><button type="submit" class="btn btn-primary" :disabled="busy || code.length !== 6">{{ busy ? t('Saving…', 'جارٍ الحفظ…') : t('Confirm change', 'تأكيد التغيير') }}</button></div>
        </div>
      </form>
    </div>
  </div>
</template>
<script>
export default {
  props: { plans: { type: Array, default: () => [] }, current: { type: Object, default: () => ({}) }, codeUrl: String, saveUrl: String, ar: Boolean },
  data() {
    const today = new Date();
    const fallback = new Date(today.getFullYear(), today.getMonth() + 1, today.getDate());
    return {
      step: 'form', busy: false, error: '', code: '', sentTo: '', minutes: 10, wait: 0, timer: null,
      form: { bundle_id: this.current.bundle_id || (this.plans[0] && this.plans[0].id) || null, end_date: this.current.end_date || this.iso(fallback), reason: '' },
    };
  },
  computed: {
    selectedPlan() { return this.plans.find(p => p.id === this.form.bundle_id) || null; },
    planChanged() { return this.form.bundle_id !== this.current.bundle_id; },
    dateChanged() { return this.form.end_date !== this.current.end_date; },
    changed() { return this.planChanged || this.dateChanged; },
    expiredDate() { return this.form.end_date < this.iso(new Date()); },
    quick() { return [1, 3, 12].map(m => ({ months: m, label: '+' + (m === 12 ? this.t('1 year', 'سنة') : m + ' ' + (m === 1 ? this.t('month', 'شهر') : this.t('months', 'أشهر'))) })); },
  },
  beforeDestroy() { clearInterval(this.timer); },
  methods: {
    t(en, ar) { return this.ar ? ar : en; },
    iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); },
    fmt(v) { return v ? new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(v + 'T00:00:00')) : '—'; },
    extend(months) {
      const base = this.current.end_date && this.current.end_date > this.iso(new Date()) ? new Date(this.current.end_date + 'T00:00:00') : new Date();
      const d = new Date(base.getFullYear(), base.getMonth() + months, base.getDate());
      this.form.end_date = this.iso(d);
    },
    countdown(seconds) {
      clearInterval(this.timer); this.wait = seconds;
      this.timer = setInterval(() => { this.wait = Math.max(0, this.wait - 1); if (!this.wait) clearInterval(this.timer); }, 1000);
    },
    message(e, fallback) { return (e.response && e.response.data && e.response.data.message) || fallback; },
    async sendCode() {
      this.busy = true; this.error = '';
      try {
        const { data } = await window.axios.post(this.codeUrl, { bundle_id: this.form.bundle_id, end_date: this.form.end_date });
        this.sentTo = data.sent_to; this.minutes = data.minutes; this.code = ''; this.step = 'code'; this.countdown(60);
        this.$nextTick(() => this.$refs.code && this.$refs.code.focus());
      } catch (e) {
        if (e.response && e.response.status === 429 && e.response.data.retry_after && this.step === 'code') this.countdown(e.response.data.retry_after);
        this.error = this.message(e, this.t('Could not send the code. Try again.', 'تعذر إرسال الرمز. حاول مرة أخرى.'));
      } finally { this.busy = false; }
    },
    async confirm() {
      this.busy = true; this.error = '';
      try {
        await window.axios.put(this.saveUrl, Object.assign({}, this.form, { code: this.code }));
        this.$emit('saved');
      } catch (e) {
        this.error = this.message(e, this.t('Could not save the change. Try again.', 'تعذر حفظ التغيير. حاول مرة أخرى.'));
      } finally { this.busy = false; }
    },
    close() { if (!this.busy) this.$emit('close'); },
  },
};
</script>
