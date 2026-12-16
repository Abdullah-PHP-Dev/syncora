<template><div ref="canvas" class="sd-chart" role="img" :aria-label="label"></div></template>
<script>
// ApexCharts is loaded globally by layouts/app.blade.php.
export default {
  props: { options: Object, label: String },
  watch: { options: { deep: true, handler(value) { if (this.chart) this.chart.updateOptions(value, true, true); } } },
  mounted() {
    if (typeof window.ApexCharts === 'undefined') return;
    this.chart = new window.ApexCharts(this.$refs.canvas, this.options);
    this.chart.render();
  },
  beforeDestroy() { if (this.chart) this.chart.destroy(); }
};
</script>
