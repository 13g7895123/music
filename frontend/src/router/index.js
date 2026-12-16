import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '../stores/auth'

/**
 * 認證守衛：檢查用戶是否已登入
 */
async function requireAuth(to, from, next) {
  const authStore = useAuthStore()

  // 尚未確認登入時先檢查；已有檢查在進行中則等它的結果，避免直接開啟或重新整理時誤判為未登入
  if (!authStore.isAuthenticated) {
    await authStore.checkAuth()
  }

  if (authStore.isAuthenticated) {
    next()
  } else {
    // 未登入，重定向到首頁並顯示提示
    next({
      path: '/',
      query: { requireAuth: '1', from: to.path }
    })
  }
}

const routes = [
  {
    path: '/',
    name: 'Home',
    component: () => import('../views/Home.vue')
  },
  {
    path: '/sso/callback',
    name: 'SsoCallback',
    component: () => import('../views/SsoCallback.vue')
    // 不需要認證：Portal 帶一次性 ticket 導回這裡
  },
  {
    path: '/account',
    name: 'AccountSettings',
    component: () => import('../views/AccountSettings.vue'),
    beforeEnter: requireAuth
  },
  {
    path: '/playlists',
    name: 'PlaylistManager',
    component: () => import('../views/PlaylistManager.vue'),
    beforeEnter: requireAuth
  },
  {
    path: '/playlists/:id',
    name: 'PlaylistDetail',
    component: () => import('../views/PlaylistDetail.vue'),
    beforeEnter: requireAuth
  },
  {
    path: '/library',
    name: 'VideoLibrary',
    component: () => import('../views/VideoLibrary.vue'),
    beforeEnter: requireAuth
  },
  {
    path: '/extension',
    name: 'ExtensionSettings',
    component: () => import('../views/ExtensionSettings.vue'),
    beforeEnter: requireAuth
  },
  {
    path: '/showcase-settings',
    name: 'ShowcaseSettings',
    component: () => import('../views/ShowcaseSettings.vue'),
    beforeEnter: requireAuth
  }
]

const router = createRouter({
  history: createWebHistory(),
  routes
})

export default router
