import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createRouter, createWebHistory } from 'vue-router'
import SsoCallback from '@/views/SsoCallback.vue'
import api, { ssoService } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { savePendingLink } from '@/utils/ssoLink'

const USER = { success: true, data: { id: 1, display_name: '小明' } }
const page = { template: '<div />' }

let wrapper
let router

function ssoError(status, code) {
  return Object.assign(new Error(code), { response: { status, data: { code } } })
}

async function openCallback(url = '/sso/callback?ticket=TICKET') {
  window.history.replaceState(null, '', url)
  router = createRouter({
    history: createWebHistory(),
    routes: [
      { path: '/', component: page },
      { path: '/account', component: page },
      { path: '/sso/callback', component: SsoCallback }
    ]
  })
  await router.push(url)
  wrapper = mount(SsoCallback, { global: { plugins: [router] } })
}

describe('SsoCallback', () => {
  let getUser
  let loggedIn

  beforeEach(() => {
    sessionStorage.clear()
    localStorage.clear()
    setActivePinia(createPinia())
    for (const level of ['log', 'warn', 'error']) {
      vi.spyOn(console, level).mockImplementation(() => {})
    }
    loggedIn = false
    getUser = vi.spyOn(api, 'get').mockImplementation(async () => {
      if (!loggedIn) throw ssoError(401)
      return { data: USER }
    })
    vi.spyOn(ssoService, 'exchange').mockImplementation(async () => {
      loggedIn = true
    })
    vi.spyOn(ssoService, 'link').mockResolvedValue({})
  })

  afterEach(() => {
    wrapper?.unmount()
    vi.restoreAllMocks()
  })

  it('沒有 link token 時登入，確認登入狀態後導到首頁', async () => {
    await openCallback()
    await flushPromises()

    expect(ssoService.exchange).toHaveBeenCalledTimes(1)
    expect(ssoService.exchange).toHaveBeenCalledWith('TICKET')
    expect(ssoService.link).not.toHaveBeenCalled()
    expect(useAuthStore().isAuthenticated).toBe(true)
    expect(router.currentRoute.value.path).toBe('/')
  })

  it('掛載當下就從網址與 history state 移除 ticket，之後換頁也不會寫回', async () => {
    ssoService.exchange.mockRejectedValue(ssoError(400, 'invalid_ticket'))
    await openCallback()
    expect(window.location.href).not.toContain('TICKET')
    expect(JSON.stringify(window.history.state)).not.toContain('TICKET')

    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe('/sso/callback')

    const replaceState = vi.spyOn(window.history, 'replaceState')
    const pushState = vi.spyOn(window.history, 'pushState')
    await router.push('/')
    expect(pushState).toHaveBeenCalled()
    expect(JSON.stringify([...replaceState.mock.calls, ...pushState.mock.calls]))
      .not.toContain('TICKET')
  })

  it('有 link token 時綁定並導到帳號設定，token 立即刪除', async () => {
    loggedIn = true
    savePendingLink('LINK')
    await openCallback()
    expect(sessionStorage.length).toBe(0)
    await flushPromises()

    expect(ssoService.link).toHaveBeenCalledTimes(1)
    expect(ssoService.link).toHaveBeenCalledWith('TICKET', 'LINK')
    expect(ssoService.exchange).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/account')
  })

  it('綁定時登入已失效則不送出', async () => {
    savePendingLink('LINK')
    await openCallback()
    await flushPromises()

    expect(ssoService.link).not.toHaveBeenCalled()
    expect(ssoService.exchange).not.toHaveBeenCalled()
    expect(wrapper.get('[role="alert"]').text()).toContain('登入狀態已失效')
    expect(wrapper.text()).toContain('使用 LINE 登入')
  })

  it.each(['/sso/callback', '/sso/callback?ticket=', '/sso/callback?ticket=a&ticket=b'])(
    '缺少有效 ticket（%s）時不送出並說明',
    async (url) => {
      await openCallback(url)
      await flushPromises()

      expect(ssoService.exchange).not.toHaveBeenCalled()
      expect(wrapper.get('[role="alert"]').text()).toContain('缺少 Portal 登入憑證')
    }
  )

  it('等頁面載入時的認證檢查結束才送出 ticket', async () => {
    let finishCheck
    getUser.mockImplementationOnce(() => new Promise((_, reject) => {
      finishCheck = () => reject(ssoError(401))
    }))
    useAuthStore().checkAuth()
    await openCallback()
    await flushPromises()
    expect(wrapper.get('[role="status"]').text()).toContain('正在登入')
    expect(ssoService.exchange).not.toHaveBeenCalled()

    finishCheck()
    await flushPromises()
    expect(ssoService.exchange).toHaveBeenCalledTimes(1)
    expect(useAuthStore().isAuthenticated).toBe(true)
  })

  it('not_linked 顯示下一步與 LINE 登入按鈕', async () => {
    ssoService.exchange.mockRejectedValue(ssoError(403, 'not_linked'))
    await openCallback()
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text())
      .toContain('請先用 LINE 登入，再到帳號設定綁定 Portal')

    const login = vi.spyOn(useAuthStore(), 'login').mockImplementation(() => {})
    await wrapper.findAll('button').find(b => b.text() === '使用 LINE 登入').trigger('click')
    expect(login).toHaveBeenCalledTimes(1)
  })

  it.each([
    [503, 'sso_disabled', '未啟用'],
    [400, 'invalid_request', '不完整'],
    [400, 'invalid_ticket', '無效或已過期'],
    [409, 'ticket_used', '已使用過'],
    [403, 'account_disabled', '無法使用 Portal 登入'],
    [500, undefined, 'Portal 登入失敗']
  ])('登入失敗 %i %s 顯示說明且只送一次', async (status, code, text) => {
    ssoService.exchange.mockRejectedValue(ssoError(status, code))
    await openCallback()
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toContain(text)
    expect(ssoService.exchange).toHaveBeenCalledTimes(1)
  })

  it.each([
    [403, 'invalid_link_token', '綁定要求無效'],
    [409, 'portal_already_linked', '已綁定其他使用者'],
    [409, 'user_already_linked', '已綁定另一個 Portal 帳號'],
    [401, undefined, '登入狀態已失效']
  ])('綁定失敗 %i %s 顯示說明並可回帳號設定', async (status, code, text) => {
    loggedIn = true
    savePendingLink('LINK')
    ssoService.link.mockRejectedValue(ssoError(status, code))
    await openCallback()
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toContain(text)
    expect(wrapper.text()).toContain('回帳號設定')
    expect(ssoService.link).toHaveBeenCalledTimes(1)
  })
})
