<template>
  <div class="workspace-overview ov-performance sp-page" :dir="ar ? 'rtl' : 'ltr'" :aria-busy="loading">
    <header class="ov-heading">
      <div>
        <h1 class="sp-name"><span>{{ p ? (p.subscriber.name || p.subscriber.email) : t('Subscriber', 'مشترك') }}</span><span v-if="p" class="sp-status" :class="'sp-status-' + p.status">{{ statusLabel }}</span><span v-if="p && !p.subscriber.is_active" class="sp-status sp-status-expired">{{ t('Account disabled', 'الحساب معطل') }}</span></h1>
        <p v-if="p" class="sp-contact">
          <a :href="'mailto:' + p.subscriber.email">{{ p.subscriber.email }}</a><i v-if="p.subscriber.verified" class="bx bxs-badge-check sp-verified" :title="t('Email verified', 'البريد موثق')"></i>
          <template v-if="p.subscriber.mobile"> · <a :href="'tel:' + p.subscriber.mobile">{{ p.subscriber.mobile }}</a></template>
          · {{ t('Member for', 'عضو منذ') }} {{ duration(p.subscriber.member_days) }}
        </p>
      </div>
      <div v-if="p" class="sp-actions">
        <a class="btn btn-outline-primary" :href="'mailto:' + p.subscriber.email"><i class="bx bx-envelope"></i> {{ t('Email', 'بريد') }}</a>
        <a v-if="p.subscriber.mobile" class="btn btn-primary" :href="'https://wa.me/' + p.subscriber.mobile.replace(/\D/g, '')" target="_blank" rel="noopener noreferrer"><i class="bx bxl-whatsapp"></i> WhatsApp</a>
      </div>
    </header>

    <div class="ov-update-bar">
      <span><i class="ov-live-dot" aria-hidden="true"></i>{{ p && p.subscriber.last_seen_at ? t('Last seen', 'آخر ظهور') + ' ' + ago(p.subscriber.last_seen_at) : t('Latest subscriber data', 'أحدث بيانات المشترك') }}</span>
      <div><time v-if="loadedAt">{{ stamp(loadedAt) }}</time><a href="#" role="button" :aria-label="t('Refresh', 'تحديث')" @click.prevent="load"><i class="bx bx-refresh" :class="{ 'bx-spin': loading }"></i></a></div>
    </div>

    <div v-if="error" class="sp-error" role="alert">{{ error }} <button type="button" class="btn btn-sm btn-outline-primary" @click="load">{{ t('Try again', 'حاول مجدداً') }}</button></div>
    <div v-else-if="!p" class="sp-skeleton" aria-hidden="true"><div></div><div></div><div></div><div></div><div></div></div>

    <template v-else>
      <!-- Key figures -->
      <div class="ov-modules sp-kpis">
        <div class="ov-module ov-module-featured"><div class="ov-module-top"><span class="ov-icon"><i class="bx bx-wallet"></i></span></div><h3>{{ t('Lifetime value', 'القيمة الإجمالية') }}</h3><strong><riyal-icon class="sp-cur-icon" />{{ money(p.billing.total_paid) }}</strong><span class="ov-change">{{ number(p.billing.payments) }} {{ t('payments', 'دفعات') }}</span></div>
        <div class="ov-module"><div class="ov-module-top"><span class="ov-icon ov-icon-integrations"><i class="bx bx-crown"></i></span></div><h3>{{ t('Current plan', 'الباقة الحالية') }}</h3><strong class="sp-kpi-text">{{ p.plan ? p.plan.name : t('None', 'لا يوجد') }}</strong><div class="sp-kpi-foot"><span class="ov-change" :class="termChange">{{ planNote }}</span><small v-if="p.plan && p.plan.end" class="sp-expiry" :title="t('Expiry date', 'تاريخ الانتهاء')">{{ p.plan.days_left < 0 ? t('Expired', 'انتهت') : t('Expires', 'تنتهي') }} {{ date(p.plan.end) }}</small></div></div>
        <div class="ov-module"><div class="ov-module-top"><span class="ov-icon ov-icon-connections"><i class="bx bx-link"></i></span></div><h3>{{ t('Connected accounts', 'الحسابات المتصلة') }}</h3><strong>{{ number(p.usage.accounts) }}</strong><span class="ov-change" :class="brokenAccounts ? 'ov-change-down' : (p.usage.accounts ? 'ov-change-up' : '')">{{ brokenAccounts ? number(brokenAccounts) + ' ' + t('need reconnecting', 'تحتاج إعادة ربط') : (p.usage.accounts ? t('All connected', 'كلها متصلة') : t('None connected', 'لا يوجد اتصال')) }}</span></div>
        <div class="ov-module"><div class="ov-module-top"><span class="ov-icon"><i class="bx bx-edit"></i></span></div><h3>{{ t('Posts', 'المنشورات') }}</h3><strong>{{ number(p.usage.posts) }}</strong><span class="ov-change">{{ number(p.usage.published) }} {{ t('published', 'منشور') }}</span></div>
        <div class="ov-module"><div class="ov-module-top"><span class="ov-icon ov-icon-inbox"><i class="bx bx-pulse"></i></span></div><h3>{{ t('Health score', 'مؤشر الصحة') }}</h3><strong>{{ p.health.score }}<small class="sp-cur">/100</small></strong><span class="ov-change" :class="healthChange">{{ healthLabel }}</span></div>
      </div>

      <!-- Tabs switch in place; the URL does not change -->
      <nav class="ov-period-tabs sp-tabs" role="tablist" :aria-label="t('Subscriber sections', 'أقسام المشترك')">
        <button v-for="item in tabs" :key="item.key" type="button" role="tab" :aria-selected="tab === item.key" :class="{ 'is-active': tab === item.key }" @click="tab = item.key">{{ item.label }}<span v-if="item.count !== undefined" class="sp-count">{{ item.count }}</span></button>
      </nav>

      <!-- Overview -->
      <div v-if="tab === 'overview'" class="ov-performance-grid" role="tabpanel">
        <div class="ov-main-column">
          <section class="ov-panel ov-main-performance">
            <div class="ov-section-heading ov-chart-heading">
              <div><span class="ov-eyebrow">{{ t('The big picture', 'المشهد العام') }}</span><h2>{{ chartMode === 'posts' ? t('Posting activity', 'نشاط النشر') : t('Payments over time', 'المدفوعات عبر الوقت') }}</h2><p>{{ chartMode === 'posts' ? t('Posts created across their workspaces, ' + perUnit + '.', 'المنشورات التي أُنشئت في مساحات عملهم.') : t('Completed subscription payments excluding VAT, ' + perUnit + '.', 'دفعات الاشتراك المكتملة بدون ضريبة.') }}</p></div>
              <div class="ov-period-tabs" role="group"><button v-for="m in chartModes" :key="m.key" type="button" :class="{ 'is-active': chartMode === m.key }" :aria-pressed="chartMode === m.key" @click="chartMode = m.key">{{ m.label }}</button></div>
            </div>
            <div class="sp-range">
              <div class="sp-range-inputs"><input v-model="range.from" type="date" :max="range.to || undefined" :aria-label="t('From', 'من')" @change="loadActivity"><span aria-hidden="true">–</span><input v-model="range.to" type="date" :min="range.from || undefined" :max="today" :aria-label="t('To', 'إلى')" @change="loadActivity"></div>
              <span v-if="activityLoading" class="sp-range-status" role="status"><i class="bx bx-loader-alt bx-spin" aria-hidden="true"></i></span>
            </div>
            <p v-if="activityError" class="sp-range-error" role="alert">{{ activityError }}</p>
            <div class="ov-period-caption"><span>{{ rangeLabel }}</span><span>{{ t('Includes their workspaces', 'يشمل مساحات العمل') }}</span></div>
            <div class="ov-big-total">
              <span>{{ chartMode === 'posts' ? t('Posts in this period', 'منشورات الفترة') : t('Paid in this period', 'المدفوع في الفترة') }}</span>
              <div><strong><riyal-icon v-if="chartMode !== 'posts'" class="sp-cur-icon" />{{ chartMode === 'posts' ? number(periodPosts) : money(periodPaid) }}</strong><span v-if="chartMode === 'posts'" class="ov-total-unit">{{ t('posts', 'منشور') }}</span></div>
              <small>{{ t('All time', 'منذ البداية') }}: <template v-if="chartMode === 'posts'">{{ number(p.usage.posts) }} {{ t('posts', 'منشور') }}</template><template v-else><riyal-icon />{{ money(p.billing.total_paid) }}</template></small>
            </div>
            <apex-chart class="ov-chart" :options="chartOptions" :label="t('Monthly activity', 'النشاط الشهري')" />
            <div class="ov-stream-totals">
              <div v-for="s in streamTotals" :key="s.label"><span><i :style="{ background: s.color }"></i>{{ s.label }}</span><strong><riyal-icon v-if="s.money" />{{ s.value }}</strong><small><template v-if="s.noteMoney !== undefined">{{ t('Average', 'المتوسط') }} <riyal-icon />{{ money(s.noteMoney) }}</template><template v-else>{{ s.note }}</template></small></div>
            </div>
          </section>

          <section class="ov-panel ov-recent-panel">
            <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Platform usage', 'استخدام المنصة') }}</span><h2>{{ t('What they use', 'ما يستخدمونه') }}</h2></div></div>
            <div class="ov-modules sp-usage">
              <div v-for="u in usageTiles" :key="u.key" class="ov-module"><div class="ov-module-top"><span class="ov-icon" :class="u.tone"><i class="bx" :class="u.icon"></i></span></div><h3>{{ u.label }}</h3><strong>{{ number(u.value) }}</strong><span v-if="u.note" class="ov-change" :class="{ 'ov-change-down': u.warn }">{{ u.note }}</span></div>
            </div>
          </section>
        </div>

        <aside class="ov-summary-column">
          <section>
            <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Subscription', 'الاشتراك') }}</span><h2>{{ p.plan ? p.plan.name : t('No plan', 'بدون باقة') }}</h2></div><div class="sp-head-tools"><span v-if="p.plan" class="ov-date-badge">{{ p.plan.cycle }}</span><button v-if="canEdit" type="button" class="btn btn-sm btn-outline-primary sp-edit-btn" @click="editing = true"><i class="bx bx-edit-alt"></i> {{ t('Change', 'تعديل') }}</button></div></div>
            <p v-if="saved" class="sp-saved" role="status"><i class="bx bx-check-circle"></i>{{ t('Subscription updated and logged.', 'تم تحديث الاشتراك وتسجيله.') }} <a href="#" @click.prevent="tab = 'changes'">{{ t('View change log', 'عرض سجل التغييرات') }}</a></p>
            <div class="ov-focus-card sp-plan">
              <template v-if="p.plan">
                <div class="sp-term"><span>{{ date(p.plan.start) }}</span><span>{{ date(p.plan.end) }}</span></div>
                <div class="progress sp-progress"><div class="progress-bar" :class="termBar" :style="{ width: termUsed + '%' }"></div></div>
                <div class="ov-focus-counts">
                  <div><span>{{ t('Price', 'السعر') }}</span><strong><template v-if="p.plan.is_free">{{ t('Free', 'مجاني') }}</template><template v-else-if="p.plan.price !== null"><riyal-icon class="sp-cur-icon" />{{ money(p.plan.price) }}</template><template v-else>—</template></strong></div>
                  <div><span>{{ t('Days left', 'الأيام المتبقية') }}</span><strong>{{ p.plan.days_left === null ? '—' : Math.max(0, p.plan.days_left) }}</strong></div>
                </div>
                <p class="sp-plan-note" :class="termChange">{{ planNote }}<template v-if="p.plan.cancelled_at"> · {{ t('Auto-renew cancelled', 'أُلغي التجديد') }} {{ date(p.plan.cancelled_at) }}</template><template v-if="p.plan.renewal_failed_at"> · {{ t('Renewal failed', 'فشل التجديد') }} {{ date(p.plan.renewal_failed_at) }}</template></p>
              </template>
              <p v-else class="sp-plan-note">{{ t('This seller has never subscribed.', 'هذا البائع لم يشترك قط.') }}</p>
            </div>
            <div class="ov-status-list sp-kv">
              <div><span>{{ t('Auto-renew', 'التجديد التلقائي') }}</span><strong>{{ p.plan && p.plan.auto_renew ? t('On', 'مفعل') : t('Off', 'متوقف') }}</strong></div>
              <div><span>{{ t('Last payment', 'آخر دفعة') }}</span><strong>{{ date(p.billing.last_payment_at) }}</strong></div>
              <div><span>{{ t('Failed payments', 'دفعات فاشلة') }}</span><strong>{{ number(p.billing.failed) }}</strong></div>
            </div>
          </section>

          <section class="ov-module-section">
            <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Daily focus', 'التركيز اليومي') }}</span><h2>{{ t('Health check', 'فحص الحالة') }}</h2></div><span class="ov-pill">{{ p.health.score }}/100</span></div>
            <ul class="sp-checks"><li v-for="check in p.health.checks" :key="check.key" :class="check.ok ? 'is-ok' : 'is-bad'"><i class="bx" :class="check.ok ? 'bx-check-circle' : 'bx-error-circle'"></i>{{ check.label }}</li></ul>
          </section>

          <section class="ov-module-section">
            <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Latest activity', 'آخر النشاط') }}</span><h2>{{ t('Recent events', 'آخر الأحداث') }}</h2></div><a v-if="p.events.length > 6" href="#" @click.prevent="tab = 'timeline'">{{ t('View all', 'عرض الكل') }}</a></div>
            <subscriber-timeline :events="p.events" :ar="ar" compact :limit="6" />
          </section>

          <section class="ov-module-section">
            <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Profile', 'الملف') }}</span><h2>{{ t('Details', 'التفاصيل') }}</h2></div></div>
            <div class="ov-status-list sp-kv">
              <div><span>{{ t('Business', 'النشاط التجاري') }}</span><strong>{{ (p.business && p.business.name) || '—' }}</strong></div>
              <div><span>{{ t('Phone', 'الهاتف') }}</span><strong>{{ (p.business && p.business.phone) || p.subscriber.mobile || '—' }}</strong></div>
              <div><span>{{ t('Joined', 'الانضمام') }}</span><strong>{{ date(p.subscriber.joined_at) }}</strong></div>
              <div><span>{{ t('Language', 'اللغة') }}</span><strong>{{ (p.subscriber.language || '—').toUpperCase() }}</strong></div>
              <div><span>{{ t('Time zone', 'المنطقة الزمنية') }}</span><strong>{{ p.subscriber.timezone || '—' }}</strong></div>
              <div><span>{{ t('Marketing emails', 'رسائل تسويقية') }}</span><strong>{{ p.subscriber.marketing ? t('Opted in', 'موافق') : t('Not opted in', 'غير موافق') }}</strong></div>
            </div>
          </section>
        </aside>
      </div>

      <!-- Payments -->
      <section v-else-if="tab === 'payments'" class="ov-panel" role="tabpanel">
        <div class="ov-section-heading ov-chart-heading">
          <div><span class="ov-eyebrow">{{ t('Billing', 'الفوترة') }}</span><h2>{{ t('Payments', 'المدفوعات') }}</h2><p>{{ t('Every subscription payment, newest first. Amounts exclude VAT.', 'كل دفعات الاشتراك، الأحدث أولاً. المبالغ بدون ضريبة.') }}</p></div>
          <div class="ov-period-tabs" role="group"><button v-for="f in paymentFilters" :key="f.key" type="button" :class="{ 'is-active': paymentFilter === f.key }" :aria-pressed="paymentFilter === f.key" @click="paymentFilter = f.key">{{ f.label }}</button></div>
        </div>
        <div class="ov-stream-totals sp-stream-4">
          <div><span><i style="background:#004cff"></i>{{ t('Total paid', 'إجمالي المدفوع') }}</span><strong><riyal-icon />{{ money(p.billing.total_paid) }}</strong><small>{{ t('Excluding VAT', 'بدون ضريبة') }}</small></div>
          <div><span><i style="background:#efa94c"></i>{{ t('VAT paid', 'الضريبة المدفوعة') }}</span><strong><riyal-icon />{{ money(p.billing.vat) }}</strong><small>{{ t('On completed payments', 'على الدفعات المكتملة') }}</small></div>
          <div><span><i style="background:#42b9a4"></i>{{ t('Completed', 'مكتملة') }}</span><strong>{{ number(p.billing.payments) }}</strong><small>{{ t('Payments', 'دفعات') }}</small></div>
          <div><span><i style="background:#efa0bf"></i>{{ t('Failed', 'فاشلة') }}</span><strong>{{ number(p.billing.failed) }}</strong><small>{{ t('Payments', 'دفعات') }}</small></div>
        </div>
        <div class="ov-table-scroll sp-table">
          <table>
            <thead><tr><th>{{ t('Date', 'التاريخ') }}</th><th>{{ t('Reference', 'المرجع') }}</th><th>{{ t('For', 'مقابل') }}</th><th>{{ t('Method', 'الطريقة') }}</th><th>{{ t('Amount', 'المبلغ') }}</th><th>{{ t('Status', 'الحالة') }}</th></tr></thead>
            <tbody>
              <tr v-for="pay in filteredPayments" :key="pay.number + pay.created_at">
                <td>{{ date(pay.created_at) }}<small>{{ time(pay.created_at) }}</small></td>
                <td>{{ pay.number }}</td>
                <td>{{ pay.plan || cap(pay.category) }}<small v-if="pay.cycle">{{ cap(pay.cycle) }}</small></td>
                <td>{{ cap(pay.gateway || '—') }}<small>{{ pay.method }}</small></td>
                <td><b><riyal-icon />{{ money(pay.amount) }}</b><small v-if="pay.discount > 0">{{ t('Discount', 'خصم') }} <riyal-icon />{{ money(pay.discount) }}</small></td>
                <td><span class="sp-status" :class="'sp-status-' + pay.status" :title="pay.remarks || ''">{{ cap(pay.status) }}</span></td>
              </tr>
            </tbody>
          </table>
          <div v-if="!filteredPayments.length" class="ov-empty"><i class="bx bx-receipt"></i>{{ t('No payments here.', 'لا توجد دفعات.') }}</div>
        </div>
        <template v-if="p.coupons.length">
          <div class="ov-section-heading sp-subhead"><div><span class="ov-eyebrow">{{ t('Discounts', 'الخصومات') }}</span><h2>{{ t('Coupons used', 'الكوبونات المستخدمة') }}</h2></div></div>
          <div v-for="c in p.coupons" :key="c.code + c.at" class="ov-post"><span class="ov-icon ov-icon-email"><i class="bx bx-purchase-tag"></i></span><div><strong>{{ c.code }}</strong><small>{{ t('Saved', 'وفر') }} {{ c.currency }} {{ money(c.discount) }} · {{ date(c.at) }}</small></div><span class="ov-pill">{{ cap(c.status) }}</span></div>
        </template>
      </section>

      <!-- Accounts -->
      <section v-else-if="tab === 'accounts'" class="ov-panel" role="tabpanel">
        <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Connections', 'الاتصالات') }}</span><h2>{{ t('Social accounts', 'الحسابات الاجتماعية') }}</h2><p>{{ t('Accounts connected across their workspaces and what each is used for.', 'الحسابات المتصلة في مساحات عملهم واستخدام كل منها.') }}</p></div></div>
        <div v-if="p.accounts.length" class="ov-modules sp-accounts">
          <div v-for="(a, i) in p.accounts" :key="i" class="ov-module" :class="{ 'sp-broken': !a.valid }">
            <div class="ov-module-top"><span class="sp-account-avatar"><img v-if="a.avatar" :src="a.avatar" alt="" loading="lazy" referrerpolicy="no-referrer"><i v-else class="bx" :class="platformIcon(a.platform)"></i></span><span class="sp-status" :class="a.valid ? 'sp-status-active' : 'sp-status-expired'">{{ a.valid ? t('Connected', 'متصل') : t('Reconnect', 'إعادة ربط') }}</span></div>
            <h3>{{ cap(a.platform.replace('_', ' ')) }}</h3>
            <strong class="sp-account-name">{{ a.name || a.username || '—' }}</strong>
            <div class="sp-tags"><span :class="{ 'is-on': a.posting }">{{ t('Posting', 'النشر') }}</span><span :class="{ 'is-on': a.inbox }">{{ t('Inbox', 'الرسائل') }}</span><span :class="{ 'is-on': a.ads }">{{ t('Ads', 'الإعلانات') }}</span></div>
            <div class="ov-module-footer"><span>{{ t('Connected', 'متصل منذ') }}</span><span>{{ date(a.connected_at) }}</span></div>
          </div>
        </div>
        <div v-else class="ov-empty"><i class="bx bx-link"></i>{{ t('No social accounts connected.', 'لا توجد حسابات متصلة.') }}</div>
      </section>

      <!-- Workspaces & team -->
      <div v-else-if="tab === 'team'" class="sp-two" role="tabpanel">
        <section class="ov-panel">
          <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Workspaces', 'مساحات العمل') }}</span><h2>{{ t('Their workspaces', 'مساحات عملهم') }}</h2></div><span class="ov-pill">{{ p.workspaces.length }}</span></div>
          <div v-for="(w, i) in p.workspaces" :key="i" class="ov-post"><span class="ov-icon"><i class="bx bx-briefcase"></i></span><div><strong>{{ w.name }}</strong><small>{{ [w.industry, w.country].filter(Boolean).join(' · ') || t('Created', 'أُنشئت') + ' ' + date(w.created_at) }}</small></div><small v-if="w.last_opened_at" class="sp-muted">{{ t('Opened', 'فُتحت') }} {{ ago(w.last_opened_at) }}</small></div>
          <div v-if="!p.workspaces.length" class="ov-empty"><i class="bx bx-briefcase"></i>{{ t('No workspaces yet.', 'لا توجد مساحات عمل.') }}</div>
        </section>
        <section class="ov-panel">
          <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Team', 'الفريق') }}</span><h2>{{ t('Team members', 'أعضاء الفريق') }}</h2></div><span class="ov-pill">{{ p.team.length }}</span></div>
          <div v-for="(m, i) in p.team" :key="i" class="ov-post"><span class="ov-icon ov-icon-connections"><i class="bx bx-user"></i></span><div><strong>{{ m.name || m.email }}</strong><small>{{ m.email }} · {{ cap(m.role || '') }}</small></div><span class="sp-status" :class="m.joined ? 'sp-status-active' : 'sp-status-trial'">{{ m.joined ? t('Joined', 'انضم') : t('Invited', 'مدعو') }}</span></div>
          <div v-if="!p.team.length" class="ov-empty"><i class="bx bx-group"></i>{{ t('No team members.', 'لا يوجد أعضاء.') }}</div>
        </section>
      </div>

      <!-- Support -->
      <div v-else-if="tab === 'support'" class="sp-two" role="tabpanel">
        <section class="ov-panel">
          <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Support', 'الدعم') }}</span><h2>{{ t('Support tickets', 'تذاكر الدعم') }}</h2></div><span class="ov-pill">{{ p.tickets.length }}</span></div>
          <a v-for="tk in p.tickets" :key="tk.id" class="ov-post" :href="tk.url"><span class="ov-icon ov-icon-support"><i class="bx bx-support"></i></span><div><strong>{{ tk.subject }}</strong><small>{{ tk.number }} · {{ ago(tk.updated_at) }}<template v-if="tk.priority"> · {{ cap(tk.priority) }}</template></small></div><span class="ov-pill">{{ cap(tk.status.replace(/_/g, ' ')) }}</span></a>
          <div v-if="!p.tickets.length" class="ov-empty"><i class="bx bx-support"></i>{{ t('No support tickets.', 'لا توجد تذاكر.') }}</div>
        </section>
        <section class="ov-panel">
          <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Security', 'الأمان') }}</span><h2>{{ t('Sign-in devices', 'أجهزة الدخول') }}</h2></div><span class="ov-pill">{{ p.devices.length }}</span></div>
          <div v-for="(v, i) in p.devices" :key="i" class="ov-post"><span class="ov-icon ov-icon-media"><i class="bx bx-devices"></i></span><div><strong>{{ v.label || t('Unknown device', 'جهاز غير معروف') }}</strong><small>{{ t('Last seen', 'آخر ظهور') }} {{ v.last_seen_at ? ago(v.last_seen_at) : '—' }} · {{ t('First seen', 'أول ظهور') }} {{ date(v.first_seen_at) }}</small></div></div>
          <div v-if="!p.devices.length" class="ov-empty"><i class="bx bx-devices"></i>{{ t('No sign-ins recorded.', 'لا توجد عمليات دخول.') }}</div>
        </section>
      </div>

      <!-- Admin change log -->
      <section v-else-if="tab === 'changes'" class="ov-panel" role="tabpanel">
        <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('Activity log', 'سجل النشاط') }}</span><h2>{{ t('Subscription changes by admins', 'تغييرات الاشتراك بواسطة المسؤولين') }}</h2><p>{{ t('Every manual change to the plan or expiry date, who made it and why. Each one was confirmed with a code sent to that admin\'s email.', 'كل تغيير يدوي للباقة أو تاريخ الانتهاء، ومن قام به ولماذا. تم تأكيد كل تغيير برمز أُرسل إلى بريد المسؤول.') }}</p></div><button v-if="canEdit" type="button" class="btn btn-sm btn-primary" @click="editing = true"><i class="bx bx-edit-alt"></i> {{ t('Change subscription', 'تعديل الاشتراك') }}</button></div>
        <subscription-change-log :key="logKey" :endpoint="changesEndpoint" :ar="ar" @total="changesTotal = $event" />
      </section>

      <!-- Timeline -->
      <section v-else-if="tab === 'timeline'" class="ov-panel" role="tabpanel">
        <div class="ov-section-heading"><div><span class="ov-eyebrow">{{ t('History', 'السجل') }}</span><h2>{{ t('Account history', 'سجل الحساب') }}</h2><p>{{ t('Payments, plan changes, connections and support, newest first.', 'المدفوعات وتغييرات الباقة والاتصالات والدعم، الأحدث أولاً.') }}</p></div></div>
        <subscriber-history :endpoint="historyEndpoint" :ar="ar" @total="historyTotal = $event" />
      </section>
    </template>
    <subscription-editor v-if="editing && p" :plans="p.editor.plans" :current="p.editor.current" :code-url="codeUrl" :save-url="saveUrl" :ar="ar" @close="editing = false" @saved="onSaved" />
  </div>
