<template>
  <div class="removed-videos">
    <div class="header">
      <div class="header-top">
        <h1>
          <ArchiveBoxXMarkIcon class="header-icon" />
          失效影片移除紀錄
        </h1>
        <span
          v-if="!loading && !error && total > 0"
          class="badge"
        >
          共 {{ total }} 筆
        </span>
      </div>
      <p class="subtitle">
        播放時偵測到已刪除、私人或禁止嵌入的 YouTube 影片，系統會自動從影片庫與播放清單移除並記錄於此。
      </p>
    </div>

    <LoadingSpinner
      v-if="loading"
      size="large"
      message="載入移除紀錄中..."
    />

    <section
      v-else-if="error"
      class="card state-card state-error"
      role="alert"
    >
      <ExclamationTriangleIcon class="state-icon state-icon-error" />
      <h2>無法載入移除紀錄</h2>
      <p class="state-description">
        {{ error }}
      </p>
      <BaseButton
        variant="primary"
        @click="fetchLogs(currentPage)"
      >
        重試
      </BaseButton>
    </section>

    <section
      v-else-if="logs.length === 0"
      class="card state-card"
    >
      <VideoCameraSlashIcon class="state-icon" />
      <h2>目前沒有失效影片移除紀錄</h2>
      <p class="state-description">
        當播放清單中的影片確定失效並被自動移除時，詳細紀錄會顯示在這裡。
      </p>
    </section>

    <template v-else>
      <ul class="log-list">
        <li
          v-for="item in logs"
          :key="item.id"
          class="card log-card"
        >
          <div class="thumb-wrapper">
            <img
              v-if="item.thumbnail_url && !failedThumbnails.has(item.id)"
              :src="item.thumbnail_url"
              :alt="item.title"
              class="thumbnail"
              @error="handleThumbnailError(item.id)"
            >
            <div
              v-else
              class="thumbnail-placeholder"
              aria-label="縮圖無法載入"
            >
              <FilmIcon class="placeholder-icon" />
            </div>
          </div>

          <div class="log-content">
            <div class="log-title-row">
              <h2 class="log-title">
                {{ item.title }}
              </h2>
              <span class="reason-badge">
                {{ formatReason(item.reason) }}
              </span>
            </div>

            <div class="log-meta">
              <span class="meta-item">
                <UserIcon class="meta-icon" />
                {{ item.channel_name || '未知頻道' }}
              </span>
              <span class="meta-item">
                <ClockIcon class="meta-icon" />
                {{ formatDate(item.created_at) }}
              </span>
            </div>

            <div class="playlists-row">
              <span class="playlists-label">
                <QueueListIcon class="meta-icon" />
                原本所在清單：
              </span>
              <div
                v-if="item.playlists && item.playlists.length > 0"
                class="playlist-chips"
              >
                <span
                  v-for="pl in item.playlists"
                  :key="pl.id"
                  class="playlist-chip"
                >
                  {{ pl.name }}
                </span>
              </div>
              <span
                v-else
                class="playlists-empty"
              >
                未加入任何播放清單
              </span>
            </div>

            <div class="log-actions">
              <a
                :href="getYoutubeUrl(item)"
                target="_blank"
                rel="noopener noreferrer"
                class="youtube-link"
              >
                <ArrowTopRightOnSquareIcon class="link-icon" />
                在 YouTube 開啟
              </a>
            </div>
          </div>
        </li>
      </ul>

      <div
        v-if="totalPages > 1"
        class="pagination"
      >
        <BaseButton
          variant="secondary"
          :disabled="currentPage <= 1"
          @click="fetchLogs(currentPage - 1)"
        >
          上一頁
        </BaseButton>
        <span class="pagination-info">
          第 {{ currentPage }} / {{ totalPages }} 頁
        </span>
        <BaseButton
          variant="secondary"
          :disabled="currentPage >= totalPages"
          @click="fetchLogs(currentPage + 1)"
        >
          下一頁
        </BaseButton>
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  ArchiveBoxXMarkIcon,
  ExclamationTriangleIcon,
  VideoCameraSlashIcon,
  FilmIcon,
  UserIcon,
  ClockIcon,
  QueueListIcon,
  ArrowTopRightOnSquareIcon,
} from '@heroicons/vue/24/outline'
import { removedVideoService } from '@/services/api'
import BaseButton from '@/components/BaseButton.vue'
import LoadingSpinner from '@/components/LoadingSpinner.vue'

