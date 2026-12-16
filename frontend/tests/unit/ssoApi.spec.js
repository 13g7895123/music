import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { AxiosError } from 'axios'
import api, { ssoService } from '@/services/api'

const originalAdapter = api.defaults.adapter

function respondWith(status, data = {}) {
  const adapter = vi.fn(async (config) => {
    const response = { status, data, headers: { 'x-secret': 'SECRET-HEADER' }, config }
    if (status < 400) return response
    throw new AxiosError('failed', 'ERR', config, null, response)
  })
  api.defaults.adapter = adapter
  return adapter
}

describe('ssoService', () => {
  let logs

  beforeEach(() => {
    logs = ['log', 'warn', 'error'].map(level =>
      vi.spyOn(console, level).mockImplementation(() => {})
    )
  })

  afterEach(() => {
    api.defaults.adapter = originalAdapter
    vi.restoreAllMocks()
  })

  it.each([
    ['getConfig', [], 'get', '/auth/sso/config', undefined],
    ['exchange', ['T'], 'post', '/auth/sso/exchange', { ticket: 'T' }],
    ['getLink', [], 'get', '/auth/sso/link', undefined],
    ['startLink', [], 'post', '/auth/sso/link/start', undefined],
    ['link', ['T', 'L'], 'post', '/auth/sso/link', { ticket: 'T', link_token: 'L' }],
    ['unlink', [], 'delete', '/auth/sso/link', undefined]
  ])('%s 依合約送出', async (name, args, method, url, body) => {
    const adapter = respondWith(200)
    await ssoService[name](...args)

    const config = adapter.mock.calls[0][0]
    expect(config.method).toBe(method)
    expect(config.url).toBe(url)
    expect(config.data ? JSON.parse(config.data) : undefined).toEqual(body)
  })

  it.each([200, 400, 401])('status %i 時 console 不含憑證、請求或回應內容', async (status) => {
    respondWith(status, { token: 'SECRET-RESPONSE' })
    await ssoService.link('SECRET-TICKET', 'SECRET-LINK').catch(() => {})

    const printed = JSON.stringify(logs.flatMap(spy => spy.mock.calls))
    expect(printed).toContain('/auth/sso/link')
    expect(printed).not.toContain('SECRET')
  })

  it.each(['exchange', 'link'])('%s 收到 401 不刷新也不重送', async (name) => {
    const adapter = respondWith(401)
    await expect(ssoService[name]('T', 'L')).rejects.toThrow()
    expect(adapter).toHaveBeenCalledTimes(1)
  })
})
