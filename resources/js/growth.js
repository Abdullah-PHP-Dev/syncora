// Growth report entry - loaded only on the growth report page (like welcome.js).
import Vue from 'vue';
import GrowthReport from './components/onboarding/GrowthReport.vue';

const el = document.getElementById('growth-report');
if (el) {
    const props = JSON.parse(el.dataset.props || '{}');
    new Vue({ render: (h) => h(GrowthReport, { props }) }).$mount(el);
}