const REASON_LABELS = {
  not_found: '影片不存在或已刪除',
  embed_restricted: '私人影片或禁止嵌入',
  private: '私人影片',
}

const logs = ref([])
const loading = ref(true)
const error = ref(null)
const currentPage = ref(1)
const perPage = ref(20)
const total = ref(0)
const totalPagesFromApi = ref(null)
const failedThumbnails = ref(new Set())

const totalPages = computed(() => {
  if (totalPagesFromApi.value && totalPagesFromApi.value > 0) {
    return totalPagesFromApi.value
  }
  return Math.max(1, Math.ceil(total.value / perPage.value))
})

function formatReason(reason) {
  return REASON_LABELS[reason] || reason || '未知原因'
}

function formatDate(value) {
  if (!value) return '-'
  let normalized = value
  if (typeof value === 'string') {
    normalized = value.trim().replace(' ', 'T')
    const hasTimezone = /(?:Z|[+-]\d{2}:?\d{2})$/i.test(normalized)
    if (!hasTimezone && normalized.includes('T')) {
      normalized = `${normalized}Z`
    }
  }
  const date = new Date(normalized)
  if (Number.isNaN(date.getTime())) return String(value)
  return date.toLocaleString('zh-TW')
}

function getYoutubeUrl(item) {
  if (item.youtube_url) return item.youtube_url
  return `https://www.youtube.com/watch?v=${encodeURIComponent(item.video_id || '')}`
}

function handleThumbnailError(id) {
  const next = new Set(failedThumbnails.value)
  next.add(id)
  failedThumbnails.value = next
}

function extractErrorMessage(err) {
  return (
    err?.response?.data?.messages?.error ||
    err?.response?.data?.message ||
    err?.message ||
    '載入資料時發生錯誤，請稍後再試'
  )
}

async function fetchLogs(page = 1) {
  loading.value = true
  error.value = null
  try {
    const response = await removedVideoService.getLogs(page, perPage.value)
    logs.value = response.data.data || []
    const pagination = response.data.pagination || {}
    currentPage.value = pagination.page || page
    total.value = pagination.total ?? logs.value.length
    totalPagesFromApi.value = pagination.total_pages ?? null
    failedThumbnails.value = new Set()
  } catch (err) {
    console.error('Failed to load removed video logs:', err)
    error.value = extractErrorMessage(err)
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  fetchLogs(1)
})
</script>

<style scoped>
.removed-videos {
  padding: 24px;
  max-width: 800px;
  margin: 0 auto;
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
}

.header-top {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  flex-wrap: wrap;
  margin-bottom: var(--space-2);
}

.header h1 {
  display: flex;
  align-items: center;
  gap: var(--space-3);
  margin: 0;
  font-size: var(--font-size-3xl);
  color: var(--text-primary);
}

.header-icon {
  width: var(--icon-xl);
  height: var(--icon-xl);
  color: var(--color-brand-primary);
  flex-shrink: 0;
}

.subtitle {
  margin: 0;
  color: var(--text-secondary);
  line-height: 1.6;
}

.badge {
  padding: 2px 10px;
  border-radius: var(--radius-full);
  font-size: var(--font-size-xs);
  font-weight: 700;
  background: var(--cream-300);
  color: var(--ink-700);
}

.card {
  background: var(--surface);
  border: 1px solid var(--border-color);
  border-radius: var(--radius-xl);
  padding: var(--space-5);
  box-shadow: var(--shadow-sm);
}

