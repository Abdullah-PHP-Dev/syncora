// Welcome modal entry - loaded only while the welcome is waiting to be seen (like register.js).
import Vue from 'vue';
import WelcomeModal from './components/onboarding/WelcomeModal.vue';

const KEY = 'se_welcome_seen';
const SEEN_AFTER = 3000;
const el = document.getElementById('welcome-modal');

// Used up only once someone had time to see it (or used it). A page that was dropped, or reloaded
// straight away, still shows the welcome on the next load.
function watchSeen(props) {
    if (props.id === 'preview') return;
    let timer = null;
    const done = (e) => {
        if (e && e.type === 'keydown' && e.key !== 'Escape') return;
        clearTimeout(timer);
        document.removeEventListener('click', done, true);
        document.removeEventListener('keydown', done, true);
        markSeen(props);
    };
    timer = setTimeout(done, SEEN_AFTER);
    document.addEventListener('click', done, true);
    document.addEventListener('keydown', done, true);
}

function markSeen(props) {
    try { localStorage.setItem(KEY, props.id); } catch (e) { /* private mode */ }
    const token = document.querySelector('meta[name="csrf-token"]');
    fetch(props.urls.seen, {
        method: 'POST', credentials: 'same-origin', keepalive: true,
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token ? token.content : '' },
    }).catch(() => {});
}

function show() {
    const props = JSON.parse(el.dataset.props || '{}');
    let seen = null;
    try { seen = localStorage.getItem(KEY); } catch (e) { /* private mode */ }
    // Back to a browser-cached copy of the page, or a second tab.
    if (seen === props.id) { el.remove(); return; }
    new Vue({ render: (h) => h(WelcomeModal, { props }), mounted: () => watchSeen(props) }).$mount(el);
}

if (el) {
    // Opened in a background tab: wait until someone is looking.
    if (!document.hidden) show();
    else document.addEventListener('visibilitychange', function wait() {
        if (document.hidden) return;
        document.removeEventListener('visibilitychange', wait);
        show();
    });
}
