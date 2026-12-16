<template>
  <div class="user-menu">
    <!-- 載入中狀態 -->
    <div v-if="authStore.isLoading" class="loading-skeleton">
      <div class="skeleton-circle"></div>
    </div>

    <!-- 已登入狀態 -->
    <div v-else-if="authStore.isAuthenticated" class="user-info">
      <!-- 頭像與名稱：進入帳號設定 -->
      <router-link
        to="/account"
        class="account-link"
        title="帳號設定"
        :aria-label="`帳號設定：${authStore.userDisplayName}`"
      >
        <img
          v-if="authStore.userAvatar"
          :src="authStore.userAvatar"
          alt=""
          class="user-avatar"
          @error="handleAvatarError"
        >
        <span
          v-else
          class="user-avatar-placeholder"
        >
          {{ getInitial(authStore.userDisplayName) }}
        </span>
        <span class="user-name">{{ authStore.userDisplayName }}</span>
      </router-link>

      <!-- 登出按鈕 -->
      <button
        class="logout-button"
        @click="handleLogout"
        title="登出"
      >
        <svg
          xmlns="http://www.w3.org/2000/svg"
          viewBox="0 0 24 24"
          fill="currentColor"
        >
          <path d="M17 7l-1.41 1.41L18.17 11H8v2h10.17l-2.58 2.58L17 17l5-5zM4 5h8V3H4c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h8v-2H4V5z"/>
        </svg>
      </button>
    </div>

    <!-- 未登入狀態 -->
    <div
      v-else
      class="guest-actions"
      :class="{ 'has-portal': portalLoginUrl }"
    >
      <button
        class="login-button"
        @click="handleLogin"
      >
        <svg
          xmlns="http://www.w3.org/2000/svg"
          viewBox="0 0 24 24"
          fill="currentColor"
          class="line-icon"
        >
          <path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 3c1.93 0 3.5 1.57 3.5 3.5S13.93 13 12 13s-3.5-1.57-3.5-3.5S10.07 6 12 6zm7 13H5v-.23c0-.62.28-1.2.76-1.58C7.47 15.82 9.64 15 12 15s4.53.82 6.24 2.19c.48.38.76.97.76 1.58V19z"/>
        </svg>
        {{ loginButtonText }}
      </button>
      <button
        v-if="portalLoginUrl"
        type="button"
        class="portal-button"
        @click="handlePortalLogin"
      >
        Portal 登入
      </button>
    </div>
  </div>
</template>

<script setup>
import { onMounted, computed, ref } from 'vue'
import { useAuthStore } from '../stores/auth'
import { ssoService } from '../services/api'
import { clearPendingLink } from '../utils/ssoLink'

const authStore = useAuthStore()

// Portal 登入網址；空字串表示 SSO 未啟用或設定讀取失敗，只顯示 LINE 登入
const portalLoginUrl = ref('')

/**
 * 登入按鈕文字（根據認證模式顯示）
 */
const loginButtonText = computed(() => {
  const authMode = import.meta.env.VITE_AUTH_MODE || 'line'
  return authMode === 'mock' ? '登入' : 'LINE 登入'
})

/**
 * 元件掛載時檢查認證狀態
 */
onMounted(async () => {
  await authStore.checkAuth()
  if (!authStore.isAuthenticated) {
    await loadSsoConfig()
  }
})

async function loadSsoConfig() {
  try {
    const { data } = await ssoService.getConfig()
    portalLoginUrl.value = (data.data?.enabled && data.data.login_url) || ''
  } catch {
    portalLoginUrl.value = ''
  }
}

/**
 * 處理登入
 */
function handleLogin() {
  authStore.login()
}

/**
 * Portal 登入：先清掉殘留的 link token，避免 callback 誤判為綁定流程
 */
function handlePortalLogin() {
  clearPendingLink()
  window.location.href = portalLoginUrl.value
}

/**
 * 處理登出
 */
async function handleLogout() {
  if (confirm('確定要登出嗎？')) {
    await authStore.logout()
  }
}

/**
 * 取得用戶名稱首字母（用於頭像佔位符）
 */
function getInitial(name) {
  if (!name) return '?'
  return name.charAt(0).toUpperCase()
}

/**
 * 處理頭像載入錯誤
 */