.state-card {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  gap: var(--space-3);
  padding: var(--space-10) var(--space-5);
}

.state-card h2 {
  margin: 0;
  font-size: var(--font-size-xl);
  color: var(--text-primary);
}

.state-description {
  margin: 0;
  color: var(--text-secondary);
  max-width: 460px;
  line-height: 1.6;
}

.state-icon {
  width: 48px;
  height: 48px;
  color: var(--ink-300);
}

.state-icon-error {
  color: var(--color-error);
}

.log-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.log-card {
  display: flex;
  gap: var(--space-4);
  align-items: flex-start;
}

.thumb-wrapper {
  width: 160px;
  aspect-ratio: 16 / 9;
  flex-shrink: 0;
  border-radius: var(--radius-md);
  overflow: hidden;
  background: var(--cream-200);
  border: 1px solid var(--border-color);
}

.thumbnail {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.thumbnail-placeholder {
  width: 100%;
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  background: var(--cream-200);
  color: var(--ink-300);
}

.placeholder-icon {
  width: 36px;
  height: 36px;
}

.log-content {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.log-title-row {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-2);
  flex-wrap: wrap;
}

.log-title {
  margin: 0;
  font-size: var(--font-size-base);
  font-weight: var(--font-weight-bold);
  color: var(--text-primary);
  line-height: 1.4;
  overflow-wrap: anywhere;
  word-break: break-word;
  flex: 1;
  min-width: 0;
}

.reason-badge {
  display: inline-flex;
  align-items: center;
  padding: 2px 10px;
  border-radius: var(--radius-full);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-semibold);
  background: var(--color-error-alpha);
  color: var(--color-error-dark);
  white-space: nowrap;
  flex-shrink: 0;
}

.log-meta {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2) var(--space-4);
  color: var(--text-secondary);
  font-size: var(--font-size-sm);
}

.meta-item {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  min-width: 0;
  overflow-wrap: anywhere;
}

.meta-icon {
  width: var(--icon-sm);
  height: var(--icon-sm);
  flex-shrink: 0;
  color: var(--ink-300);
}

.playlists-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-2);
  font-size: var(--font-size-sm);
}

.playlists-label {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  color: var(--text-secondary);
}

.playlist-chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-1);
}

.playlist-chip {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: var(--radius-sm);
  background: var(--cream-200);
  border: 1px solid var(--border-color);
  color: var(--text-primary);
  font-size: var(--font-size-xs);
  font-weight: var(--font-weight-medium);
  overflow-wrap: anywhere;
}

.playlists-empty {
  color: var(--text-tertiary);
  font-size: var(--font-size-xs);
}

.log-actions {
  margin-top: var(--space-1);
  display: flex;
  align-items: center;
}

.youtube-link {
  display: inline-flex;
  align-items: center;
  gap: var(--space-1);
  font-size: var(--font-size-sm);
  font-weight: var(--font-weight-semibold);
  color: var(--amber-700);
  text-decoration: none;
  padding: 4px 10px;
  border-radius: var(--radius-full);
  background: rgba(224, 141, 90, 0.12);
  transition: background var(--transition-fast), color var(--transition-fast);
}

.youtube-link:hover {
  background: rgba(224, 141, 90, 0.22);
  color: var(--ink-900);
}

.link-icon {
  width: var(--icon-sm);
  height: var(--icon-sm);
  flex-shrink: 0;
}

.pagination {
  display: flex;
  justify-content: center;
  align-items: center;
  gap: var(--space-4);
  flex-wrap: wrap;
}

.pagination-info {
  font-size: var(--font-size-sm);
  color: var(--text-secondary);
}

@media (max-width: 640px) {
  .removed-videos {
    padding: 16px;
  }

  .header h1 {
    font-size: var(--font-size-2xl);
  }

  .card {
    padding: var(--space-4);
  }

  .log-card {
    flex-direction: column;
  }

  .thumb-wrapper {
    width: 100%;
  }
}
</style>
