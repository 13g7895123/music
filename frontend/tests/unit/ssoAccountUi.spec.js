import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import UserMenu from '@/components/UserMenu.vue'
import AccountSettings from '@/views/AccountSettings.vue'
import { ssoService } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { savePendingLink, takePendingLink } from '@/utils/ssoLink'

const LOGIN_URL = 'https://portal.example/?sso_target=music'
const enabledConfig = { data: { data: { enabled: true, login_url: LOGIN_URL } } }
const disabledConfig = { data: { data: { enabled: false, login_url: null } } }
const linked = {
  data: {
    data: {
      linked: true,
      portal_name: 'Portal 小明',
      linked_at: '2026-12-16 10:00:00',
      last_login_at: null
    }
  }
}
const unlinked = { data: { data: { linked: false } } }

let authStore
let wrapper
let location

async function render(component) {
  wrapper = mount(component, { global: { stubs: { RouterLink: RouterLinkStub } } })
  await flushPromises()
}

const button = text => wrapper.findAll('button').find(b => b.text() === text)

beforeEach(() => {
  sessionStorage.clear()
  setActivePinia(createPinia())
  authStore = useAuthStore()
  vi.spyOn(authStore, 'checkAuth').mockResolvedValue()
  location = { href: '' }
  vi.stubGlobal('location', location)
  vi.stubGlobal('confirm', vi.fn(() => true))
  vi.spyOn(ssoService, 'getConfig').mockResolvedValue(enabledConfig)
  vi.spyOn(ssoService, 'getLink').mockResolvedValue(unlinked)
})

afterEach(() => {
  wrapper?.unmount()
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('UserMenu', () => {
  it('未登入且 SSO 啟用時顯示 Portal 登入，點擊前清掉殘留 link token', async () => {
    savePendingLink('OLD')
    await render(UserMenu)
    expect(wrapper.find('.login-button').exists()).toBe(true)

    await button('Portal 登入').trigger('click')
    expect(takePendingLink()).toBe('')
    expect(location.href).toBe(LOGIN_URL)
  })

  it.each([
    ['停用', () => ssoService.getConfig.mockResolvedValue(disabledConfig)],
    ['讀取失敗', () => ssoService.getConfig.mockRejectedValue(new Error('network'))]
  ])('SSO %s時只顯示 LINE 登入', async (_, arrange) => {
    arrange()
    await render(UserMenu)
    expect(wrapper.findAll('button')).toHaveLength(1)
    expect(wrapper.find('.login-button').exists()).toBe(true)
    expect(wrapper.find('.has-portal').exists()).toBe(false)
  })

  it('已登入時名稱連到帳號設定，不顯示 Portal 登入', async () => {
    authStore.user = { display_name: '小明' }
    authStore.isAuthenticated = true
    await render(UserMenu)

    const accountLink = wrapper.getComponent(RouterLinkStub)
    expect(accountLink.props('to')).toBe('/account')
    expect(accountLink.text()).toContain('小明')
    expect(button('Portal 登入')).toBeUndefined()
  })
})

describe('AccountSettings', () => {
  beforeEach(() => {
    authStore.user = { display_name: '小明', avatar_url: 'https://img.example/a.png' }
    authStore.isAuthenticated = true
  })

  it('SSO 停用時顯示未啟用且沒有按鈕', async () => {
    ssoService.getConfig.mockResolvedValue(disabledConfig)
    await render(AccountSettings)

    expect(wrapper.text()).toContain('小明')
    expect(wrapper.get('img').attributes('src')).toBe('https://img.example/a.png')
    expect(wrapper.text()).toContain('未啟用')
    expect(wrapper.findAll('button')).toHaveLength(0)
    expect(ssoService.getLink).not.toHaveBeenCalled()
  })

  it('未綁定時可開始連結，保存 link token 後前往 Portal', async () => {
    vi.spyOn(ssoService, 'startLink').mockResolvedValue({
      data: { data: { login_url: LOGIN_URL, link_token: 'LINK' } }
    })
    await render(AccountSettings)
    await button('連結 Portal 帳號').trigger('click')
    await flushPromises()

    expect(takePendingLink()).toBe('LINK')
    expect(location.href).toBe(LOGIN_URL)
  })

  it('開始連結失敗時顯示錯誤且不離開頁面', async () => {
    vi.spyOn(ssoService, 'startLink').mockRejectedValue(new Error('network'))
    await render(AccountSettings)
    await button('連結 Portal 帳號').trigger('click')
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toContain('無法開始綁定')
    expect(location.href).toBe('')
  })

  it('已綁定時顯示資料，確認後才解除', async () => {
    ssoService.getLink.mockResolvedValue(linked)
    const unlink = vi.spyOn(ssoService, 'unlink').mockResolvedValue({})
    await render(AccountSettings)
    expect(wrapper.text()).toContain('Portal 小明')
    expect(wrapper.text()).toContain('尚未使用')
    // 後端時間是 UTC，需換算成當地時間
    expect(wrapper.text()).toContain(new Date(Date.UTC(2026, 11, 16, 10)).toLocaleString('zh-TW'))

    confirm.mockReturnValueOnce(false)
    await button('解除綁定').trigger('click')
    expect(unlink).not.toHaveBeenCalled()

    await button('解除綁定').trigger('click')
    await flushPromises()
    expect(unlink).toHaveBeenCalledTimes(1)
    expect(button('連結 Portal 帳號')).toBeDefined()
  })

  it('狀態載入失敗時可重新載入', async () => {
    ssoService.getConfig.mockRejectedValueOnce(new Error('network'))
    await render(AccountSettings)
    expect(wrapper.get('[role="alert"]').text()).toContain('無法載入')

    await button('重新載入').trigger('click')
    await flushPromises()
    expect(button('連結 Portal 帳號')).toBeDefined()
  })
})
