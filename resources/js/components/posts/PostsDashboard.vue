<template>
  <div class="posts-dashboard" :dir="i18n.dir">

    <div class="dashboard-header">

      <div>

        <div class="page-badge">
          {{ t('header.badge') }}
        </div>

        <h2 class="page-title">
          {{ t('header.title') }}
        </h2>

        <p class="page-subtitle">
          {{ t('header.subtitle') }}
        </p>

      </div>

      <div class="header-actions">

        <button
            class="btn btn-outline-secondary">

          <i class="fas fa-download me-2"></i>

          {{ t('header.export') }}

        </button>

        <button
            class="btn btn-primary btn-create"
            @click="createPost">

          <i class="fas fa-plus me-2"></i>

          {{ t('header.create_post') }}

        </button>

      </div>

    </div>

    <!-- Quick Post Composer -->
    <div class="quick-composer" @click="openQuickCreate">

      <div class="composer-avatar">{{ userInitials }}</div>

      <div class="composer-input">{{ t('composer.placeholder', { name: userFirstName }) }}</div>

      <div class="composer-icons">

        <i class="fas fa-image" style="color:#45BD62" :title="t('composer.photo')" @click.stop="openQuickCreate"></i>

        <i class="fas fa-video" style="color:#F3425F" :title="t('composer.video')" @click.stop="openQuickCreate"></i>

      </div>

    </div>

    <!-- Statistics -->
    <div class="platform-tabs">

      <div
          v-for="platform in platformTabs"
          :key="platform.name"
          class="platform-tab"
          :class="{ active: activePlatform === platform.name }"
          @click="activePlatform = platform.name">

        <span v-if="platform.key === 'all'" class="platform-tab-icon" :style="{ background: activePlatform === platform.name ? 'rgba(255,255,255,.2)' : platform.color + '1a', color: activePlatform === platform.name ? '#fff' : platform.color }">
          <i :class="platform.icon"></i>
        </span>

        <account-avatar-badge
            v-else
            style="margin-inline-end: 15px;"
            :avatar-url="platform.avatarUrl"
            :icon="platform.icon"
            :color="platform.color"
            :fill="platform.fill"
            :ink="platform.ink"
            :glow="platform.glow"
            :size="44" />

        <div class="platform-info">
          <strong>{{ platform.accountName || (platform.key === 'all' ? t('tabs.all') : platform.name) }}</strong>
          <small>{{ tc('tabs.posts', platform.count, { count: num(platform.count) }) }}</small>
        </div>

      </div>

    </div>

    <!-- Toolbar -->
    <div class="toolbar">

      <div class="toolbar-left">

        <div class="search-box">

          <i class="fas fa-search"></i>

          <input
              type="text"
              v-model="filters.search"
              :placeholder="t('toolbar.search_placeholder')">

        </div>

      </div>

      <div class="toolbar-right">

        <select class="modern-select" v-model="filters.status">
          <option value="">{{ t('toolbar.all_status') }}</option>
          <option v-for="st in ['published', 'scheduled', 'pending', 'processing', 'awaiting_approval', 'draft', 'failed']" :key="st" :value="st">{{ t('status.' + st) }}</option>
        </select>

        <select class="modern-select" v-model="filters.sort">
          <option value="latest">{{ t('toolbar.latest_first') }}</option>
          <option value="oldest">{{ t('toolbar.oldest_first') }}</option>
          <option value="schedule">{{ t('toolbar.next_scheduled') }}</option>
        </select>

        <button v-if="syncPostsUrl" type="button" class="modern-btn manage-btn" :disabled="syncing" @click="syncFromPlatforms">
          <i class="fas fa-sync-alt" :class="{ 'fa-spin': syncing }"></i><span>{{ syncing ? t('toolbar.syncing') : t('toolbar.sync') }}</span>
        </button>

        <button type="button" class="modern-btn manage-btn" :class="{ active: selectMode }" @click="toggleSelectMode">
          <i :class="selectMode ? 'fas fa-times' : 'far fa-check-square'"></i><span>{{ selectMode ? t('toolbar.cancel_select') : t('toolbar.select') }}</span>
        </button>

        <button
            class="modern-btn d-none"
            :class="{active: gridView}"
            :title="t('toolbar.grid_view')"
            @click="gridView = true">
          <i class="fas fa-th-large"></i>
        </button>

        <button
            class="modern-btn d-none"
            :class="{active: !gridView}"
            :title="t('toolbar.list_view')"
            @click="gridView = false">
          <i class="fas fa-list"></i>
        </button>

      </div>

    </div>
    <!-- Platform Overview -->

    <div class="section-title">

      <div>

        <h3>{{ t('list.recent_posts') }}</h3>

        <p>{{ tc('list.available', pageInfo.total, { count: num(pageInfo.total) }) }}</p>

      </div>

    </div>

    <div v-if="selectMode" class="bulk-bar" role="region" :aria-label="t('toolbar.select')">
      <strong>{{ t('toolbar.selected', { count: selected.length }) }}</strong>
      <button type="button" class="bulk-delete" :disabled="!selected.length" @click="openBulkDelete"><i class="far fa-trash-alt"></i> {{ t('toolbar.delete_selected') }}</button>
    </div>

    <div
        v-if="!loading && paginatedPosts.length === 0"
        class="posts-empty-state">

      {{ t('list.empty') }}

    </div>

    <div
        class="posts-grid"
        :class="{list:!gridView, loading:loading}">

      <div
          class="post-card"
          :class="{ selected: selectMode && selected.includes(post.id) }"
          v-for="post in paginatedPosts"
          :key="post.id">

        <label v-if="selectMode" class="post-select">
          <input type="checkbox" :value="post.id" v-model="selected" :aria-label="t('list.select_post', { title: post.title || t('list.post') })">
        </label>

        <div class="post-image">

          <!-- Image -->
          <img
              v-if="post.type==='image'"
              :src="post.image"
          >

          <!-- Video -->
          <div
              v-else-if="post.type==='video'"
              class="video-wrapper"
              @mouseenter="playPreview"
              @mouseleave="pausePreview">

            <video
                :poster="post.thumbnail"
                preload="metadata"
                muted
                playsinline>

              <source
                  :src="post.video"
                  type="video/mp4">

            </video>

            <div class="play-button">

              <i class="fas fa-play"></i>

            </div>

          </div>

          <div
              v-else-if="post.type==='reel'"
              class="video-wrapper"
              @mouseenter="playPreview"
              @mouseleave="pausePreview">

            <video
                muted
                loop
                playsinline
                :poster="post.thumbnail">

              <source
                  :src="post.video"
                  type="video/mp4">

            </video>

            <div class="play-button reel">

              <i class="fas fa-play"></i>

            </div>

          </div>

          <!-- Carousel -->
          <img
              v-else-if="post.type==='carousel'"
              :src="post.image"
          >

          <!-- Text only -->
          <div
              v-else-if="post.type==='text'"
              class="text-only-card">

            {{ post.content }}

          </div>

          <span
              class="status-badge"
              :class="cardState(post)">

        {{ statusLabel(cardState(post)) }}

    </span>

          <!-- Type Badge -->
          <div class="media-type">

            <i
                v-if="post.type==='video'"
                class="fas fa-play-circle">
            </i>

            <i
                v-else-if="post.type==='carousel'"
                class="far fa-images">
            </i>

            <i
                v-else-if="post.type==='reel'"
                class="fas fa-film">
            </i>

          </div>

        </div>

        <div class="post-body">

          <div class="post-platform">

            <div class="platform-icons">

              <a
                  v-for="platform in post.platforms"
                  :key="platform.name"
                  class="platform-account-pill"
                  :href="previewUrl(post, platform)"
                  :title="platform.page + ' · ' + platform.name">

                <account-avatar-badge
                    :avatar-url="platform.avatar"
                    :icon="platform.icon"
                    :color="platform.color"
                    :fill="platform.fill"
                    :ink="platform.ink"
                    :glow="platform.glow"
                    :size="32" />

                <span class="platform-account-name">{{ platform.page }}</span>

              </a>

            </div>

            <!-- Quick actions: preview, its comments, or promote it as an ad
                 (opens Ads > Create campaign with the post attached). -->
            <div class="dropdown post-actions">
              <button type="button" class="post-actions-btn" data-bs-toggle="dropdown" aria-expanded="false" :aria-label="t('list.actions_for', { title: post.title || t('list.post') })">
                <i class="fas fa-ellipsis-v"></i>
              </button>
              <ul class="dropdown-menu dropdown-menu-end post-actions-menu">
                <li v-if="post.platforms && post.platforms.length">
                  <a class="dropdown-item" :href="previewUrl(post, post.platforms[0])"><i class="far fa-eye"></i> {{ t('list.preview') }}</a>
                </li>
                <li v-if="post.platforms && post.platforms.length">
                  <a class="dropdown-item" :href="previewUrl(post, post.platforms[0]) + '#comments'"><i class="far fa-comment"></i> {{ t('list.view_comments') }}</a>
                </li>
                <template v-if="post.platforms && post.platforms.length">
                  <li><hr class="dropdown-divider"></li>
                  <template v-for="platform in post.platforms">
                    <li v-if="platform.post_url" :key="'open-' + platform.post_id">
                      <a class="dropdown-item" :href="platform.post_url" target="_blank" rel="noopener"><i class="fas fa-external-link-alt"></i> {{ t('list.open_on', { platform: platform.name }) }}</a>
                    </li>
                    <li v-if="platform.capabilities && platform.capabilities.can_edit" :key="'edit-' + platform.post_id">
                      <button type="button" class="dropdown-item" @click="editTarget = platform"><i class="far fa-edit"></i> {{ post.platforms.length > 1 ? t('list.edit_on', { platform: platform.name }) : t('list.edit') }}</button>
                    </li>
                    <li v-if="platform.capabilities && platform.capabilities.can_retry" :key="'retry-' + platform.post_id">
                      <button type="button" class="dropdown-item" :disabled="busyId === platform.post_id" @click="runState(platform, 'retry')"><i class="fas fa-redo"></i> {{ post.platforms.length > 1 ? t('list.retry_on', { platform: platform.name }) : t('list.retry') }}</button>
                    </li>
                    <li v-if="platform.capabilities && platform.capabilities.can_cancel" :key="'cancel-' + platform.post_id">
                      <button type="button" class="dropdown-item" :disabled="busyId === platform.post_id" @click="runState(platform, 'cancel')"><i class="far fa-calendar-times"></i> {{ t('list.cancel_schedule') }}<template v-if="post.platforms.length > 1"> · {{ platform.name }}</template></button>
                    </li>
                    <template v-if="platform.capabilities && platform.capabilities.can_publish">
                      <li :key="'publish-' + platform.post_id">
                        <button type="button" class="dropdown-item" :disabled="busyId === platform.post_id" @click="runState(platform, 'publish')"><i class="bx bx-send"></i> {{ t('list.publish_draft') }}<template v-if="post.platforms.length > 1"> · {{ platform.name }}</template></button>
                      </li>
                      <li :key="'schedule-' + platform.post_id">
                        <button type="button" class="dropdown-item" :disabled="busyId === platform.post_id" @click="runState(platform, 'schedule')"><i class="far fa-clock"></i> {{ t('list.schedule_draft') }}<template v-if="post.platforms.length > 1"> · {{ platform.name }}</template></button>
                      </li>
                    </template>
                    <template v-if="platform.capabilities && platform.capabilities.can_review">
                      <li :key="'approve-' + platform.post_id">
                        <button type="button" class="dropdown-item text-success" :disabled="busyId === platform.post_id" @click="runState(platform, 'approve')"><i class="fas fa-check"></i> {{ post.platforms.length > 1 ? t('list.approve_on', { platform: platform.name }) : t('list.approve') }}</button>
                      </li>
                      <li :key="'reject-' + platform.post_id">
                        <button type="button" class="dropdown-item" :disabled="busyId === platform.post_id" @click="runState(platform, 'reject')"><i class="fas fa-undo"></i> {{ t('list.reject') }}<template v-if="post.platforms.length > 1"> · {{ platform.name }}</template></button>
                      </li>
                    </template>
                    <li v-if="platform.state === 'awaiting_approval' && platform.approval && platform.approval.requested_by_name" :key="'requested-' + platform.post_id">
                      <span class="dropdown-item-text small text-muted post-error-text"><i class="far fa-clock"></i> {{ t('list.requested_by', { name: platform.approval.requested_by_name }) }}</span>
                    </li>
                    <li v-if="platform.state === 'draft' && platform.approval && platform.approval.state === 'rejected' && platform.approval.reason" :key="'sentback-' + platform.post_id">
                      <span class="dropdown-item-text small text-warning post-error-text"><i class="fas fa-undo"></i> {{ t('list.sent_back', { reason: platform.approval.reason }) }}</span>
                    </li>
                    <li v-if="platform.error_message" :key="'error-' + platform.post_id">
                      <span class="dropdown-item-text small text-danger post-error-text"><i class="fas fa-exclamation-circle"></i> {{ t('list.platform_error', { platform: platform.name, reason: platform.error_message }) }}</span>
                    </li>
                    <li v-if="platform.capabilities && platform.capabilities.can_delete" :key="'delete-' + platform.post_id">
                      <button type="button" class="dropdown-item text-danger" @click="deleteTargets = [platform]"><i class="far fa-trash-alt"></i> {{ deleteLabel(post, platform) }}</button>
                    </li>
                  </template>
                  <li v-if="!post.platforms.some(p => p.capabilities && (p.capabilities.can_edit || p.capabilities.can_delete || p.capabilities.can_retry || p.capabilities.can_cancel || p.capabilities.can_publish || p.capabilities.can_review))">
                    <span class="dropdown-item-text small text-muted" :title="capsReason(post)"><i class="fas fa-lock"></i> {{ t('list.no_actions') }}</span>
                  </li>
                </template>
                <template v-if="promoteTargets(post).length">
                  <li><hr class="dropdown-divider"></li>
                  <li v-for="target in promoteTargets(post)" :key="'promote-' + target.key">
                    <a class="dropdown-item" :href="promoteUrl(post, target)"><i class="fas fa-bullhorn"></i> {{ t('list.promote_on', { platform: target.name }) }}</a>
                  </li>
                </template>
              </ul>
            </div>

          </div>

          <p class="post-date" v-if="dateLabel(post)"><i class="far fa-clock"></i> {{ dateLabel(post) }}</p>

          <h4 dir="auto">

            {{ post.title }}

          </h4>

          <p dir="auto">

            {{ post.content }}

          </p>

          <div class="post-stats">

                <span>

                    ❤️ {{ post.likes }}

                </span>

            <span>

                    💬 {{ post.comments }}

                </span>

            <span>

                    🔄 {{ post.shares }}

                </span>

            <span>

                    👁 {{ post.views }}

                </span>

          </div>

          <div class="post-footer">

                <span>

                    <i class="far fa-user"></i>

                    {{ post.author }}

                </span>

            <span>

                    <i class="far fa-calendar"></i>

                    {{ post.created_at }}

                </span>

          </div>

        </div>

      </div>

    </div>

    <div
        class="pagination-wrapper"
        v-if="totalPages > 1">

      <div class="pagination-info">

        {{ t('list.showing', { from: num(pageInfo.from), to: num(pageInfo.to), total: num(pageInfo.total) }) }}

      </div>

      <div class="pagination">

        <button
            class="page-btn"
            :disabled="pagination.currentPage===1"
            :aria-label="t('list.previous')"
            @click="goToPage(pagination.currentPage - 1)">

          <i :class="i18n.dir === 'rtl' ? 'fas fa-chevron-right' : 'fas fa-chevron-left'"></i>

        </button>

        <button

            v-for="page in totalPages"

            :key="page"

            class="page-btn"

            :class="{active:page===pagination.currentPage}"

            @click="goToPage(page)">

          {{ page }}

        </button>

        <button

            class="page-btn"

            :disabled="pagination.currentPage===totalPages"

            :aria-label="t('list.next')"

            @click="goToPage(pagination.currentPage + 1)">

          <i :class="i18n.dir === 'rtl' ? 'fas fa-chevron-left' : 'fas fa-chevron-right'"></i>

        </button>

      </div>

    </div>

    <!-- Quick Create Modal -->
    <div
        class="modal fade"
        id="quickCreateModal"
        tabindex="-1"
        ref="quickCreateModal">

      <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content quick-create-modal">

          <div class="modal-header">

            <h5 class="modal-title">{{ t('quick.title') }}</h5>

            <button
                type="button"
                class="btn-close"
                data-bs-dismiss="modal"
