/*
 * GA4 conversion tracking for the marketing site.
 *  - cta_click       every link to the register page (cta_location = page section)
 *  - generate_lead   mailto:, tel: and WhatsApp links
 *  - demo_click      demo video links
 *  - login_click     header log-in link
 * sign_up and purchase are sent server-side via the ga_events session flash
 * (see layouts/partials/google-analytics). Events go through gtag when GA4 is
 * loaded (production host only) and are also pushed to the dataLayer for GTM.
 */
(function () {
    function send(name, params) {
        params = params || {};
        if (typeof window.gtag === 'function') {
            window.gtag('event', name, params);
        }
    }
    function sectionOf(el) {
        if (el.closest('header')) return 'header';
        if (el.closest('footer')) return 'footer';
        var s = el.closest('section[id], [id][class*="section"], section');
        return (s && (s.id || s.getAttribute('aria-labelledby'))) || 'page';
    }
    document.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('a[href]');
        if (!a) return;
        var href = a.getAttribute('href') || '';
        var text = (a.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 60);
        var base = { link_text: text, cta_location: sectionOf(a), page_location: location.href };

        if (/\/register(\b|\/|\?|$)/.test(href)) {
            send('cta_click', Object.assign({ cta_type: 'register' }, base));
        } else if (/\/login(\b|\/|\?|$)/.test(href)) {
            send('login_click', base);
        } else if (/^mailto:/i.test(href)) {
            send('generate_lead', Object.assign({ method: 'email' }, base));
        } else if (/^tel:/i.test(href)) {
            send('generate_lead', Object.assign({ method: 'phone' }, base));
        } else if (/(wa\.me|whatsapp\.com|api\.whatsapp)/i.test(href)) {
            send('generate_lead', Object.assign({ method: 'whatsapp' }, base));
        } else if (/(youtube\.com|youtu\.be)/i.test(href) || /demo/i.test(text)) {
            send('demo_click', base);
        }
    }, true);
})();