</template>
<script>
import { riyalHtml } from '../shared/riyal';
import ApexChart from '../subscriptions-dashboard/ApexChart.vue';
import SubscriberTimeline from './SubscriberTimeline.vue';
import SubscriberHistory from './SubscriberHistory.vue';
import SubscriptionEditor from './SubscriptionEditor.vue';
import SubscriptionChangeLog from './SubscriptionChangeLog.vue';

export default {
  components: { ApexChart, SubscriberTimeline, SubscriberHistory, SubscriptionEditor, SubscriptionChangeLog },
  props: { endpoint: String, activityEndpoint: String, historyEndpoint: String, changesEndpoint: String, codeUrl: String, saveUrl: String, backUrl: String, locale: String },
  data() { return { p: null, loading: false, error: '', loadedAt: null, tab: 'overview', chartMode: 'paid', paymentFilter: 'all', range: { from: '', to: '' }, activity: null, activityLoading: false, activityError: '', activityRequest: 0, historyTotal: null, changesTotal: null, editing: false, saved: false, logKey: 0 }; },
  computed: {
    ar() { return this.locale === 'ar'; },
    statusLabel() { return { active: this.t('Paid & active', 'مدفوع ونشط'), trial: this.t('Free trial', 'تجربة مجانية'), expired: this.t('Expired', 'منتهي'), none: this.t('No plan', 'بدون باقة') }[this.p.status]; },
    brokenAccounts() { return this.p.accounts.filter(a => !a.valid).length; },
    planNote() {
      const plan = this.p.plan;
      if (!plan) return this.t('Never subscribed', 'لم يشترك');
      if (plan.days_left === null) return this.t('No end date', 'بدون تاريخ انتهاء');
      if (plan.days_left < 0) return this.t('Ended ' + Math.abs(plan.days_left) + ' days ago', 'انتهت منذ ' + Math.abs(plan.days_left) + ' يوم');
      return plan.days_left === 0 ? this.t('Ends today', 'تنتهي اليوم') : this.t(plan.days_left + ' days left', 'متبقي ' + plan.days_left + ' يوم');
    },
    termUsed() {
      const plan = this.p.plan; if (!plan || !plan.start || !plan.end) return 0;
      const total = (new Date(plan.end) - new Date(plan.start)) / 86400000; const used = (Date.now() - new Date(plan.start)) / 86400000;
      return Math.max(0, Math.min(100, Math.round(used / Math.max(total, 1) * 100)));
    },
    termChange() { const d = this.p.plan && this.p.plan.days_left; return d === null || d === undefined ? '' : (d < 0 ? 'ov-change-down' : (d <= 7 ? 'sp-change-warn' : 'ov-change-up')); },
    termBar() { const d = this.p.plan && this.p.plan.days_left; return d !== null && d !== undefined && d < 0 ? 'bg-danger' : (d !== null && d <= 7 ? 'bg-warning' : ''); },
    healthChange() { const s = this.p.health.score; return s >= 70 ? 'ov-change-up' : (s >= 40 ? 'sp-change-warn' : 'ov-change-down'); },
    today() { return this.iso(new Date()); },
    buckets() { return this.activity ? this.activity.buckets : this.p.months.map(m => ({ date: m.month, posts: m.posts, published: m.published, failed: m.failed, paid: m.paid, payments: null })); },
    unit() { return this.activity ? this.activity.unit : 'month'; },
    perUnit() { return this.unit === 'day' ? 'by day' : 'by month'; },
    periodPosts() { return this.buckets.reduce((n, b) => n + b.posts, 0); },
    periodPaid() { return this.buckets.reduce((n, b) => n + Number(b.paid || 0), 0); },
    rangeLabel() { return this.range.from && this.range.to ? this.date(this.range.from) + ' — ' + this.date(this.range.to) : ''; },
    streamTotals() {
      const b = this.buckets; const sum = k => b.reduce((n, x) => n + Number(x[k] || 0), 0); const total = Math.max(this.periodPosts, 1);
      if (this.chartMode === 'posts') {
        const pub = sum('published'), failed = sum('failed'), other = Math.max(0, this.periodPosts - pub - failed);
        return [
          { label: this.t('Published', 'منشور'), value: this.number(pub), note: Math.round(pub / total * 100) + '% ' + this.t('of posts', 'من المنشورات'), color: '#6855ed' },
          { label: this.t('Scheduled & drafts', 'مجدولة ومسودات'), value: this.number(other), note: Math.round(other / total * 100) + '% ' + this.t('of posts', 'من المنشورات'), color: '#6997ef' },
          { label: this.t('Failed', 'فاشل'), value: this.number(failed), note: Math.round(failed / total * 100) + '% ' + this.t('of posts', 'من المنشورات'), color: '#efa0bf' },
        ];
      }
      const count = sum('payments');
      return [
        { label: this.t('Paid in period', 'المدفوع في الفترة'), value: this.money(this.periodPaid), money: true, note: this.t('Excluding VAT', 'بدون ضريبة'), color: '#42b9a4' },
        { label: this.t('Payments in period', 'دفعات الفترة'), value: this.number(count), noteMoney: count ? this.periodPaid / count : undefined, note: this.t('None in this period', 'لا شيء في هذه الفترة'), color: '#6855ed' },
        { label: this.t('Last payment', 'آخر دفعة'), value: this.date(this.p.billing.last_payment_at), note: this.number(this.p.billing.payments) + ' ' + this.t('payments in total', 'دفعات إجمالاً'), color: '#efa94c' },
      ];
    },
    healthLabel() { const s = this.p.health.score; return s >= 70 ? this.t('Healthy', 'جيد') : (s >= 40 ? this.t('Needs attention', 'يحتاج متابعة') : this.t('At risk', 'معرض للخطر')); },
    canEdit() { return !!(this.p && this.p.editor && this.p.editor.can_edit); },
    tabs() {
      return [
        { key: 'overview', label: this.t('Overview', 'نظرة عامة'), icon: 'bx-grid-alt' },
        { key: 'payments', label: this.t('Payments', 'المدفوعات'), icon: 'bx-credit-card', count: this.p.payments.length },
        { key: 'accounts', label: this.t('Accounts', 'الحسابات'), icon: 'bx-link', count: this.p.accounts.length },
        { key: 'team', label: this.t('Workspaces & team', 'المساحات والفريق'), icon: 'bx-group', count: this.p.workspaces.length + this.p.team.length },
        { key: 'support', label: this.t('Support', 'الدعم'), icon: 'bx-support', count: this.p.tickets.length },
        { key: 'changes', label: this.t('Change log', 'سجل التغييرات'), icon: 'bx-shield-quarter', count: this.changesTotal !== null ? this.changesTotal : (this.p.editor ? this.p.editor.changes : 0) },
        { key: 'timeline', label: this.t('Timeline', 'السجل'), icon: 'bx-history', count: this.historyTotal !== null ? this.historyTotal : this.p.events.length },
      ];
    },
    usageTiles() {
      const u = this.p.usage;
      return [
        { key: 'posts', label: this.t('Posts', 'المنشورات'), value: u.posts, icon: 'bx-edit', tone: '', note: this.number(u.published) + ' ' + this.t('published', 'منشور') },
        { key: 'scheduled', label: this.t('Scheduled', 'مجدولة'), value: u.scheduled, icon: 'bx-calendar-event', tone: 'ov-icon-connections' },
        { key: 'failed', label: this.t('Failed posts', 'منشورات فاشلة'), value: u.failed_posts, icon: 'bx-error', tone: 'ov-icon-email', warn: u.failed_posts > 0, note: u.failed_posts > 0 ? this.t('Needs review', 'تحتاج مراجعة') : '' },
        { key: 'comments', label: this.t('Comments managed', 'تعليقات مُدارة'), value: u.comments, icon: 'bx-message-rounded-dots', tone: 'ov-icon-comments' },
        { key: 'media', label: this.t('Media files', 'ملفات الوسائط'), value: u.media, icon: 'bx-image', tone: 'ov-icon-media' },
        { key: 'ads', label: this.t('Ad campaigns', 'حملات إعلانية'), value: u.ad_campaigns, icon: 'bx-target-lock', tone: 'ov-icon-ads', note: this.number(u.ads) + ' ' + this.t('ads', 'إعلان') },
        { key: 'email', label: this.t('Email campaigns', 'حملات البريد'), value: u.email_campaigns, icon: 'bx-mail-send', tone: 'ov-icon-email', note: this.number(u.email_subscribers) + ' ' + this.t('contacts', 'جهة اتصال') },
        { key: 'crm', label: this.t('CRM contacts', 'جهات CRM'), value: u.crm_contacts, icon: 'bx-id-card', tone: 'ov-icon-inbox' },
      ];
    },
    chartModes() { return [{ key: 'posts', label: this.t('Posts', 'المنشورات') }, { key: 'paid', label: this.t('Payments', 'المدفوعات') }]; },
    chartOptions() {
      const months = this.buckets; const daily = this.unit === 'day'; const multiYear = !daily && months.length > 12;
      const labels = months.map(m => new Intl.DateTimeFormat(this.ar ? 'ar' : 'en', daily ? { day: 'numeric', month: 'short' } : (multiYear ? { month: 'short', year: '2-digit' } : { month: 'short' })).format(new Date(m.date + 'T00:00:00')));
      const posts = this.chartMode === 'posts';
      const series = posts
        ? [{ name: this.t('Published', 'منشور'), data: months.map(m => m.published) }, { name: this.t('Scheduled & drafts', 'مجدولة ومسودات'), data: months.map(m => Math.max(0, m.posts - m.published - m.failed)) }, { name: this.t('Failed', 'فاشل'), data: months.map(m => m.failed) }]
        : [{ name: this.t('Paid (excl. VAT)', 'المدفوع بدون ضريبة'), data: months.map(m => m.paid) }];
      return {
        chart: { type: 'bar', height: 260, stacked: posts, toolbar: { show: false }, fontFamily: 'inherit', foreColor: '#929db4', animations: { enabled: !window.matchMedia('(prefers-reduced-motion: reduce)').matches } },
        colors: posts ? ['#6855ed', '#6997ef', '#efa0bf'] : ['#42b9a4'],
        series, xaxis: { categories: labels, axisBorder: { show: false }, axisTicks: { show: false }, tickAmount: labels.length > 16 ? 12 : undefined, labels: { rotate: 0, hideOverlappingLabels: true } },
        yaxis: { min: 0, forceNiceScale: true, labels: { formatter: v => posts ? Math.round(v) : new Intl.NumberFormat('en', { notation: 'compact' }).format(v) } },
        plotOptions: { bar: { borderRadius: 3, columnWidth: '55%' } }, dataLabels: { enabled: false },
        grid: { borderColor: '#e9edf6', strokeDashArray: 4 }, legend: { show: posts, position: 'top', fontSize: '11px' },
        tooltip: { shared: true, intersect: false, y: { formatter: v => posts ? this.number(v) : riyalHtml(this.money(v)) } },
      };
    },
    paymentFilters() { return [{ key: 'all', label: this.t('All', 'الكل') }, { key: 'completed', label: this.t('Completed', 'مكتملة') }, { key: 'pending', label: this.t('Pending', 'معلقة') }, { key: 'rejected', label: this.t('Failed', 'فاشلة') }]; },
    filteredPayments() { return this.paymentFilter === 'all' ? this.p.payments : this.p.payments.filter(x => x.status === this.paymentFilter); },
  },
  mounted() { const now = new Date(); this.range.from = this.iso(new Date(now.getFullYear(), now.getMonth() - 11, 1)); this.range.to = this.today; this.load(); this.loadActivity(); },
  methods: {
    async onSaved() { this.editing = false; this.saved = true; this.logKey++; this.changesTotal = null; await this.load(); setTimeout(() => { this.saved = false; }, 8000); },
    t(en, ar) { return this.ar ? ar : en; },
    cap(value) { return value ? String(value).charAt(0).toUpperCase() + String(value).slice(1) : ''; },
    number(value) { return Number(value || 0).toLocaleString(this.ar ? 'ar' : 'en'); },
    money(value) { return new Intl.NumberFormat(this.ar ? 'ar' : 'en', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value) || 0); },
    date(value) { return value ? new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', { day: '2-digit', month: 'short', year: 'numeric' }).format(new Date(value.length === 10 ? value + 'T00:00:00' : value)) : '—'; },
    stamp(value) { return new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(value); },
    time(value) { return new Intl.DateTimeFormat(this.ar ? 'ar' : 'en-GB', { hour: '2-digit', minute: '2-digit' }).format(new Date(value)); },
    ago(value) {
      const seconds = (new Date(value).getTime() - Date.now()) / 1000;
      const units = [['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60]];
      const [unit, size] = units.find(([, s]) => Math.abs(seconds) >= s) || ['second', 1];
      return new Intl.RelativeTimeFormat(this.ar ? 'ar' : 'en', { numeric: 'auto' }).format(Math.round(seconds / size), unit);
    },
    duration(days) {
      if (days < 31) return this.t(days + ' days', days + ' يوم');
      if (days < 365) return this.t(Math.floor(days / 30) + ' months', Math.floor(days / 30) + ' شهر');
      return this.t((days / 365).toFixed(1) + ' years', (days / 365).toFixed(1) + ' سنة');
    },
    platformIcon(platform) { return 'bxl-' + ({ x: 'twitter', twitter: 'twitter', google_ads: 'google', google: 'google', meta: 'meta' }[platform] || platform); },
    iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); },
    async loadActivity() {
      if (!this.activityEndpoint || !this.range.from || !this.range.to || this.range.from > this.range.to) return;
      const id = ++this.activityRequest; this.activityLoading = true; this.activityError = '';
      try {
        const { data } = await window.axios.get(this.activityEndpoint, { params: { from: this.range.from, to: this.range.to }, headers: { Accept: 'application/json' } });
        if (id === this.activityRequest) this.activity = data;
      } catch (e) {
        if (id === this.activityRequest) this.activityError = this.t('Could not load this period. Try another range.', 'تعذر تحميل هذه الفترة. جرب نطاقاً آخر.');
      } finally { if (id === this.activityRequest) this.activityLoading = false; }
    },
    async load() {
      this.loading = true; this.error = '';
      try {
        const { data } = await window.axios.get(this.endpoint, { headers: { Accept: 'application/json' } });
        this.p = data; this.loadedAt = new Date();
      } catch (e) {
        this.error = this.t('Could not load this subscriber.', 'تعذر تحميل هذا المشترك.');
      } finally { this.loading = false; }
    },
  },
};
</script>
