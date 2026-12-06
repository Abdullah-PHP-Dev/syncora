{{-- Cookie consent banner (Consent Mode v2 + Clarity). Shown until the visitor
     chooses, and again from any [data-cookie-settings] link; the choice is kept
     in localStorage and read by consent-mode on every page. Clarity is loaded
     only after "Accept" (see layouts/partials/clarity). --}}
<div id="se-cookie-consent" class="se-cc" role="dialog" aria-live="polite" aria-label="{{ __('Cookie preferences') }}" hidden>
    <p>{{ __('We use cookies to measure how our site is used and to improve it. You can accept or reject analytics and advertising cookies.') }}
        <a href="{{ route('privacy') }}">{{ __('Privacy Policy') }}</a></p>
    <div class="se-cc-actions">
        <button type="button" data-consent="denied" class="se-cc-btn se-cc-reject">{{ __('Reject') }}</button>
        <button type="button" data-consent="granted" class="se-cc-btn se-cc-accept">{{ __('Accept') }}</button>
    </div>
</div>
<style>
    .se-cc{position:fixed;inset-inline:16px;bottom:16px;z-index:9999;max-width:560px;margin-inline:auto;background:#fff;color:#182238;border:1px solid #e5e7eb;border-radius:14px;box-shadow:0 10px 30px rgba(16,24,40,.15);padding:16px 18px;font-size:14px;line-height:1.6}
    .se-cc[hidden]{display:none}
    .se-cc p{margin:0 0 12px}
    .se-cc a{color:#4338ca;text-decoration:underline}
    .se-cc-actions{display:flex;gap:8px;justify-content:flex-end}
    .se-cc-btn{border-radius:10px;padding:8px 16px;font-weight:600;cursor:pointer;border:1px solid #d0d5dd;background:#fff;color:#182238}
    .se-cc-accept{background:#4338ca;border-color:#4338ca;color:#fff}
    .se-cc-btn:focus-visible{outline:3px solid #4338ca;outline-offset:2px}
</style>
<script>
(function () {
    var KEY = 'se_cookie_consent';
    var box = document.getElementById('se-cookie-consent');
    function stored() { try { return localStorage.getItem(KEY); } catch (e) { return null; } }
    function apply(choice) {
        var v = choice === 'granted' ? 'granted' : 'denied';
        if (typeof window.gtag === 'function') {
            gtag('consent', 'update', { ad_storage: v, ad_user_data: v, ad_personalization: v, analytics_storage: v });
        }
        // Clarity is only loaded after consent (layouts/partials/clarity). ConsentV2 "denied"
        // deletes its cookies; consent(false) stops tracking until consent is granted again.
        if (v === 'granted' && typeof window.seLoadClarity === 'function') {
            window.seLoadClarity();
        }
        if (typeof window.clarity === 'function') {
            window.clarity('consentv2', { ad_Storage: v, analytics_Storage: v });
            if (v === 'denied') window.clarity('consent', false);
        }
        if (v === 'denied') clearClarityCookies();
    }
    // Clarity's first-party cookies, removed by the site itself: Clarity's own deletion
    // is not guaranteed, and visitors may still hold cookies set before this banner gated it.
    function clearClarityCookies() {
        var parts = location.hostname.split('.'), domains = [''];
        for (var i = 0; i < parts.length - 1; i++) {
            var d = parts.slice(i).join('.');
            domains.push(';domain=' + d, ';domain=.' + d);
        }
        ['_clck', '_clsk'].forEach(function (name) {
            if (document.cookie.indexOf(name + '=') === -1) return;
            domains.forEach(function (d) { document.cookie = name + '=;Max-Age=0;path=/' + d; });
        });
    }
    function show() {
        if (!box) return;
        var current = stored();
        box.querySelectorAll('[data-consent]').forEach(function (btn) {
            btn.setAttribute('aria-pressed', current === btn.getAttribute('data-consent') ? 'true' : 'false');
        });
        box.hidden = false;
        var first = box.querySelector('[data-consent]');
        if (current && first) first.focus();
    }
    var choice = stored();
    if (choice) { apply(choice); } else { clearClarityCookies(); show(); }
    if (box) {
        box.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-consent]');
            if (!btn) return;
            var c = btn.getAttribute('data-consent');
            var changed = c !== stored();
            try { localStorage.setItem(KEY, c); } catch (err) {}
            if (changed) {
                apply(c);
                if (window.dataLayer) dataLayer.push({ event: 'cookie_consent_update', consent: c });
            }
            box.hidden = true;
        });
    }
    // "Cookie Settings" links reopen the same banner (delegated: footers may be re-rendered).
    document.addEventListener('click', function (e) {
        var link = e.target.closest && e.target.closest('[data-cookie-settings]');
        if (!link) return;
        e.preventDefault();
        show();
    });
})();
</script>
