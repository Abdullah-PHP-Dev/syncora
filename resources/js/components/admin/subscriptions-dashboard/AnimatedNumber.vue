<template><span :class="{'sd-number-updating':animating}">{{ formatted }}</span></template>
<script>
export default {
  props: { value: Number, ar: Boolean, compact: Boolean, integer: Boolean },
  data() { return { displayed: Number(this.value) || 0, animating: false }; },
  computed: {
    formatted() {
      return new Intl.NumberFormat(this.ar ? 'ar' : 'en', this.integer
        ? { maximumFractionDigits: 0 }
        : this.compact
        ? { notation: 'compact', maximumFractionDigits: 1 }
        : { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(this.displayed);
    }
  },
  watch: {
    value(value) {
      cancelAnimationFrame(this.frame);
      const target = Number(value) || 0;
      const from = this.displayed;
      if (target === from || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        this.displayed = target;
        this.animating = false;
        return;
      }
      this.animating = true;
      const start = performance.now();
      const tick = now => {
        const progress = Math.min((now - start) / 800, 1);
        this.displayed = from + (target - from) * (1 - Math.pow(1 - progress, 3));
        if (progress < 1) this.frame = requestAnimationFrame(tick);
        else { this.displayed = target; this.animating = false; }
      };
      this.frame = requestAnimationFrame(tick);
    }
  },
  beforeDestroy() { cancelAnimationFrame(this.frame); }
};
</script>
<style scoped>
span { font-variant-numeric: tabular-nums; transition: color .25s ease; }
.sd-number-updating { color: #004cff; }
@media (prefers-reduced-motion: reduce) { span { transition: none; } }
</style>
