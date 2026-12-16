import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { clearPendingLink, savePendingLink, takePendingLink } from '@/utils/ssoLink'

const TEN_MINUTES = 10 * 60 * 1000

describe('ssoLink 暫存', () => {
  beforeEach(() => {
    sessionStorage.clear()
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('取出後立即刪除，第二次取不到', () => {
    savePendingLink('link-token')
    expect(takePendingLink()).toBe('link-token')
    expect(sessionStorage.length).toBe(0)
    expect(takePendingLink()).toBe('')
  })

  it('未滿 10 分鐘可用，滿 10 分鐘視為不存在且仍會刪除', () => {
    savePendingLink('link-token')
    vi.advanceTimersByTime(TEN_MINUTES - 1)
    expect(takePendingLink()).toBe('link-token')

    savePendingLink('link-token')
    vi.advanceTimersByTime(TEN_MINUTES)
    expect(takePendingLink()).toBe('')
    expect(sessionStorage.length).toBe(0)
  })

  it('內容損壞或缺少建立時間時視為不存在', () => {
    savePendingLink('x')
    const key = sessionStorage.key(0)

    for (const raw of ['not-json', 'null', '{"token":"link-token"}']) {
      sessionStorage.setItem(key, raw)
      expect(takePendingLink()).toBe('')
      expect(sessionStorage.length).toBe(0)
    }
  })

  it('clearPendingLink 清掉殘留', () => {
    savePendingLink('link-token')
    clearPendingLink()
    expect(takePendingLink()).toBe('')
  })
})