:aria-label="t('quick.close')"></button>

          </div>

          <div class="modal-body">

            <div class="composer-user-row">

              <div class="composer-avatar">{{ userInitials }}</div>

              <div>
                <strong>{{ userName }}</strong>
                <div class="composer-audience">
                  <i class="fas fa-users"></i> {{ t('quick.audience') }}
                </div>
              </div>

            </div>

            <textarea
                class="quick-textarea"
                rows="4"
                v-model="quickPost.content"
                dir="auto"
                :placeholder="t('composer.placeholder', { name: userFirstName })">
            </textarea>

            <div
                class="quick-media-preview"
                v-if="quickPost.mediaPreview">

              <img
                  v-if="quickPost.mediaType==='image'"
                  :src="quickPost.mediaPreview">

              <video
                  v-else
                  :src="quickPost.mediaPreview"
                  controls>
              </video>

              <button
                  type="button"
                  class="remove-media-btn"
                  @click="removeQuickMedia">
                <i class="fas fa-times"></i>
              </button>

            </div>

            <div class="quick-platform-label">{{ t('quick.post_to') }}</div>

            <div class="quick-platform-select">

              <div
                  v-for="platform in accountOptions"
                  :key="platform.key"
                  class="quick-account-chip"
                  :class="{active: quickPost.platforms.includes(platform.key)}"
                  @click="toggleQuickPlatform(platform.key)">

                <account-avatar-badge
                    :avatar-url="platform.avatarUrl"
                    :icon="platform.icon"
                    :color="platform.color"
                    :fill="platform.fill"
                    :ink="platform.ink"
                    :glow="platform.glow"
                    :size="32" />

                <span class="quick-account-name">{{ platform.accountName }}</span>

              </div>

            </div>

            <div class="quick-schedule-row">

              <label class="quick-checkbox">
                <input type="checkbox" v-model="quickPost.scheduleLater">
                {{ t('quick.schedule_later') }}
              </label>

              <input
                  v-if="quickPost.scheduleLater"
                  type="datetime-local"
                  class="modern-select"
                  v-model="quickPost.scheduleAt">

            </div>

            <div class="add-to-post-row">

              <span>{{ t('quick.add_to_post') }}</span>

              <div class="add-to-post-icons">

                <label class="media-upload-btn" :title="t('quick.photo_video')">
                  <i class="fas fa-image" style="color:#45BD62"></i>
                  <input
                      type="file"
                      accept="image/*,video/*"
                      class="d-none"
                      @change="onQuickMediaSelected">
                </label>

                <i class="fas fa-user-tag" style="color:#1877F2" :title="t('quick.tag_people')"></i>

                <i class="far fa-smile" style="color:#F7B928" :title="t('quick.feeling')"></i>

                <i class="fas fa-map-marker-alt" style="color:#F5533D" :title="t('quick.location')"></i>

              </div>

            </div>

          </div>

          <div class="modal-footer">

            <button
                type="button"
                class="btn btn-primary w-100"
                :disabled="!canSubmitQuickPost"
                @click="submitQuickPost">

              {{ quickPostSubmitting ? t('quick.posting') : (quickPost.scheduleLater ? t('quick.schedule_post') : t('quick.post')) }}

            </button>

          </div>

        </div>

      </div>

    </div>


    <post-edit-dialog v-if="editTarget" :i18n="i18n" :target="editTarget" :update-url-template="updateUrlTemplate" @close="editTarget = null" @saved="onEdited" />
    <post-delete-dialog v-if="deleteTargets.length" :i18n="i18n" :targets="deleteTargets" :destroy-url-template="updateUrlTemplate" :bulk-url="bulkDeleteUrl" @close="deleteTargets = []" @done="onDeleted" />

  </div>
