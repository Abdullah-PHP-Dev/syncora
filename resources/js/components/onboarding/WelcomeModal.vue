<template>
  <!-- Styles: public/assets/css/welcome-modal.css -->
  <transition name="wm" appear @after-leave="finished">
    <div v-if="open" class="wm-backdrop">
      <section ref="dialog" class="wm" role="dialog" aria-modal="true" aria-labelledby="wm-title" aria-describedby="wm-body" tabindex="-1">
        <button type="button" class="wm-close" :aria-label="labels.close" @click="close()">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 5l14 14M19 5 5 19" /></svg>
        </button>

        <div class="wm-scroll">
          <div class="wm-hero">
            <img class="wm-logo" :src="images.logo" alt="Socialeaz" width="760" height="159">
            <p class="wm-brand">{{ labels.brand_line }}<br>{{ labels.brand_to }} <em>{{ labels.brand_accent }}</em></p>
            <p class="wm-brand-sub">{{ labels.brand_sub }}</p>
            <div class="wm-scene" aria-hidden="true">
              <img class="wm-laptop" :src="images.scene" alt="" width="580" height="468">
              <span class="wm-growth">{{ labels.growth }}<svg viewBox="0 0 24 24"><path d="M3 18c6 0 11-4 15-12M11 6h7v7" /></svg></span>
              <img v-for="key in platforms" :key="key" class="wm-tile" :class="'is-' + key" :src="`${images.platforms}/${key}.svg`" alt="" width="96" height="96">
            </div>
          </div>

          <div class="wm-content">
            <p v-if="name" class="wm-greeting"><span aria-hidden="true">👋</span><bdi>{{ labels.greeting.replace(':name', name) }}</bdi></p>
            <h2 id="wm-title">{{ labels.title }} <em>{{ labels.title_accent }}</em>
              <svg class="wm-swoosh" viewBox="0 0 284 22" aria-hidden="true"><defs><linearGradient id="wmSwoosh"><stop stop-color="#0a5cff" /><stop offset="1" stop-color="#8b10f5" /></linearGradient></defs><path d="M2 19C80 1 190 -3 282 11C190 3 84 6 2 21Z" fill="url(#wmSwoosh)" /></svg>
            </h2>
            <p id="wm-body" class="wm-body">{{ labels.body }}</p>

            <ul class="wm-benefits">
              <li v-for="(benefit, key) in labels.benefits" :key="key">
                <span class="wm-benefit-icon">
                  <svg v-if="key === 'grow'" viewBox="0 0 24 24" aria-hidden="true"><path fill-rule="evenodd" d="M21.7 2.300C16.5 1.7 12.2 3.6 9.3 7.500L5.6 7.9 2.5 12l4 .5 5 5 .5 4 4.1-3.1.4-3.700C20.4 11.8 22.3 7.5 21.7 2.300ZM15.5 10.700a2.2 2.2 0 1 1 0-4.4 2.2 2.2 0 0 1 0 4.400ZM5.7 15.200C3.9 15.7 2.9 18 2.6 21.4 6 21.1 8.3 20.1 8.8 18.300Z" /></svg>
                  <svg v-else-if="key === 'time'" class="is-line" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="13.5" r="8" /><path d="M12 9v4.500h3.500M9.5 2.500h5M12 2.500v3M18.5 6l1.5 1.5" /></svg>
                  <svg v-else viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5.8 9.8 5 6 6.3 1.5 5v10.500H4l5.3 4.700c1 .8 2.3.9 3.2.1.9.2 1.8-.1 2.3-.9.9.1 1.8-.4 2.1-1.3.9-.1 1.6-.8 1.7-1.700l.4-.9h3.500V5L18 6.3 14.7 5c-.8-.2-1.6 0-2.2.5L8.7 8.700c-.9.8-.9 2.1 0 2.8.8.7 2 .7 2.9.1l1.7-1.2 5.4 4.900c.4.4.4.9.1 1.2-.4.4-.9.4-1.3 0l-2.7-2.4-.8.9 2.5 2.300c.1.7-.8 1.2-1.4.7l-2.2-2-.8.9 1.9 1.800c-.4.5-1 .5-1.5.1L5 14.400H3V6.900l3 .9 3.9-1.3.6.2Z" /></svg>
                </span>
                <strong>{{ benefit.title }}</strong>
                <span class="wm-benefit-text">{{ benefit.text }}</span>
              </li>
            </ul>

            <section v-if="offers.length" class="wm-gift" :class="{ 'is-many': offers.length > 1 }" :aria-label="labels.gift.title">
              <img class="wm-gift-art" :src="images.gift" alt="" width="244" height="212">
              <div class="wm-offers">
                <article v-for="(offer, i) in offers" :key="i" class="wm-offer">
                  <div class="wm-offer-main">
                    <span class="wm-cycle">{{ offer.cycle }}</span>
                    <!-- The word around the value ("OFF" / "خصم") is accented, on whichever side the language puts it. -->
                    <strong class="wm-discount"><em v-if="around[0]">{{ around[0] }}</em><bdi>{{ offer.value }}</bdi><em v-if="around[1]">{{ around[1] }}</em></strong>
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
            </section>
            <p class="wm-status" :class="{ 'is-shown': copyFailed }" role="status">{{ status }}</p>
            <p v-if="offers.length" class="wm-terms">
              <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 16.5V11M12 7.500h.01" /></svg>{{ labels.gift.one_time }}
            </p>
          </div>
        </div>

        <footer class="wm-actions">
          <a class="wm-plans" :href="urls.plans">{{ labels.gift.cta }}<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12h16M14 6l6 6-6 6" /></svg></a>
          <button type="button" class="wm-start" @click="close(urls.start)">{{ labels.start }}<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12h16M14 6l6 6-6 6" /></svg></button>
        </footer>
      </section>
    </div>
  </transition>
</template>

<script>
const path = (url) => new URL(url, window.location.href).pathname.replace(/\/+$/, '');

// Icon files in public/assets/images/welcome/platforms, placed around the laptop by welcome-modal.css.
const PLATFORMS = ['tiktok', 'facebook', 'google', 'youtube', 'instagram', 'chatgpt', 'snapchat', 'pinterest', 'whatsapp'];

export default {
  name: 'WelcomeModal',
  props: {
    id: { type: String, required: true },
    name: { type: String, default: '' },
    offers: { type: Array, default: () => [] },
    urls: { type: Object, required: true },
    images: { type: Object, required: true },
    labels: { type: Object, required: true },
  },
  data: () => ({ platforms: PLATFORMS, open: true, next: null, copied: null, copyFailed: false, status: '', timer: null }),
  computed: {
    around() { return this.labels.gift.off.split(':value').map((part) => part.trim()); },
  },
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
