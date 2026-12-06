{{-- Microsoft Clarity (session recordings & heatmaps) for the public website.
     Production only, so local/staging visits never reach the Clarity project.
     Not included in the logged-in app: recordings there would capture customers'
     inbox messages, CRM contacts and posts.
     Nothing loads here: this only defines seLoadClarity(). The cookie-consent
     partial calls it once the visitor accepts cookies, so before consent (and
     after a rejection) Clarity sends no requests and sets no cookies. --}}
@php($clarityId = config('services.clarity.project_id'))
@if($clarityId && app()->environment('production'))
<script type="text/javascript">
    window.seLoadClarity = function () {
        if (window.seClarityLoaded) return;
        window.seClarityLoaded = true;
        (function(c,l,a,r,i,t,y){
            c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};
            t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;
            y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);
        })(window, document, "clarity", "script", @json($clarityId));
    };
</script>
@endif
