<template>
  <main class="account-settings">
    <h1>帳號設定</h1>

    <section class="card">
      <h2>LINE 帳號</h2>
      <div class="profile">
        <img
          v-if="authStore.userAvatar && !avatarFailed"
          :src="authStore.userAvatar"
          alt=""
          class="avatar"
          @error="avatarFailed = true"
        >
        <span
          v-else
          class="avatar avatar-placeholder"
          aria-hidden="true"
        >{{ authStore.userDisplayName.charAt(0).toUpperCase() || '?' }}</span>
        <span class="profile-name">{{ authStore.userDisplayName }}</span>
      </div>
    </section>

    <section class="card">
      <div class="card-header">
        <h2>Portal 帳號</h2>
        <span
          v-if="statusLabel"
          class="badge"
          :class="{ 'badge-active': enabled && link.linked }"
        >{{ statusLabel }}</span>
      </div>

      <p
        v-if="loading"
        class="description"
        role="status"
      >
        載入中…
      </p>

      <template v-else-if="loadFailed">
        <p
          class="description description-error"
          role="alert"
        >
          無法載入 Portal 綁定狀態。
        </p>
        <div class="actions">
          <BaseButton
            variant="outline-secondary"
            @click="loadStatus"
          >
            重新載入
          </BaseButton>
        </div>
      </template>

      <p
        v-else-if="!enabled"
        class="description"
        role="status"
      >
        Portal 登入目前未啟用。
      </p>

      <template v-else-if="link.linked">
        <dl class="details">
          <div>
            <dt>Portal 名稱</dt>
            <dd>{{ link.portal_name || '未提供' }}</dd>
          </div>
          <div>
            <dt>綁定時間</dt>
            <dd>{{ formatDate(link.linked_at) || '未提供' }}</dd>
          </div>
          <div>
            <dt>最後使用 Portal 登入</dt>
            <dd>{{ formatDate(link.last_login_at) || '尚未使用' }}</dd>
          </div>
        </dl>
        <div class="actions">
          <BaseButton
            variant="outline-secondary"
            :loading="submitting"
            @click="handleUnlink"
          >
            解除綁定
          </BaseButton>
        </div>
      </template>

      <template v-else>
        <p class="description">
          綁定後可以從 Portal 直接登入，並看到原本的播放清單。
        </p>
        <div class="actions">
          <BaseButton
            variant="primary"
            :loading="submitting"
            @click="handleLink"
          >
            連結 Portal 帳號
          </BaseButton>
        </div>
      </template>

      <p
        v-if="actionError"
        class="description description-error"
        role="alert"
      >
        {{ actionError }}
      </p>
    </section>
  </main>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import BaseButton from '@/components/BaseButton.vue'
import { useToast } from '@/composables/useToast'
import { ssoService } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { ssoErrorMessage } from '@/utils/ssoErrors'
import { clearPendingLink, savePendingLink } from '@/utils/ssoLink'

const authStore = useAuthStore()
const toast = useToast()

const loading = ref(true)
const loadFailed = ref(false)
const submitting = ref(false)
const avatarFailed = ref(false)
const actionError = ref('')
const enabled = ref(false)
const link = ref({ linked: false })

const statusLabel = computed(() => {
  if (loading.value || loadFailed.value) return ''
  if (!enabled.value) return '未啟用'
  return link.value.linked ? '已綁定' : '未綁定'
})

async function loadStatus() {
  loading.value = true
  loadFailed.value = false
  try {
    const config = await ssoService.getConfig()
    enabled.value = Boolean(config.data.data.enabled)
    if (enabled.value) {
      const status = await ssoService.getLink()
      link.value = status.data.data
    }
  } catch {
    loadFailed.value = true
  } finally {
    loading.value = false
  }
}

async function handleLink() {
  submitting.value = true
  actionError.value = ''
  try {
    const { data } = await ssoService.startLink()
    savePendingLink(data.data.link_token)
    window.location.href = data.data.login_url
  } catch (error) {
    clearPendingLink()
    actionError.value = ssoErrorMessage(error, '無法開始綁定，請稍後再試。')
  } finally {
    submitting.value = false
  }
}

async function handleUnlink() {
  if (!confirm('確定要解除 Portal 綁定嗎？解除後將無法從 Portal 登入這個帳號。')) return

  submitting.value = true
  actionError.value = ''
  try {
    await ssoService.unlink()
    link.value = { linked: false }
    toast.success('已解除 Portal 綁定')
  } catch (error) {
    actionError.value = ssoErrorMessage(error, '解除綁定失敗，請稍後再試。')
  } finally {
    submitting.value = false
  }
}

// 後端時間為 UTC（App::$appTimezone）且不帶時區標記，需補上 Z 才會換算成使用者當地時間
function formatDate(value) {
  if (!value) return ''
  return new Date(`${value.replace(' ', 'T')}Z`).toLocaleString('zh-TW')
}

onMounted(loadStatus)
</script>

<style scoped>
.account-settings {
  display: flex;
  flex-direction: column;
  gap: var(--space-5);
  max-width: 800px;
  margin: 0 auto;
  padding: var(--space-6);
}

h1 {
  margin: 0;
  font-size: var(--font-size-3xl);
  color: var(--text-primary);
}

.card {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  padding: var(--space-6);
  background: var(--surface);
  border: 1px solid var(--border-color);
  border-radius: var(--radius-xl);
  box-shadow: var(--shadow-sm);
}

.card h2 {
  margin: 0;
  font-size: var(--font-size-xl);
  color: var(--text-primary);
}

.card-header,
.profile {
  display: flex;
  align-items: center;
  gap: var(--space-3);
}

.avatar {
  flex-shrink: 0;
  width: 48px;
  height: 48px;
  border-radius: 50%;
  object-fit: cover;
}

.avatar-placeholder {
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 600;
  color: var(--ink-900);
  background: var(--amber-300);
}

.profile-name {
  min-width: 0;
  font-weight: 600;
  color: var(--text-primary);
  overflow-wrap: anywhere;
}

.badge {
  padding: 2px 10px;
  border-radius: var(--radius-full);
  font-size: var(--font-size-xs);
  font-weight: 700;
  background: var(--cream-300);
  color: var(--ink-700);
}

.badge-active {
  background: var(--color-success-alpha);
  color: #2c6f4b;
}

.description {
  margin: 0;
  line-height: 1.6;
  color: var(--text-secondary);
}

.description-error {
  color: var(--color-error-dark);
}

.details {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: var(--space-4);
  margin: 0;
}

.details dt {
  font-size: var(--font-size-sm);
  color: var(--text-secondary);
}

.details dd {
  margin: 0;
  color: var(--text-primary);
  overflow-wrap: anywhere;
}

.actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-3);
}

@media (max-width: 640px) {
  .account-settings {
    padding: var(--space-4);
  }

  .card {
    padding: var(--space-4);
  }
}
</style>