</template>

<script>
import { platformMeta, platformOrder, brandOf } from '../../data/mockPosts';
import PostEditDialog from './PostEditDialog.vue';
import PostDeleteDialog from './PostDeleteDialog.vue';
import AccountAvatarBadge from './AccountAvatarBadge.vue';
import { changePostState } from './postLifecycle';
import { createTranslator } from '../ads/facebook/i18n';
import { appAlert, appError } from '../../dialog';

export default {

  components: {
    AccountAvatarBadge,
    PostEditDialog,
    PostDeleteDialog
  },

  props: {

    platform: {
      type: String,
      default: ''
    },

    // Set only from an explicit ?platform= (the sidebar's Content
    // Publishing > <Platform> links) - unlike `platform` above, which the
    // controller also falls back to session/'facebook', so it can't tell
    // "no filter" apart from "Facebook".
    initialPlatform: {
      type: String,
      default: ''
    },

    createUrl: {
      type: String,
      default: ''
    },

    // Ads > Create campaign with __PLATFORM__ / __POST__ placeholders.
    promoteUrlTemplate: {
      type: String,
      default: ''
    },

    // posts.preview route with __POST__ / __PLATFORM__ placeholders, built
    // by Blade's route() so it always matches the real (localized) URL.
    previewUrlTemplate: {
      type: String,
      default: '/posts/__POST__/preview/__PLATFORM__'
    },

    // Base for the PUBLIC (unauthenticated) share-preview page - see
    // routes/web.php's posts.share route and PostController::sharePreview().
    // Different from previewUrlTemplate above: that one requires login and is
    // for viewing your own post inside the app; this one is what Snap's
    // Creative Kit share button points at, since Snap's servers fetch its
    // og:image/og:title with no session cookie.
    shareUrlBase: {
      type: String,
      default: '/share/posts'
    },

    userName: {
      type: String,
      default: 'Admin'
    },

    initialPosts: {
      type: Array,
      default: () => []
    },

    apiUrl: {
      type: String,
      default: ''
    },

    // Post management: PATCH/DELETE posts/{post} (__POST__), bulk delete, sync.
    updateUrlTemplate: {
      type: String,
      default: ''
    },

    bulkDeleteUrl: {
      type: String,
      default: ''
    },

    syncPostsUrl: {
      type: String,
      default: ''
    },

    quickCreateUrl: {
      type: String,
      default: ''
    },

    // Real connected accounts ({id, platform, name, username, avatar_url}) -
    // the "Create post" modal shows these instead of bare platform logos,
    // same reasoning as the calendar's picker (resources/views/admin/posts/
    // dashboard.blade.php): picking "Facebook" should look like picking the
    // actual connected Page, not an abstract network icon.
    postingAccounts: {
      type: Array,
      default: () => []
    },

    initialTotal: {
      type: Number,
      default: 0
    },

    initialLastPage: {
      type: Number,
      default: 1
    },

    initialPerPage: {
      type: Number,
      default: 6
    },

    platformCounts: {
      type: Object,
      default: () => ({})
    },

    // __('posts_listing') for the current locale.
    messages: {
      type: Object,
      default: () => ({})
    },

    locale: {
      type: String,
      default: 'en'
    }

  },

  data(){

    // Filter tabs only - Snapchat/Google are appended here rather than
    // to the shared platformOrder so they don't become quick-post
    // targets (posting targets come from postingAccounts).
    const tabs = [
      { key: 'all', name: 'All', icon: 'fas fa-globe', color: '#5D87FF' },
      ...platformOrder.map(key => ({
        key,
        name: platformMeta[key].name,
        icon: platformMeta[key].icon,
        ...brandOf(key)
      })),
      { key: 'snapchat', name: 'Snapchat', icon: 'fab fa-snapchat-ghost', ...brandOf('snapchat') },
      { key: 'google', name: 'Google', icon: 'fab fa-google', ...brandOf('google') }
    ];
    const initialTab = tabs.find(t => t.key !== 'all' && t.key === (this.initialPlatform || '').toLowerCase());

    return{
      selectMode: false,
      selected: [],
      editTarget: null,
      busyId: null,
      deleteTargets: [],
      syncing: false,
      loading: false,
      searchDebounce: null,
      pagination: {

        currentPage: 1,

        perPage: this.initialPerPage,

        total: this.initialTotal,

        lastPage: this.initialLastPage

      },
      activePlatform: initialTab ? initialTab.name : 'All',
      posts: this.initialPosts.map(this.transformPost),
      platformCountsData: { ...this.platformCounts },
      filters:{

        search:'',
        status:'',
        sort:'latest'

      },

      gridView:true,
      platforms: tabs,

      quickPost: {
        content: '',
        platforms: [],
        mediaFile: null,
        mediaPreview: null,
        mediaType: null,
        scheduleLater: false,
        scheduleAt: ''
      },
      quickPostSubmitting: false

    }

  },

  // Restore filters kept in the URL by syncUrl() (Back / refresh).
  created() {

    const params = new URLSearchParams(window.location.search);
    const restored = {
      search: params.get('q') || '',
      status: params.get('status') || '',
      sort: params.get('sort') || 'latest',
      page: parseInt(params.get('page'), 10) || 1,
    };

    if (restored.search || restored.status || restored.sort !== 'latest' || restored.page > 1) {
      this.filters.search = restored.search;
      this.filters.status = restored.status;
      this.filters.sort = restored.sort;
      this.pagination.currentPage = restored.page;
      this.fetchPosts();
    }

  },

  computed: {

    i18n() {

      return createTranslator(this.messages, this.locale);

    },

    userInitials() {

      return this.userName
          .split(' ')
          .filter(Boolean)
          .slice(0, 2)
          .map(part => part[0].toUpperCase())
          .join('');

    },

    userFirstName() {

      return this.userName.split(' ')[0];

    },

    platformOptions() {

      return platformOrder.map(key => platformMeta[key]);

    },

    // One chip per connected platform (deduped - quickCreateUrl posts to
    // every posting-permitted account on a platform at once, so a second
    // Facebook Page can't be targeted separately), carrying the real
    // account's name/avatar alongside that platform's icon/color. Falls
    // back to platformOptions when no real accounts were passed in, so
    // this still renders something sensible if the prop is ever omitted.
    accountOptions() {

      if (!this.postingAccounts || !this.postingAccounts.length) {
        return this.platformOptions.map(p => ({ ...p, accountName: p.name, avatarUrl: null }));
      }

      const seen = new Set();
      const options = [];

      this.postingAccounts.forEach(account => {
        if (seen.has(account.platform)) return;
        seen.add(account.platform);

        const meta = platformMeta[account.platform] || {
          key: account.platform,
          name: account.platform,
          icon: 'fas fa-share-alt',
          color: '#5D87FF'
        };

        options.push({
          ...meta,
          accountName: account.name || account.username || meta.name,
          avatarUrl: account.avatar_url || null
        });

      });

      return options;

    },

    canSubmitQuickPost() {

      return (this.quickPost.content.trim().length > 0 || this.quickPost.mediaPreview)
          && this.quickPost.platforms.length > 0
          && !this.quickPostSubmitting;

    },

    totalPages() {

      return this.pagination.lastPage;

    },

    paginatedPosts() {

      return this.posts;

    },

    pageInfo() {

      if (!this.pagination.total) {

        return {
          from:0,
          to:0,
          total:0
        };

      }

      const from =
          (this.pagination.currentPage - 1) *
          this.pagination.perPage + 1;

      const to = Math.min(

          this.pagination.currentPage *
          this.pagination.perPage,

          this.pagination.total

      );

      return {

        from,

        to,

        total:this.pagination.total

      };

    },

    platformTabs() {

      return this.platforms.map(platform => {

        const account = this.accountOptions.find(a => a.key === platform.key);

        return {
          ...platform,
          accountName: account ? account.accountName : null,
          avatarUrl: account ? account.avatarUrl : null,
          count: this.platformCountsData[platform.key] || 0
        };

      });

    }

  },
  methods: {

    t(key, params) {

      return this.i18n.t(key, params);

    },

    tc(key, count, params) {

      return this.i18n.tc(key, count, params);

    },

    num(n) {

      return Number(n || 0).toLocaleString(this.i18n.intl);

    },

    // Statuses arrive as ucfirst() raw values (Published, Pending, In_progress...).
    // The representative row's state drives the card badge (published, scheduled, ...).
    cardState(post) {
      const first = post.platforms && post.platforms[0];
      return (first && first.state) || String(post.status || '').toLowerCase();
    },

    dateLabel(post) {
      const first = (post.platforms && post.platforms[0]) || {};
      const fmt = (iso) => new Date(iso).toLocaleString(this.locale === 'ar' ? 'ar' : undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' });
      if (first.state === 'published' && first.published_at) return this.t('list.published_on', { date: fmt(first.published_at) });
      if (first.schedule_at && ['scheduled', 'pending'].includes(first.state)) return this.t('list.scheduled_for', { date: fmt(first.schedule_at) });
      return post.created_at ? this.t('list.created_on', { date: post.created_at }) : '';
    },

    deleteLabel(post, platform) {
      if (platform.capabilities && !platform.capabilities.delete_remote && platform.state === 'published') return this.t('list.remove_local');
      return post.platforms.length > 1 ? this.t('list.delete_from', { platform: platform.name }) : this.t('list.delete');
    },

    capsReason(post) {
      const reason = post.platforms.map(p => p.capabilities && p.capabilities.reason).find(Boolean);
      return reason ? this.t('caps.' + reason) : '';
    },

    toggleSelectMode() {
      this.selectMode = !this.selectMode;
      this.selected = [];
    },

    openBulkDelete() {
      this.deleteTargets = this.paginatedPosts.filter(p => this.selected.includes(p.id)).flatMap(p => p.platforms);
    },

    notify(message, ok) {
      if (window.Swal) {
        window.Swal.fire({ toast: true, position: 'top-end', timer: 3500, showConfirmButton: false, icon: ok ? 'success' : 'error', title: message });
      } else {
        appAlert({ type: ok ? 'success' : 'error', message });
      }
    },

    async runState(platform, action) {
      this.busyId = platform.post_id;
      try {
        const data = await changePostState({ template: this.updateUrlTemplate, target: platform, action, t: this.t });
        if (!data) return;
        this.notify(data.message, data.success);
        if (data.success) this.fetchPosts();
      } finally {
        this.busyId = null;
      }
    },

    onEdited(data) {
      this.editTarget = null;
      this.notify(data.message, true);
      this.fetchPosts();
    },

    onDeleted(data) {
      this.deleteTargets = [];
      const failed = (data.results || []).filter(r => !r.success);
      this.notify(data.message, failed.length === 0 && data.success !== false);
      if (failed.length && window.Swal) {
        window.Swal.fire({ icon: 'warning', title: data.message, html: failed.map(r => '<p class="small mb-1">' + String(r.message).replace(/</g, '&lt;') + '</p>').join('') });
      }
      this.selected = [];
      this.selectMode = false;
      this.fetchPosts();
    },

    syncFromPlatforms() {
      this.syncing = true;
      window.axios.post(this.syncPostsUrl, {}, { headers: { Accept: 'application/json' } })
        .then(({ data }) => { this.notify(data.message, data.success); this.fetchPosts(); })
        .catch((e) => this.notify(((e.response && e.response.data) || {}).message || this.t('alerts.generic_error'), false))
        .finally(() => { this.syncing = false; });
    },

    statusLabel(status) {

      const key = 'status.' + String(status || '').toLowerCase();
      const label = this.t(key);

      return label === key ? status : label;

    },

    // Backend groups every platform a single quick-post submission was
    // published to under raw.platforms (see PostController::
    // platformsForGroups()) - one entry per {platform_key, status,
    // post_id, post_url}. Falls back to wrapping raw.platform_key alone
    // for older/ungrouped responses that never had a platforms array.
    transformPost(raw) {

      const entries = (raw.platforms && raw.platforms.length)
        ? raw.platforms
        : [{ platform_key: raw.platform_key, status: raw.status, post_id: raw.id, post_url: raw.post_url }];

      const platforms = entries.map(entry => {
        const key = entry.platform_key;
        const meta = platformMeta[key] || {
          key,
          name: entry.platform_key,
          icon: 'fas fa-share-alt',
          color: '#5D87FF'
        };

        return {
          ...meta,
          key,
          post_id: entry.post_id,
          status: entry.status,
          // Each platform in the group carries its OWN connected account -
          // falling back to raw.account_name here would show the same one
          // account's name under every platform badge in a multi-platform
          // post, which is wrong the moment two different Pages are involved.
          page: entry.account_name || raw.account_name || meta.page,
          handle: entry.account_username ? ('@' + entry.account_username) : (raw.account_handle || meta.handle),
          avatar: entry.account_avatar || null,
          // Management (PostController::managementFields / PostCapabilities).
          post_url: entry.post_url || null,
          state: entry.state || String(entry.status || '').toLowerCase(),
          capabilities: entry.capabilities || null,
          schedule_at: entry.schedule_at || null,
          published_at: entry.published_at || null,
          error_message: entry.error_message || null,
          approval: entry.approval || null,
          title: entry.title !== undefined ? entry.title : raw.title,
          content: entry.content !== undefined ? entry.content : raw.content,
          label: (entry.account_name || meta.name) + ' · ' + meta.name
        };
      });

      return {

        ...raw,

        platforms

      };

    },

    goToPage(page) {

      if (page < 1 || page > this.pagination.lastPage || page === this.pagination.currentPage) return;

      this.pagination.currentPage = page;
      this.fetchPosts();

    },

    // Keep the list's filters in the URL (replaceState - no extra history
    // entries), so opening a post and coming Back - or refreshing -
    // restores the same view.
    syncUrl() {

      const params = new URLSearchParams(window.location.search);
      const set = (key, value) => (value ? params.set(key, value) : params.delete(key));

      set('platform', this.activePlatform !== 'All' ? this.activePlatform.toLowerCase() : '');
      set('q', this.filters.search);
      set('status', this.filters.status);
      set('sort', this.filters.sort !== 'latest' ? this.filters.sort : '');
      set('page', this.pagination.currentPage > 1 ? this.pagination.currentPage : '');
      params.delete('connected');

      const query = params.toString();
      window.history.replaceState(window.history.state, '', window.location.pathname + (query ? '?' + query : '') + window.location.hash);

    },

    fetchPosts() {

      if (!this.apiUrl) return;

      this.loading = true;

      window.axios.get(this.apiUrl, {
        params: {
          page: this.pagination.currentPage,
          per_page: this.pagination.perPage,
          search: this.filters.search || undefined,
          status: this.filters.status || undefined,
          platform: this.activePlatform !== 'All' ? this.activePlatform.toLowerCase() : undefined,
          sort: this.filters.sort
        }
      }).then(({ data }) => {

        this.posts = data.data.map(this.transformPost);
        this.pagination.total = data.total;
        this.pagination.lastPage = data.last_page;
        this.platformCountsData = data.platform_counts || this.platformCountsData;
        this.syncUrl();

      }).finally(() => {

        this.loading = false;

      });

    },

    createPost() {

      window.location.href = this.createUrl;

    },

    // Platforms of this post that Ads Manager can run campaigns on.
    promoteTargets(post) {

      const ads = ['facebook', 'instagram', 'tiktok', 'x', 'snapchat', 'linkedin', 'youtube', 'google'];

      return this.promoteUrlTemplate
        ? (post.platforms || []).filter(p => ads.includes(String(p.key).toLowerCase()))
        : [];

    },

    promoteUrl(post, target) {

      return this.promoteUrlTemplate
        .replace('__PLATFORM__', encodeURIComponent(String(target.key).toLowerCase()))
        .replace('__POST__', encodeURIComponent(target.post_id || post.id));

    },

    previewUrl(post, platform) {

      // platform.post_id is that specific platform's own Post row - falls
      // back to the card's representative post.id for older responses
      // without a grouped platforms array. Without this, every icon in a
      // grouped card would link to the same (wrong) post regardless of
      // which platform was clicked.
      return this.previewUrlTemplate
        .replace('__POST__', platform.post_id || post.id)
        .replace('__PLATFORM__', platform.key);

    },

    // quickStore()'s response is keyed by platform (facebook/instagram/...),
    // each an array of that platform's own Post row - one quick-post
    // submission fans out to several identical rows, so any one of them
    // points at the same content/media for the public share-preview page.
    snapchatShareUrl(results) {

      if (!results) return null;

      for (const platform in results) {
        const rows = results[platform];
        if (Array.isArray(rows) && rows.length && rows[0].id) {
          return `${this.shareUrlBase}/${rows[0].id}`;
        }
      }

      return null;

    },

    // Snap Creative Kit only exposes a declarative, class-based init - no
    // imperative "trigger a share now" call (confirmed against
    // developers.snap.com/snap-kit/creative-kit/web) - so the button has to
    // already be in the DOM with the right data-share-url before this
    // fires. SweetAlert2's didOpen callback is exactly that moment for the
    // button injected via the html: option above.
    initSnapchatShareButtons() {

      if (window.snap && window.snap.creativekit) {
        window.snap.creativekit.initalizeShareButtons(
          document.getElementsByClassName('snapchat-share-button')
        );
      }

    },

    playPreview(e) {

      const video = e.currentTarget.querySelector('video');

      if (!video) return;

      video.currentTime = 0;

      const playPromise = video.play();

      if (playPromise && playPromise.catch) playPromise.catch(() => {});

    },

    pausePreview(e) {

      const video = e.currentTarget.querySelector('video');

      if (!video) return;

      video.pause();

      video.currentTime = 0;

    },

    openQuickCreate() {

      // eslint-disable-next-line no-undef
      const modalEl = this.$refs.quickCreateModal;

      if (window.bootstrap && modalEl) {

        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();

      }

    },

    toggleQuickPlatform(key) {

      const idx = this.quickPost.platforms.indexOf(key);

      if (idx === -1) {
        this.quickPost.platforms.push(key);
      } else {
        this.quickPost.platforms.splice(idx, 1);
      }

    },

    onQuickMediaSelected(e) {

      const file = e.target.files[0];

      if (!file) return;

      this.quickPost.mediaFile = file;
      this.quickPost.mediaType = file.type.startsWith('video') ? 'video' : 'image';
      this.quickPost.mediaPreview = URL.createObjectURL(file);

    },

    removeQuickMedia() {

      this.quickPost.mediaFile = null;
      this.quickPost.mediaPreview = null;
      this.quickPost.mediaType = null;

    },

    quickPostErrorMessage(payload) {

      const errors = payload && payload.errors;

      if (Array.isArray(errors) && errors.length) {
        return errors.map(e => (e && e.message) ? e.message : JSON.stringify(e)).join(' ');
      }

      if (errors && typeof errors === 'object') {
        return Object.values(errors).flat().join(' ');
      }

      return (payload && payload.message) || this.t('alerts.generic_error');

    },

    submitQuickPost() {

      if (!this.canSubmitQuickPost || !this.quickCreateUrl) return;

      this.quickPostSubmitting = true;

      const formData = new FormData();

      formData.append('content', this.quickPost.content);
      this.quickPost.platforms.forEach(key => formData.append('platforms[]', key));

      if (this.quickPost.mediaFile) {
        formData.append('media', this.quickPost.mediaFile);
      }

      if (this.quickPost.scheduleLater && this.quickPost.scheduleAt) {
        formData.append('schedule_mode', '1');
        formData.append('schedule_at', this.quickPost.scheduleAt);
        formData.append('timezone', (window.Intl && Intl.DateTimeFormat().resolvedOptions().timeZone) || '');
      }

      window.axios.post(this.quickCreateUrl, formData).then(({ data }) => {

        const modalEl = this.$refs.quickCreateModal;

        if (window.bootstrap && modalEl) {
          window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        }

        this.quickPost = {
          content: '',
          platforms: [],
          mediaFile: null,
          mediaPreview: null,
          mediaType: null,
          scheduleLater: false,
          scheduleAt: ''
        };

        this.pagination.currentPage = 1;
        this.fetchPosts();

        const message = this.t(formData.has('schedule_at') ? 'alerts.scheduled' : 'alerts.published');
        // Scheduled posts aren't public yet, so the share-preview page 404s
        // for them (Post::scopeShareable) - don't offer a share that can't work.
        const shareUrl = formData.has('schedule_at') ? null : this.snapchatShareUrl(data.results);

        if (window.Swal) {
          if (shareUrl) {
            window.Swal.fire({
              title: this.t('alerts.success'),
              icon: 'success',
              html: message +
                '<div class="mt-3 pt-2 border-top">' +
                  '<p class="text-muted small mb-2">' + this.t('alerts.snapchat_note') + '</p>' +
                  '<a href="#" class="btn btn-sm btn-outline-dark snapchat-share-button" data-share-url="' + shareUrl + '">' +
                    '<i class="fab fa-snapchat-ghost"></i> ' + this.t('alerts.share_snapchat') +
                  '</a>' +
                '</div>',
              didOpen: this.initSnapchatShareButtons
            });
          } else {
            window.Swal.fire(this.t('alerts.success'), message, 'success');
          }
        } else {
          appAlert({ type: 'success', message });
        }

        if (data.errors && data.errors.length) {
          const warning = this.quickPostErrorMessage(data);
          if (window.Swal) {
            window.Swal.fire(this.t('alerts.partial'), warning, 'warning');
          } else {
            appAlert({ type: 'warning', message: warning });
          }
        }

      }).catch((error) => {

        const message = this.quickPostErrorMessage(error.response && error.response.data);

        if (window.Swal) {
          window.Swal.fire(this.t('alerts.error'), message, 'error');
        } else {
          appError(message);
        }

      }).finally(() => {

        this.quickPostSubmitting = false;

      });

    }

  },

  watch:{

    activePlatform(){

      this.pagination.currentPage = 1;
      this.fetchPosts();

    },

    'filters.search'(){

      this.pagination.currentPage = 1;

      clearTimeout(this.searchDebounce);
      this.searchDebounce = setTimeout(() => {
        this.fetchPosts();
      }, 400);

    },

    'filters.status'(){

      this.pagination.currentPage = 1;
      this.fetchPosts();

    },

    'filters.sort'(){

      this.pagination.currentPage = 1;
      this.fetchPosts();

    }

  }

}
</script>
<style scoped>
.post-actions-btn{border:none;background:transparent;width:30px;height:30px;border-radius:8px;color:#8a92a3;display:inline-grid;place-items:center;cursor:pointer;transition:background .15s,color .15s}
.post-actions-btn:hover{background:#f1f3f7;color:#161b2b}
.post-actions-menu{min-width:220px;border-radius:12px;padding:6px;font-size:.84rem}
.post-actions-menu .dropdown-item{display:flex;align-items:center;gap:8px;border-radius:8px;padding:7px 10px}
.post-actions-menu .dropdown-item i{width:16px;color:#8a92a3;text-align:center}


.posts-dashboard{

  background:#F6F9FC;

  min-height:100vh;

  padding:30px;

}

.dashboard-header{

  background:white;

  border-radius:20px;

  padding:35px;

  display:flex;

  justify-content:space-between;

  align-items:center;

  margin-bottom:30px;

  box-shadow:0 8px 30px rgba(0,0,0,.05);

}

.page-badge{

  display:inline-block;

  background:#ECF2FF;

  color:#5D87FF;

  padding:8px 16px;

  border-radius:50px;

  font-size:13px;

  font-weight:600;

  margin-bottom:18px;

}

.page-title{

  font-size:34px;

  font-weight:700;

  color:#2A3547;

  margin-bottom:10px;

}

.page-subtitle{

  color:#7C8FAC;

  font-size:15px;

  margin:0;

}

.header-actions{

  display:flex;

  gap:12px;

}

.btn-create{

  border-radius:12px;

  padding:12px 28px;

  font-weight:600;

}

.btn{

  border-radius:12px;

  padding:12px 24px;

}
/* =====================================
   Platform Cards
===================================== */

.platform-grid{

  display:grid;

  grid-template-columns:repeat(auto-fill,minmax(280px,1fr));

  gap:24px;

  margin-bottom:35px;

}

.platform-card{

  background:#fff;

  border-radius:18px;

  padding:25px;

  transition:.3s;

  box-shadow:0 10px 30px rgba(0,0,0,.05);

  border:2px solid transparent;

}

.platform-card:hover{

  transform:translateY(-8px);

  box-shadow:0 20px 45px rgba(0,0,0,.08);

}

.platform-header{

  display:flex;

  justify-content:space-between;

  align-items:center;

  margin-bottom:25px;

}

.platform-icon{

  width:60px;

  height:60px;

  border-radius:16px;

  display:flex;

  align-items:center;

  justify-content:center;

  color:white;

  font-size:26px;

}

.connection-status{

  background:#ECFDF3;

  color:#16A34A;

  padding:5px 12px;

  border-radius:30px;

  font-size:12px;

  font-weight:600;

}

.platform-card h4{

  font-size:20px;

  color:#2A3547;

  margin-bottom:8px;

}

.platform-card h2{

  font-size:38px;

  font-weight:700;

  margin-bottom:5px;

  color:#111827;

}

.platform-card p{

  color:#7C8FAC;

  margin-bottom:25px;

}

.platform-footer{

  display:flex;

  justify-content:space-between;

  border-top:1px solid #EEF2F7;

  padding-top:18px;

  font-size:14px;

  font-weight:600;

}

.facebook .platform-icon{

  background:linear-gradient(180deg,#18ACFE,#0163E0);

}

.instagram .platform-icon{

  background:radial-gradient(circle at 30% 107%,#FDF497 0%,#FDF497 5%,#FD5949 45%,#D6249F 60%,#285AEB 90%);

}

.twitter .platform-icon{

  background:#000;

}

.linkedin .platform-icon{

  background:#0A66C2;

}

.tiktok .platform-icon{

  background:#000;

}

.youtube .platform-icon{

  background:linear-gradient(180deg,#FF3D3D,#E60000);

}

/* ========================================
   Toolbar
======================================== */

.toolbar{

  background:#fff;

  border-radius:18px;

  padding:20px 25px;

  display:flex;

  justify-content:space-between;

  align-items:center;

  margin-bottom:30px;

  box-shadow:0 8px 25px rgba(0,0,0,.05);

}

.toolbar-left{

  flex:1;

}

.toolbar-right{

  display:flex;

  gap:12px;

  align-items:center;

}

.search-box{

  width:380px;

  max-width:100%;

  position:relative;

}

.search-box i{

  position:absolute;

  inset-inline-start:18px;

  top:50%;

  transform:translateY(-50%);

  color:#94A3B8;

}

.search-box input{

  width:100%;

  height:48px;

  padding-inline-start:48px;

  border:1px solid #E5E7EB;

  border-radius:12px;

  outline:none;

  transition:.3s;

  background:#F8FAFC;

}

.search-box input:focus{

  border-color:#5D87FF;

  background:#fff;

}

.modern-select{

  height:48px;

  border:1px solid #E5E7EB;

  border-radius:12px;

  padding:0 16px;

  background:#fff;

  min-width:160px;

  outline:none;

}

.modern-btn{

  width:48px;

  height:48px;

  border-radius:12px;

  display:flex;

  justify-content:center;

  align-items:center;

}

.modern-btn.active{

  background:#5D87FF;

  color:white;

}


/* ==========================
   Posts
========================== */

.section-title{

  display:flex;

  justify-content:space-between;

  align-items:center;

  margin-bottom:20px;

}

.section-title h3{

  font-size:28px;

  color:#2A3547;

  margin:0;

}

.section-title p{

  color:#7C8FAC;

}

.posts-grid{

  display:grid;

  grid-template-columns:repeat(auto-fill,minmax(370px,1fr));

  gap:28px;

}

.posts-grid.list{

  display:flex;

  flex-direction:column;

  gap:18px;

}

.posts-grid.loading{

  opacity:0.5;

  pointer-events:none;

  transition:opacity 0.15s ease;

}

.posts-empty-state{

  padding:60px 20px;

  text-align:center;

  color:#8897AA;

  background:#fff;

  border-radius:12px;

}

.posts-grid.list .post-card{

  display:flex;

  flex-direction:row;

}

.posts-grid.list .post-image{

  width:260px;

  height:170px;

  flex-shrink:0;

}

.posts-grid.list .post-body{

  flex:1;

  display:flex;

  flex-direction:column;

  justify-content:center;

}

.posts-grid.list .post-body p{

  min-height:0;

}

.posts-grid.list .post-stats{

  margin:14px 0;

}

@media(max-width:768px){

  .posts-grid.list .post-card{

    flex-direction:column;

  }

  .posts-grid.list .post-image{

    width:100%;

    height:220px;

  }

}

.post-card{

  background:white;

  border-radius:18px;

  overflow:hidden;

  box-shadow:0 10px 25px rgba(0,0,0,.05);

  transition:.3s;

}

.post-card:hover{

  transform:translateY(-8px);

  box-shadow:0 20px 40px rgba(0,0,0,.10);

}

.post-image{

  position:relative;

  height:220px;

}

.post-image img{

  width:100%;

  height:100%;

  object-fit:cover;

}

.status-badge{

  position:absolute;

  top:18px;

  inset-inline-end:18px;

  padding:7px 16px;

  border-radius:30px;

  color:white;

  font-size:12px;

  font-weight:600;

}

.status-badge.published{

  background:#13DEB9;

}

.status-badge.scheduled{

  background:#FFAE1F;

}

.status-badge.failed{

  background:#FA896B;

}

.post-body{

  padding:22px;

}

.post-platform{

  display:flex;

  justify-content:space-between;

  margin-bottom:15px;

  font-weight:600;

}

.post-body h4{

  font-size:22px;

  margin-bottom:12px;

  color:#2A3547;

}

.post-body p{

  color:#7C8FAC;

  line-height:1.7;

  min-height:75px;

}

.post-stats{

  display:flex;

  justify-content:space-between;

  margin:22px 0;

  font-size:14px;

  color:#5D87FF;

}

.post-footer{

  border-top:1px solid #EDF2F7;

  padding-top:16px;

  display:flex;

  justify-content:space-between;

  color:#94A3B8;

  font-size:14px;

}

.platform-tabs {
  display: flex;
  gap: 16px;
  overflow-x: auto;
  padding-bottom: 10px;
  margin-bottom: 30px;
}

.platform-tab {
  min-width: 170px;
  background: #fff;
  border-radius: 14px;
  padding: 16px 20px;
  display: flex;
  align-items: center;
  cursor: pointer;
  transition: .25s;
  box-shadow: 0 5px 18px rgba(0,0,0,.05);
}

.platform-tab:hover {
  transform: translateY(-3px);
}

.platform-tab.active {
  background: #5D87FF;
  color: #fff;
}

.platform-tab-icon {
  width: 44px;
  height: 44px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 20px;
  margin-inline-end: 15px;
  flex-shrink: 0;
  transition: .25s;
}


.platform-info {
  display: flex;
  flex-direction: column;
}

.platform-info strong {
  font-size: 15px;
}

.platform-info small {
  opacity: .8;
}

.post-image img{

  transition:.4s;

}

.post-card:hover img{

  transform:scale(1.08);

}

/* ==========================
   Pagination
========================== */

.pagination-wrapper{

  margin-top:40px;

  display:flex;

  justify-content:space-between;

  align-items:center;

}

.pagination-info{

  color:#7C8FAC;

  font-size:15px;

}

.pagination{

  display:flex;

  gap:10px;

}

.page-btn{

  width:42px;

  height:42px;

  border:none;

  background:#fff;

  border-radius:10px;

  cursor:pointer;

  transition:.25s;

  box-shadow:0 5px 15px rgba(0,0,0,.05);

}

.page-btn:hover{

  background:#5D87FF;

  color:#fff;

}

.page-btn.active{

  background:#5D87FF;

  color:#fff;

}

.page-btn:disabled{

  opacity:.45;

  cursor:not-allowed;

}

.post-image video{

  width:100%;

  height:100%;

  object-fit:cover;

}

.media-type{

  position:absolute;

  inset-inline-start:18px;

  top:18px;

  width:42px;

  height:42px;

  border-radius:50%;

  background:rgba(0,0,0,.65);

  display:flex;

  align-items:center;

  justify-content:center;

  color:#fff;

  font-size:18px;

  backdrop-filter:blur(8px);

}

.video-wrapper{
  position:relative;
  width:100%;
  height:100%;
  overflow:hidden;
}

.video-wrapper video{
  width:100%;
  height:100%;
  object-fit:cover;
}

.play-button{

  position:absolute;

  left:50%;
  top:50%;

  transform:translate(-50%,-50%);

  width:72px;
  height:72px;

  border-radius:50%;

  background:rgba(255,255,255,.95);

  display:flex;
  justify-content:center;
  align-items:center;

  font-size:30px;

  color:#5D87FF;

  box-shadow:0 12px 35px rgba(0,0,0,.25);

  transition:.3s;
}

.post-card:hover .play-button{

  transform:translate(-50%,-50%) scale(1.15);

}

.play-button.reel{

  background:#E1306C;
  color:#fff;

}

.platform-icons{
  display:flex;
  align-items:center;
  flex-wrap:wrap;
  gap:6px;
}

.platform-account-pill{
  display:inline-flex;
  align-items:center;
  gap:8px;
  padding:6px 14px 6px 6px;
  border-radius:30px;
  border:1px solid #E5E7EB;
  text-decoration:none;
  transition:.2s;
  max-width:190px;
}

.platform-account-pill:hover{
  border-color:#5D87FF;
  box-shadow:0 2px 8px rgba(93,135,255,.15);
  text-decoration:none;
}

.platform-account-name{
  font-size:13px;
  font-weight:600;
  color:#2A3547;
  overflow:hidden;
  text-overflow:ellipsis;
  white-space:nowrap;
  max-width:140px;
}

/* ==========================
   Quick Composer
========================== */

.quick-composer{
  background:#fff;
  border-radius:16px;
  padding:16px 20px;
  display:flex;
  align-items:center;
  gap:14px;
  box-shadow:0 8px 25px rgba(0,0,0,.05);
  margin-bottom:24px;
  cursor:pointer;
  transition:.25s;
}

.quick-composer:hover{
  box-shadow:0 12px 30px rgba(0,0,0,.08);
}

.composer-avatar{
  width:44px;
  height:44px;
  border-radius:50%;
  background:#5D87FF;
  color:#fff;
  display:flex;
  align-items:center;
  justify-content:center;
  font-weight:700;
  flex-shrink:0;
}

.composer-input{
  flex:1;
  background:#F1F5F9;
  border-radius:30px;
  padding:12px 20px;
  color:#7C8FAC;
}

.composer-icons{
  display:flex;
  gap:16px;
  font-size:20px;
}

.text-only-card{
  height:100%;
  width:100%;
  display:flex;
  align-items:center;
  justify-content:center;
  text-align:center;
  padding:24px;
  background:linear-gradient(135deg,#5D87FF,#4f46e5);
  color:#fff;
  font-size:18px;
  font-weight:600;
  line-height:1.5;
}

/* ==========================
   Quick Create Modal
========================== */

.quick-create-modal{
  border-radius:18px;
  overflow:hidden;
  border:none;
}

.composer-user-row{
  display:flex;
  align-items:center;
  gap:12px;
  margin-bottom:16px;
}

.composer-audience{
  font-size:13px;
  color:#7C8FAC;
}

.quick-textarea{
  width:100%;
  border:none;
  outline:none;
  resize:none;
  font-size:18px;
  color:#2A3547;
}

.quick-media-preview{
  position:relative;
  margin-top:10px;
  border-radius:12px;
  overflow:hidden;
  max-height:260px;
}

.quick-media-preview img,
.quick-media-preview video{
  width:100%;
  max-height:260px;
  object-fit:cover;
}

.remove-media-btn{
  position:absolute;
  top:10px;
  inset-inline-end:10px;
  width:32px;
  height:32px;
  border-radius:50%;
  border:none;
  background:rgba(0,0,0,.6);
  color:#fff;
  display:flex;
  align-items:center;
  justify-content:center;
}

.quick-platform-label{
  margin-top:18px;
  margin-bottom:10px;
  font-weight:600;
  color:#2A3547;
  font-size:14px;
}

.quick-platform-select{
  display:flex;
  flex-wrap:wrap;
  gap:10px;
}

.quick-account-chip{
  display:flex;
  align-items:center;
  gap:8px;
  padding:6px 14px 6px 6px;
  border-radius:30px;
  border:1px solid #E5E7EB;
  cursor:pointer;
  font-size:13px;
  font-weight:600;
  color:#2A3547;
  transition:.2s;
}

.quick-account-chip.active{
  background:#5D87FF;
  border-color:#5D87FF;
  color:#fff;
}

.quick-account-name{
  max-width:140px;
  overflow:hidden;
  text-overflow:ellipsis;
  white-space:nowrap;
}

.quick-schedule-row{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:12px;
  margin-top:18px;
}

.quick-checkbox{
  display:flex;
  align-items:center;
  gap:8px;
  font-size:14px;
  color:#2A3547;
  margin:0;
}

.add-to-post-row{
  margin-top:18px;
  border:1px solid #E5E7EB;
  border-radius:12px;
  padding:12px 18px;
  display:flex;
  align-items:center;
  justify-content:space-between;
  font-weight:600;
  font-size:14px;
  color:#2A3547;
}

.add-to-post-icons{
  display:flex;
  gap:16px;
  font-size:20px;
  align-items:center;
}

.media-upload-btn{
  cursor:pointer;
  display:flex;
  margin:0;
}
.manage-btn{ display:inline-flex; align-items:center; gap:7px; width:auto !important; padding:0 14px; white-space:nowrap; font-size:.85rem; font-weight:600; }
.manage-btn:disabled{ opacity:.6; cursor:not-allowed; }
.post-error-text{ display:block; max-width:320px; white-space:normal; line-height:1.35; }
.bulk-bar{ display:flex; flex-wrap:wrap; align-items:center; gap:12px; margin:0 0 16px; padding:10px 14px; border-radius:12px; background:#EEF3FF; border:1px solid #CFDCFF; font-size:.85rem; color:#161B2B; }
.bulk-delete{ display:inline-flex; align-items:center; gap:6px; height:34px; padding:0 14px; border:0; border-radius:9px; background:#DC2626; color:#fff; font-weight:600; font-size:.82rem; cursor:pointer; }
.bulk-delete:disabled{ opacity:.5; cursor:not-allowed; }
.post-card{ position:relative; }
.post-card.selected{ outline:2px solid #004CFF; outline-offset:-2px; }
.post-select{ position:absolute; top:12px; inset-inline-start:12px; z-index:5; display:grid; place-items:center; width:30px; height:30px; border-radius:8px; background:rgba(255,255,255,.95); box-shadow:0 2px 8px rgba(16,24,40,.15); cursor:pointer; }
.post-select input{ width:17px; height:17px; accent-color:#004CFF; cursor:pointer; }
.post-date{ display:flex; align-items:center; gap:6px; margin:10px 0 2px; font-size:.75rem; color:#8A92A3; }
.status-badge.draft{ background:#F1F3F7; color:#64748B; }
.status-badge.pending, .status-badge.processing{ background:#EFF8FF; color:#175CD3; }
.post-actions-menu .dropdown-item.text-danger:hover{ background:#FEF3F2; }
.toolbar{ flex-wrap:wrap; gap:14px; }
.toolbar-left{ min-width:220px; }
.toolbar-left .search-box{ width:100%; max-width:380px; }
.search-box input{ box-sizing:border-box; }
.toolbar-right{ flex-wrap:wrap; }
</style>