import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import RemovedVideos from '@/views/RemovedVideos.vue'
import { removedVideoService } from '@/services/api'

vi.mock('@/services/api', () => ({
  removedVideoService: {
    getLogs: vi.fn(),
  },
}))

describe('RemovedVideos.vue', () => {
  afterEach(() => {
    vi.clearAllMocks()
  })

  it('將沒有時區標記的 UTC created_at 字串補上 Z 解析後轉成當地時間顯示', async () => {
    const utcTimestamp = '2026-12-21 07:08:42'
    const expectedFormatted = new Date('2026-12-21T07:08:42Z').toLocaleString('zh-TW')
    const wrongLocalFormatted = new Date('2026-12-21T07:08:42').toLocaleString('zh-TW')

    removedVideoService.getLogs.mockResolvedValueOnce({
      data: {
        data: [
          {
            id: 1,
            video_id: 'abc123',
            title: '測試失效影片',
            youtube_url: 'https://www.youtube.com/watch?v=abc123',
            thumbnail_url: null,
            channel_name: '測試頻道',
            reason: 'not_found',
            player_error_code: 100,
            http_status: 404,
            playlists: [],
            created_at: utcTimestamp,
          },
        ],
        pagination: { total: 1, page: 1, per_page: 20, total_pages: 1 },
      },
    })

    const wrapper = mount(RemovedVideos)
    await flushPromises()

    expect(wrapper.text()).toContain(expectedFormatted)
    if (expectedFormatted !== wrongLocalFormatted) {
      expect(wrapper.text()).not.toContain(wrongLocalFormatted)
    }
  })
})
