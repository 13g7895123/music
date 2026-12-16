<template>
  <main class="sso-callback">
    <section class="card">
      <h1>{{ isLinking ? '綁定 Portal 帳號' : 'Portal 登入' }}</h1>

      <p
        v-if="!errorText"
        class="message"
        role="status"
      >
        {{ isLinking ? '正在綁定，請稍候…' : '正在登入，請稍候…' }}
      </p>

      <template v-else>
        <p
          class="message message-error"
          role="alert"
        >
          {{ errorText }}
        </p>
        <div class="actions">
          <BaseButton
            v-if="canReturnToAccount"
            variant="primary"
            @click="router.push('/account')"
          >
            回帳號設定
          </BaseButton>
          <BaseButton
            v-else
            variant="primary"
            @click="authStore.login()"
          >
            使用 LINE 登入
          </BaseButton>
          <BaseButton
            variant="outline-secondary"
            @click="router.push('/')"
          >
            回首頁
          </BaseButton>
        </div>
      </template>
    </section>
  </main>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import BaseButton from '@/components/BaseButton.vue'
import { useToast } from '@/composables/useToast'
import { ssoService } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { ssoErrorMessage } from '@/utils/ssoErrors'
import { takePendingLink } from '@/utils/ssoLink'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const toast = useToast()

const isLinking = ref(false)
const errorText = ref('')
const canReturnToAccount = computed(() => isLinking.value && authStore.isAuthenticated)

/**
 * 取出 ticket 並立刻從網址移除。
 * vue-router 的 history.state.current 也存有含 ticket 的網址，換頁時會寫回瀏覽紀錄，需一併清掉。
 */
function takeTicket() {
  const { ticket } = route.query
  window.history.replaceState({ ...window.history.state, current: route.path }, '', route.path)
  return typeof ticket === 'string' ? ticket : ''
}

async function completeLink(ticket, linkToken) {
  if (!authStore.isAuthenticated) {
    errorText.value = '登入狀態已失效，請用 LINE 登入後，再到帳號設定重新綁定。'
    return
  }

  try {
    await ssoService.link(ticket, linkToken)
  } catch (error) {
    errorText.value = ssoErrorMessage(error, '綁定失敗，請回帳號設定重新操作。')
    return
  }

  toast.success('已綁定 Portal 帳號')
  await router.replace('/account')
}

async function completeLogin(ticket) {
  try {
    await ssoService.exchange(ticket)
  } catch (error) {
    errorText.value = ssoErrorMessage(error, 'Portal 登入失敗，請從 Portal 重新操作。')
    return
  }

  await authStore.checkAuth()
  if (!authStore.isAuthenticated) {
    errorText.value = '無法確認登入狀態，請從 Portal 重新登入。'
    return
  }
  await router.replace('/')
}

onMounted(async () => {
  const ticket = takeTicket()
  const linkToken = takePendingLink()
  isLinking.value = Boolean(linkToken)

  // 同步 vue-router 內部的目前路由，避免 ticket 留在 route.query 與下一頁的 history.state.back
  await router.replace({ path: route.path })

  // 等頁面載入時的認證檢查（含 token 刷新）結束，避免它的結果蓋掉接下來建立的登入狀態
  await authStore.checkAuth()

  if (!ticket) {
    errorText.value = isLinking.value
      ? '缺少 Portal 登入憑證，請回帳號設定重新綁定。'
      : '缺少 Portal 登入憑證，請從 Portal 重新操作。'
    return
  }

  if (linkToken) {
    await completeLink(ticket, linkToken)
  } else {
    await completeLogin(ticket)
  }
})
</script>

<style scoped>
.sso-callback {
  max-width: 480px;
  margin: 0 auto;
  padding: var(--space-12) var(--space-4);
}

.card {
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  padding: var(--space-6);
  text-align: center;
  background: var(--surface);
  border: 1px solid var(--border-color);
  border-radius: var(--radius-xl);
  box-shadow: var(--shadow-sm);
}

h1 {
  margin: 0;
  font-size: var(--font-size-xl);
  color: var(--text-primary);
}

.message {
  margin: 0;
  line-height: 1.6;
  color: var(--text-secondary);
}

.message-error {
  color: var(--color-error-dark);
}

.actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: var(--space-3);
}
</style>
