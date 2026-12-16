import { describe, it, expect, afterEach, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import router from '@/router'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'

describe('router', () => {
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('認證檢查進行中時等待結果，不會誤導回首頁', async () => {
    vi.spyOn(console, 'log').mockImplementation(() => {})
    setActivePinia(createPinia())
    let respond
    const get = vi.spyOn(api, 'get').mockReturnValue(new Promise(resolve => {
      respond = () => resolve({ data: { success: true, data: { id: 1 } } })
    }))

    useAuthStore().checkAuth()
    const navigation = router.push('/account')
    respond()
    await navigation

    expect(router.currentRoute.value.path).toBe('/account')
    expect(get).toHaveBeenCalledTimes(1)
  })

  it('/line-logs 已移除', () => {
    expect(router.resolve('/line-logs').matched).toHaveLength(0)
  })
})
