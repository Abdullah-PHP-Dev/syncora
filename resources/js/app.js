import './bootstrap';

import Alpine from 'alpinejs';
import Vue from 'vue';

import PostsDashboard from './components/posts/PostsDashboard.vue';
import PostPreview from './components/posts/PostPreview.vue';
import PostComposer from './components/posts/composer/PostComposer.vue';
import SubscriptionPlans from './components/subscription/SubscriptionPlans.vue';
import CheckoutData from './components/subscription/CheckoutData.vue';
import NotificationCenter from './components/notifications/NotificationCenter.vue';
import PlatformEmailEditor from './components/admin/PlatformEmailEditor.vue';
import FaqManager from './components/support/FaqManager.vue';
import KnowledgeBaseManager from './components/support/KnowledgeBaseManager.vue';
import MediaGallery from './components/media/MediaGallery.vue';
import ConnectionHub from './components/connections/ConnectionHub.vue';
import MediaInputAttach from './components/media/MediaInputAttach.vue';
import HelpCenterBrowser from './components/support/HelpCenterBrowser.vue';
import TicketsList from './components/support/TicketsList.vue';
import TicketCreateForm from './components/support/TicketCreateForm.vue';
import TicketThread from './components/support/TicketThread.vue';
import CopilotFindAnswer from './components/support/CopilotFindAnswer.vue';
import AdsDashboard from './components/ads/AdsDashboard.vue';
import PlatformCampaigns from './components/ads/campaigns/PlatformCampaigns.vue';
import MetaCampaigns from './components/ads/campaigns/MetaCampaigns.vue';
import FacebookCampaignBuilder from './components/ads/facebook/FacebookCampaignBuilder.vue';
import TiktokCampaignBuilder from './components/ads/tiktok/TiktokCampaignBuilder.vue';
import XCampaignBuilder from './components/ads/x/XCampaignBuilder.vue';
import SnapchatCampaignBuilder from './components/ads/snapchat/SnapchatCampaignBuilder.vue';
import PinterestCampaignBuilder from './components/ads/pinterest/PinterestCampaignBuilder.vue';
import GoogleCampaignBuilder from './components/ads/google/GoogleCampaignBuilder.vue';
import EmailTemplateDesigner from './components/email/EmailTemplateDesigner.vue';
import GoogleSuite from './components/google/GoogleSuite.vue';
import WorkspacePicker from './components/workspaces/WorkspacePicker.vue';
import CrmApp from './components/crm/CrmApp.vue';
import CrmInboxPanel from './components/crm/CrmInboxPanel.vue';
import SubscriptionsDashboard from './components/admin/subscriptions-dashboard/SubscriptionsDashboard.vue';
import SubscribersApp from './components/admin/subscribers/SubscribersApp.vue';
import SubscriberProfile from './components/admin/subscribers/SubscriberProfile.vue';
import { RiyalIcon } from './components/admin/shared/riyal';

window.Alpine = Alpine;
// Needed so admin/chats/dashboard.blade.php's plain inline <script> (a
// legacy jQuery file, not an ES module) can do `new Vue(...)` itself to
// mount copilot-find-answer fresh on every conversation switch - without
// this, Vue is only a module-local import here and that inline script
// would throw "Vue is not defined". Same pattern as window.axios below.
window.Vue = Vue;

Alpine.start();

Vue.component('riyal-icon', RiyalIcon);
Vue.component('posts-dashboard', PostsDashboard);
Vue.component('post-preview', PostPreview);
Vue.component('post-composer', PostComposer);
Vue.component('subscription-plans', SubscriptionPlans);
Vue.component('subscription-checkout', CheckoutData);
Vue.component('notification-center', NotificationCenter);
Vue.component('platform-email-editor', PlatformEmailEditor);
Vue.component('faq-manager', FaqManager);
Vue.component('knowledge-base-manager', KnowledgeBaseManager);
Vue.component('media-gallery', MediaGallery);
Vue.component('media-input-attach', MediaInputAttach);
Vue.component('help-center-browser', HelpCenterBrowser);
Vue.component('tickets-list', TicketsList);
Vue.component('ticket-create-form', TicketCreateForm);
Vue.component('ticket-thread', TicketThread);
Vue.component('copilot-find-answer', CopilotFindAnswer);
Vue.component('ads-dashboard', AdsDashboard);
Vue.component('platform-campaigns', PlatformCampaigns);
Vue.component('meta-campaigns', MetaCampaigns);
Vue.component('facebook-campaign-builder', FacebookCampaignBuilder);
Vue.component('tiktok-campaign-builder', TiktokCampaignBuilder);
Vue.component('xads-campaign-builder', XCampaignBuilder);
Vue.component('snapchat-campaign-builder', SnapchatCampaignBuilder);
Vue.component('pinterest-campaign-builder', PinterestCampaignBuilder);
Vue.component('google-campaign-builder', GoogleCampaignBuilder);
Vue.component('email-template-designer', EmailTemplateDesigner);
Vue.component('connection-hub', ConnectionHub);
Vue.component('google-suite', GoogleSuite);
Vue.component('workspace-picker', WorkspacePicker);
Vue.component('crm-app', CrmApp);
Vue.component('crm-inbox-panel', CrmInboxPanel);
Vue.component('admin-subscriptions-dashboard', SubscriptionsDashboard);
Vue.component('subscribers-app', SubscribersApp);
Vue.component('subscriber-profile', SubscriberProfile);

new Vue({
    el: '#app',
});

// Separate root: the navbar (and this notification center inside it)
// renders outside #app's DOM subtree - see layouts/app.blade.php, the
// navbar include comes before the <div id="app"> that wraps @yield('content').
// A tag placed in the navbar would never be compiled by the root above.
if (document.getElementById('notification-center-root')) {
    new Vue({
        el: '#notification-center-root',
    });
}