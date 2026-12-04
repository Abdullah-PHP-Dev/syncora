{{-- Google Consent Mode v2 defaults. Must run before GTM and gtag.js load, so it is
     included at the top of google-tag-manager. Ads storage is always denied until
     the visitor accepts the cookie banner (cookie-consent partial); analytics
     storage follows the stored choice. Without consent, GA4 still receives
     cookieless pings for modelling, but sets no _ga cookies. --}}
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  (function () {
    var choice = null;
    try { choice = localStorage.getItem('se_cookie_consent'); } catch (e) {}
    var granted = choice === 'granted' ? 'granted' : 'denied';
    gtag('consent', 'default', {
      ad_storage: granted,
      ad_user_data: granted,
      ad_personalization: granted,
      analytics_storage: granted,
      functionality_storage: 'granted',
      security_storage: 'granted',
      wait_for_update: 500
    });
    gtag('set', 'ads_data_redaction', true);
    gtag('set', 'url_passthrough', true);
  })();
</script>