function handleAvatarError(event) {
  event.target.style.display = 'none'
}
</script>

<style scoped>
.user-menu {
  display: flex;
  align-items: center;
}

/* 載入骨架屏 */
.loading-skeleton {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.skeleton-circle {
  width: 40px;
  height: 40px;
  border-radius: 50%;
  background: linear-gradient(90deg, var(--cream-200) 25%, var(--line) 50%, var(--cream-200) 75%);
  background-size: 200% 100%;
  animation: loading 1.5s infinite;
}

@keyframes loading {
  0% {
    background-position: 200% 0;
  }
  100% {
    background-position: -200% 0;
  }
}

/* 已登入用戶資訊 */
.user-info {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding: 0.5rem 1rem;
  background-color: var(--cream-200);
  border-radius: var(--radius-full, 9999px);
  transition: background-color 0.2s ease;
}

.user-info:hover {
  background-color: #eeeeee;
}

.account-link {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  min-width: 44px;
  min-height: 44px;
  justify-content: center;
  color: inherit;
  text-decoration: none;
  border-radius: var(--radius-full, 9999px);
}

.user-avatar,
.user-avatar-placeholder {
  width: 40px;
  height: 40px;
  border-radius: 50%;
  flex-shrink: 0;
}

.user-avatar {
  object-fit: cover;
  border: 2px solid #ffffff;
  box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
}

.user-avatar-placeholder {
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(135deg, var(--amber-500) 0%, #764ba2 100%);
  color: #ffffff;
  font-weight: 600;
  font-size: 1.125rem;
  border: 2px solid #ffffff;
  box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
}

.user-name {
  font-size: 0.9375rem;
  font-weight: 500;
  color: var(--ink-900);
  max-width: 120px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.logout-button {
  width: 32px;
  height: 32px;
  padding: 0;
  background-color: transparent;
  border: none;
  border-radius: var(--radius-sm, 4px);
  cursor: pointer;
  color: #757575;
  transition: all 0.2s ease;
  display: flex;
  align-items: center;
  justify-content: center;
}

.logout-button:hover {
  background-color: #ffebee;
  color: #ff0000;
}

.logout-button:active {
  transform: scale(0.95);
}

.logout-button svg {
  width: 20px;
  height: 20px;
}

/* 訪客登入按鈕 */
.guest-actions {
  display: flex;
  gap: 0.75rem;
}

.login-button {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.625rem 1.25rem;
  font-size: 0.9375rem;
  font-weight: 600;
  color: #ffffff;
  background: linear-gradient(135deg, #3F9E6B 0%, #35895C 100%);
  border: none;
  border-radius: var(--radius-full, 9999px);
  cursor: pointer;
  transition: all 0.2s ease;
  box-shadow: 0 2px 8px rgba(0, 185, 0, 0.3);
}

.login-button:hover {
  background: linear-gradient(135deg, #47AE77 0%, #3F9E6B 100%);
  box-shadow: 0 6px 16px rgba(63, 158, 107, 0.32);
  transform: translateY(-1px);
}

.login-button:active {
  transform: translateY(0);
  box-shadow: 0 2px 6px rgba(0, 185, 0, 0.3);
}

.portal-button {
  padding: 0.625rem 1.25rem;
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--ink-700);
  background: var(--surface);
  border: 1px solid var(--cream-400);
  border-radius: var(--radius-full, 9999px);
  white-space: nowrap;
  cursor: pointer;
  transition: background-color 0.2s ease;
}

.portal-button:hover {
  background: var(--cream-200);
}

.has-portal .login-button,
.has-portal .portal-button {
  min-height: 44px;
  white-space: nowrap;
}

.line-icon {
  width: 20px;
  height: 20px;
}

/* 響應式設計 */
@media (max-width: 768px) {
  .user-name {
    display: none;
  }

  .user-info {
    padding: 0.5rem;
    gap: 0.5rem;
  }

  .login-button {
    padding: 0.5rem 1rem;
    font-size: 0.875rem;
  }

  .login-button span {
    display: none;
  }

  .guest-actions {
    gap: 0.5rem;
  }

  .portal-button {
    padding: 0.5rem 0.75rem;
    font-size: 0.875rem;
  }

  .has-portal .login-button {
    padding: 0.5rem 0.75rem;
  }
}
</style>
