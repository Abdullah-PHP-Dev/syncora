<template>
  <!-- Styles: public/assets/css/welcome-modal.css -->
  <transition name="wm" appear @after-leave="finished">
    <div v-if="open" class="wm-backdrop">
      <falling-roses />
      <section ref="dialog" class="wm" role="dialog" aria-modal="true" aria-labelledby="wm-title" aria-describedby="wm-lead" tabindex="-1">
        <button type="button" class="wm-close" :aria-label="labels.close" @click="close()">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" /></svg>
        </button>

        <div class="wm-scroll">
          <div class="wm-hero">
            <falling-roses layer="panel" />
            <welcome-rose />
            <p class="wm-brand"><strong>{{ labels.brand_line }}</strong><span>{{ labels.brand_sub }}</span></p>
          </div>

          <div class="wm-content">
            <p v-if="name" class="wm-greeting"><bdi>{{ labels.greeting.replace(':name', name) }}</bdi></p>
            <h2 id="wm-title">{{ labels.title }}</h2>
            <p id="wm-lead" class="wm-lead">{{ labels.lead }}</p>
            <p class="wm-body">{{ labels.body }}</p>
            <p class="wm-journey">{{ labels.journey }}</p>

            <section v-if="offers.length" class="wm-gift" aria-labelledby="wm-gift-title">
              <h3 id="wm-gift-title">{{ labels.gift.title }}</h3>
              <p>{{ labels.gift.body }}</p>
              <div class="wm-offers" :class="{ 'is-single': offers.length === 1 }">
                <article v-for="(offer, i) in offers" :key="i" class="wm-offer">
                  <div class="wm-offer-main">
                    <span class="wm-cycle">{{ offer.cycle }}</span>
                    <strong class="wm-discount">{{ offer.discount }}</strong>
                    <span v-for="note in offer.notes" :key="note" class="wm-note">{{ note }}</span>
                  </div>
                  <div class="wm-code">
                    <span class="wm-code-value"><small>{{ labels.gift.code }}</small><b :ref="'code' + i" dir="ltr">{{ offer.code }}</b></span>
                    <button type="button" :class="{ 'is-copied': copied === i }" :aria-label="labels.gift.copy_label.replace(':code', offer.code)" @click="copy(i)">
                      <svg v-if="copied === i" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5" /></svg>
                      <svg v-else viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2.5" /><path d="M5 15V6.5A2.5 2.5 0 0 1 7.5 4H15" /></svg>
                      {{ copied === i ? labels.gift.copied : labels.gift.copy }}
                    </button>
                  </div>
                </article>
              </div>
              <p class="wm-status" :class="{ 'is-shown': copyFailed }" role="status">{{ status }}</p>
              <p class="wm-terms">{{ labels.gift.one_time }}</p>
              <a class="wm-plans" :href="urls.plans">{{ labels.gift.cta }}
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
              </a>
            </section>

            <section class="wm-support">
              <h3>{{ labels.support.title }}</h3>
              <p>{{ labels.support.body }}</p>
            </section>
            <p class="wm-closing">{{ labels.closing }}</p>
          </div>
        </div>

        <footer class="wm-actions">
          <a class="wm-btn wm-btn-ghost" :href="urls.support">{{ labels.contact }}</a>
          <button type="button" class="wm-btn wm-btn-primary" @click="close(urls.start)">{{ labels.start }}</button>
        </footer>
      </section>
      <falling-roses layer="front" />
    </div>
  </transition>
</template>

<script>
import FallingRoses from './FallingRoses.vue';
import WelcomeRose from './WelcomeRose.vue';

const path = (url) => new URL(url, window.location.href).pathname.replace(/\/+$/, '');

export default {
  name: 'WelcomeModal',
  components: { FallingRoses, WelcomeRose },
  props: {
    id: { type: String, required: true },
    name: { type: String, default: '' },
    offers: { type: Array, default: () => [] },
    urls: { type: Object, required: true },
    labels: { type: Object, required: true },
  },
  data: () => ({ open: true, next: null, copied: null, copyFailed: false, status: '', timer: null }),
  mounted() {
    this.previous = document.activeElement;
    this.page = document.querySelector('.layout-wrapper');
    if (this.page) this.page.setAttribute('inert', '');
    document.body.classList.add('wm-open');
    document.addEventListener('keydown', this.onKey, true);
    this.$nextTick(() => this.$refs.dialog && this.$refs.dialog.focus({ preventScroll: true }));
  },
  beforeDestroy() {
    this.release();
  },
  methods: {
    close(next = null) {
      if (!this.open) return;
      this.next = next && path(next) !== path(window.location.href) ? next : null;
      this.open = false;
      this.release();
    },
    release() {
      clearTimeout(this.timer);
      document.removeEventListener('keydown', this.onKey, true);
      document.body.classList.remove('wm-open');
      if (this.page) this.page.removeAttribute('inert');
    },
    finished() {
      if (this.next) { window.location.assign(this.next); return; }
      if (this.previous && document.contains(this.previous) && this.previous.focus) this.previous.focus();
      this.$destroy();
    },
    onKey(e) {
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); this.close(); return; }
      if (e.key !== 'Tab') return;
      const items = Array.from(this.$refs.dialog.querySelectorAll('a[href], button'));
      const at = items.indexOf(document.activeElement);
      if (e.shiftKey ? at <= 0 : at === items.length - 1) {
        e.preventDefault();
        items[e.shiftKey ? items.length - 1 : 0].focus();
      }
    },
    async copy(i) {
      const node = this.$refs['code' + i][0];
      let ok = false;
      try { await navigator.clipboard.writeText(this.offers[i].code); ok = true; } catch (e) { ok = this.selectAndCopy(node); }
      clearTimeout(this.timer);
      this.copied = ok ? i : null;
      this.copyFailed = !ok;
      this.status = ok ? this.labels.gift.copied_label.replace(':code', this.offers[i].code) : this.labels.gift.copy_failed;
      this.timer = setTimeout(() => { this.copied = null; this.copyFailed = false; this.status = ''; }, 2600);
    },
    // Older browsers and plain http: copy the visible code itself. It stays selected if that fails.
    selectAndCopy(node) {
      const range = document.createRange();
      range.selectNodeContents(node);
      const selection = window.getSelection();
      selection.removeAllRanges();
      selection.addRange(range);
      let ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { /* unsupported */ }
      if (ok) selection.removeAllRanges();
      return ok;
    },
  },
};
</script>
