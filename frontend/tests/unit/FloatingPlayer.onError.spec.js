import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { setActivePinia, createPinia } from 'pinia'
import FloatingPlayer from '@/components/FloatingPlayer.vue'
import { useGlobalPlayerStore } from '@/stores/globalPlayerStore'
import { videoService } from '@/services/api'

vi.mock('@/services/api', () => ({
  videoService: {
    reportUnavailable: vi.fn(),
  },
  playlistService: {},
  removedVideoService: {},
}))

describe('FloatingPlayer onError 與狀態重建整合', () => {
  let playerStore
  let createdConfigs
  let playerInstances

  beforeEach(() => {
    setActivePinia(createPinia())
    playerStore = useGlobalPlayerStore()
    createdConfigs = []
    playerInstances = []

    window.YT = {
      PlayerState: {
        ENDED: 0,
        PLAYING: 1,
        PAUSED: 2,
      },
      Player: vi.fn((containerId, config) => {
        createdConfigs.push({ containerId, config })
        const instance = {
          loadVideoById: vi.fn(),
          playVideo: vi.fn(),
          pauseVideo: vi.fn(),
          setVolume: vi.fn(),
          mute: vi.fn(),
          unMute: vi.fn(),
          getCurrentTime: vi.fn(() => 12),
          destroy: vi.fn(),
        }
        playerInstances.push(instance)
        return instance
      }),
    }
  })

  afterEach(() => {
    delete window.YT
    vi.clearAllMocks()
    document.body.innerHTML = ''
  })

  const mountPlayer = () =>
    mount(FloatingPlayer, {
      attachTo: document.body,
      global: {
        directives: {
          tooltip: () => {},
        },
      },
    })

  it('展開與最小化重建播放器後，兩者皆綁定 onError 且可處理失效影片', async () => {
    const wrapper = mountPlayer()

    playerStore.playPlaylist({
      id: 1,
      name: '測試清單',
      items: [
        { id: 1, video_id: 'bad1', title: '壞歌1' },
        { id: 2, video_id: 'bad2', title: '壞歌2' },
        { id: 3, video_id: 'good3', title: '好歌3' },
      ],
    }, 0)

    await nextTick()
    await nextTick()

    expect(createdConfigs.length).toBe(1)
    expect(createdConfigs[0].containerId).toBe('floating-youtube-player')
    expect(typeof createdConfigs[0].config.events.onError).toBe('function')

    // 展開狀態觸發 onError(100) -> removed: true
    videoService.reportUnavailable.mockResolvedValueOnce({
      data: {
        data: {
          status: 'unavailable',
          removed: true,
          video_id: 'bad1',
          title: '壞歌1',
          reason: 'not_found',
          playlists: [],
        },
      },
    })
    await createdConfigs[0].config.events.onError({ data: 100 })
    expect(playerStore.currentVideo.video_id).toBe('bad2')

    // 模擬切換成最小化狀態：會銷毀並重建播放器（目標容器在 DOM 中）
    const containerEl = document.getElementById('floating-youtube-player')
    expect(containerEl).not.toBeNull()
    playerStore.minimize()
    await nextTick()
    await nextTick()
    await nextTick()

    expect(createdConfigs.length).toBe(2)
    expect(createdConfigs[1].containerId).toBe('floating-youtube-player-minimized')
    expect(typeof createdConfigs[1].config.events.onError).toBe('function')

    // 最小化狀態觸發 onError(101) -> removed: true
    videoService.reportUnavailable.mockResolvedValueOnce({
      data: {
        data: {
          status: 'unavailable',
          removed: true,
          video_id: 'bad2',
          title: '壞歌2',
          reason: 'embed_restricted',
          playlists: [],
        },
      },
    })
    await createdConfigs[1].config.events.onError({ data: 101 })
    expect(playerStore.currentVideo.video_id).toBe('good3')

    wrapper.unmount()
  })

  it('若切歌後的物件 video_id 與先前相同（例如同 ID 重新載入），仍會觸發 loadVideoById', async () => {
    const wrapper = mountPlayer()

    playerStore.playPlaylist({
      id: 2,
      name: '清單',
      items: [{ id: 1, video_id: 'sameId', title: '曲目' }],
    }, 0)

    await nextTick()
    await nextTick()

    const latestConfig = createdConfigs[0].config
    const latestInstance = playerInstances[0]
    latestConfig.events.onReady({ target: latestInstance })

    // 單曲清單執行 next() 會呼叫 replayCurrent()，產生同 video_id 的新物件參照
    await playerStore.next()
    await nextTick()

    expect(latestInstance.loadVideoById).toHaveBeenCalledWith('sameId')

    wrapper.unmount()
  })
})
