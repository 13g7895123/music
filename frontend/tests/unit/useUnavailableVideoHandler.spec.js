import { describe, it, expect, beforeEach, vi } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'
import { useGlobalPlayerStore } from '@/stores/globalPlayerStore'
import { useVideoStore } from '@/stores/videoStore'
import { usePlaylistStore } from '@/stores/playlistStore'
import { useUnavailableVideoHandler } from '@/composables/useUnavailableVideoHandler'

const makePlaylist = (ids, id = 1) => ({
  id,
  name: `清單 ${id}`,
  item_count: ids.length,
  items: ids.map((vid, idx) => ({
    id: idx + 100,
    video_id: vid,
    title: `標題 ${vid}`,
  })),
})

const createDeferred = () => {
  let resolve
  let reject
  const promise = new Promise((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

describe('useUnavailableVideoHandler (onError 流程)', () => {
  let playerStore
  let videoStore
  let playlistStore
  let toastMock
  let reportApiMock
  let handler

  beforeEach(() => {
    setActivePinia(createPinia())
    playerStore = useGlobalPlayerStore()
    videoStore = useVideoStore()
    playlistStore = usePlaylistStore()
    toastMock = {
      info: vi.fn(),
      warning: vi.fn(),
      error: vi.fn(),
      success: vi.fn(),
    }
    reportApiMock = vi.fn()
    handler = useUnavailableVideoHandler({
      playerStore,
      videoStore,
      playlistStore,
      toast: toastMock,
      reportApi: reportApiMock,
    })
  })

  it('removed: true 會移除佇列項目、同步各 store 並顯示紀錄提示，且可重複執行不重複扣數', async () => {
    const playlist = makePlaylist(['bad1', 'good2'], 10)
    playerStore.playPlaylist(playlist, 0)
    videoStore.videos = [
      { id: 100, video_id: 'bad1', title: '標題 bad1' },
      { id: 101, video_id: 'good2', title: '標題 good2' },
    ]
    videoStore.allVideos = [...videoStore.videos]
    videoStore.total = 2
    playlistStore.playlists = [{ id: 10, name: '清單 10', item_count: 2 }]
    playlistStore.selectedPlaylist = { ...playlist }
    playlistStore.playlistItems = [...playlist.items]

    reportApiMock.mockResolvedValueOnce({
      data: {
        data: {
          status: 'unavailable',
          removed: true,
          video_id: 'bad1',
          title: '後端快照標題',
          reason: 'not_found',
          playlists: [{ id: 10, name: '清單 10' }],
        },
      },
    })

    await handler.handlePlayerError({ data: 100 })

    expect(reportApiMock).toHaveBeenCalledWith('bad1', 100)
    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['good2'])
    expect(playerStore.currentVideo.video_id).toBe('good2')
    expect(videoStore.videos.map((v) => v.video_id)).toEqual(['good2'])
    expect(videoStore.allVideos.map((v) => v.video_id)).toEqual(['good2'])
    expect(videoStore.total).toBe(1)
    expect(playlistStore.playlistItems.map((i) => i.video_id)).toEqual(['good2'])
    expect(playlistStore.playlists[0].item_count).toBe(1)
    expect(toastMock.info).toHaveBeenCalledWith('「後端快照標題」已失效，已自動移除並留下紀錄')

    // 驗證同步函式可重複執行且不重複扣減數量
    videoStore.removeVideoByYoutubeId('bad1')
    playlistStore.syncRemovedVideo('bad1', [{ id: 10, name: '清單 10' }])
    expect(videoStore.total).toBe(1)
    expect(playlistStore.playlists[0].item_count).toBe(1)
  })

  it('not_in_library 只執行 removeFromQueue，不同步庫存也不提示已留下紀錄', async () => {
    playerStore.playPlaylist(makePlaylist(['ghost', 'next1']), 0)
    videoStore.videos = [{ id: 1, video_id: 'next1', title: 'next1' }]
    videoStore.total = 1

    reportApiMock.mockResolvedValueOnce({
      data: {
        data: {
          status: 'not_in_library',
          removed: false,
          video_id: 'ghost',
          title: null,
          reason: null,
          playlists: [],
        },
      },
    })

    await handler.handlePlayerError({ data: 100 })

    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['next1'])
    expect(playerStore.currentVideo.video_id).toBe('next1')
    expect(videoStore.total).toBe(1)
    expect(toastMock.info).not.toHaveBeenCalled()
  })

  it('available 時不移除並跳下一首（single loop 也一樣）', async () => {
    playerStore.playPlaylist(makePlaylist(['regionLocked', 'v2']), 0)
    playerStore.toggleLoopMode() // single
    expect(playerStore.loopMode).toBe('single')

    reportApiMock.mockResolvedValueOnce({
      data: {
        data: {
          status: 'available',
          removed: false,
          video_id: 'regionLocked',
          title: '標題 regionLocked',
          reason: null,
          playlists: [],
        },
      },
    })

    await handler.handlePlayerError({ data: 150 })

    expect(playerStore.currentPlaylist.items.length).toBe(2)
    expect(playerStore.currentIndex).toBe(1)
    expect(playerStore.currentVideo.video_id).toBe('v2')
    expect(toastMock.warning).toHaveBeenCalledWith('「標題 regionLocked」無法播放，已略過')
  })

  it('unknown 時不移除並跳下一首', async () => {
    playerStore.playPlaylist(makePlaylist(['v1', 'v2']), 0)
    reportApiMock.mockResolvedValueOnce({
      data: {
        data: {
          status: 'unknown',
          removed: false,
          video_id: 'v1',
          title: '標題 v1',
          reason: null,
          playlists: [],
        },
      },
    })

    await handler.handlePlayerError({ data: 101 })

    expect(playerStore.currentPlaylist.items.length).toBe(2)
    expect(playerStore.currentIndex).toBe(1)
    expect(toastMock.warning).toHaveBeenCalledWith('「標題 v1」無法播放，已略過')
  })

  it('請求失敗時不移除並跳下一首', async () => {
    playerStore.playPlaylist(makePlaylist(['v1', 'v2']), 0)
    reportApiMock.mockRejectedValueOnce(new Error('Network Error'))

    await handler.handlePlayerError({ data: 2 })

    expect(playerStore.currentPlaylist.items.length).toBe(2)
    expect(playerStore.currentIndex).toBe(1)
    expect(toastMock.warning).toHaveBeenCalledWith('「標題 v1」無法播放，已略過')
  })

  it('非可回報錯誤碼（如 5、153）不呼叫 API，直接略過跳下一首', async () => {
    playerStore.playPlaylist(makePlaylist(['v1', 'v2']), 0)

    await handler.handlePlayerError({ data: 153 })

    expect(reportApiMock).not.toHaveBeenCalled()
    expect(playerStore.currentIndex).toBe(1)
    expect(toastMock.warning).toHaveBeenCalledWith('「標題 v1」無法播放，已略過')
  })

  it('等待 API 期間使用者已切歌：不可再動目前播放', async () => {
    playerStore.playPlaylist(makePlaylist(['v1', 'v2', 'v3']), 0)
    const deferred = createDeferred()
    reportApiMock.mockReturnValueOnce(deferred.promise)

    const errorPromise = handler.handlePlayerError({ data: 100 })
    // 使用者不等 API 直接切到 v2
    await playerStore.next()
    expect(playerStore.currentIndex).toBe(1)

    deferred.resolve({
      data: { data: { status: 'unknown', removed: false, video_id: 'v1' } },
    })
    await errorPromise

    // 必須停在使用者切換後的 v2，不可再跳到 v3
    expect(playerStore.currentIndex).toBe(1)
    expect(playerStore.currentVideo.video_id).toBe('v2')
    expect(toastMock.warning).not.toHaveBeenCalled()
  })

  it('等待 API 期間使用者已切歌，若後端回傳 removed: true 仍移除舊曲但不中斷目前播放', async () => {
    playerStore.playPlaylist(makePlaylist(['v1', 'v2', 'v3']), 0)
    const deferred = createDeferred()
    reportApiMock.mockReturnValueOnce(deferred.promise)

    const errorPromise = handler.handlePlayerError({ data: 100 })
    await playerStore.next() // 切到 v2

    deferred.resolve({
      data: {
        data: {
          status: 'unavailable',
          removed: true,
          video_id: 'v1',
          title: '標題 v1',
          reason: 'not_found',
          playlists: [],
        },
      },
    })
    await errorPromise

    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['v2', 'v3'])
    expect(playerStore.currentIndex).toBe(0)
    expect(playerStore.currentVideo.video_id).toBe('v2')
  })

  it('等待 API 期間使用者換清單或關閉播放器：不可再跳歌或恢復播放', async () => {
    playerStore.playPlaylist(makePlaylist(['v1', 'v2'], 1), 0)
    const deferred = createDeferred()
    reportApiMock.mockReturnValueOnce(deferred.promise)

    const errorPromise = handler.handlePlayerError({ data: 100 })
    playerStore.playPlaylist(makePlaylist(['other1', 'other2'], 2), 0)

    deferred.resolve({
      data: { data: { status: 'available', removed: false, video_id: 'v1' } },
    })
    await errorPromise

    expect(playerStore.currentPlaylist.id).toBe(2)
    expect(playerStore.currentIndex).toBe(0)
    expect(playerStore.currentVideo.video_id).toBe('other1')

    // 關閉播放器情境
    playerStore.playPlaylist(makePlaylist(['x1', 'x2'], 3), 0)
    const deferred2 = createDeferred()
    reportApiMock.mockReturnValueOnce(deferred2.promise)

    const errorPromise2 = handler.handlePlayerError({ data: 100 })
    playerStore.close()

    deferred2.resolve({
      data: { data: { status: 'unknown', removed: false, video_id: 'x1' } },
    })
    await errorPromise2

    expect(playerStore.isVisible).toBe(false)
    expect(playerStore.isPlaying).toBe(false)
    expect(playerStore.currentIndex).toBe(0)
  })

  it('同一 video_id 處理中收到重複錯誤事件時不重複回報', async () => {
    playerStore.playPlaylist(makePlaylist(['v1', 'v2']), 0)
    const deferred = createDeferred()
    reportApiMock.mockReturnValueOnce(deferred.promise)

    const p1 = handler.handlePlayerError({ data: 100 })
    const p2 = handler.handlePlayerError({ data: 100 })

    expect(reportApiMock).toHaveBeenCalledTimes(1)

    deferred.resolve({
      data: { data: { status: 'unknown', removed: false, video_id: 'v1' } },
    })
    await Promise.all([p1, p2])

    expect(playerStore.currentIndex).toBe(1)
  })

  it('防無限跳歌：連續失敗且未移除達到清單長度就暫停，PLAYING 時歸零', async () => {
    playerStore.playPlaylist(makePlaylist(['v1', 'v2', 'v3']), 0)
    reportApiMock.mockResolvedValue({
      data: { data: { status: 'unknown', removed: false } },
    })

    // v1 失敗 -> 跳 v2 (累計 1)
    await handler.handlePlayerError({ data: 100 })
    expect(playerStore.currentIndex).toBe(1)
    expect(playerStore.isPlaying).toBe(true)

    // v2 成功進入 PLAYING -> 歸零
    handler.handlePlayerPlaying()

    // v2 失敗 -> 跳 v3 (累計 1)
    await handler.handlePlayerError({ data: 100 })
    expect(playerStore.currentIndex).toBe(2)

    // v3 失敗 -> 跳 v1 (累計 2)
    await handler.handlePlayerError({ data: 100 })
    expect(playerStore.currentIndex).toBe(0)
    expect(playerStore.isPlaying).toBe(true)

    // v1 再次失敗 -> 累計 3 達到清單長度 3 -> 暫停並提示
    await handler.handlePlayerError({ data: 100 })
    expect(playerStore.isPlaying).toBe(false)
    expect(playerStore.currentIndex).toBe(0)
    expect(toastMock.error).toHaveBeenCalledWith('清單中的影片皆無法播放，已暫停播放')
  })

  it('單一影片失敗時直接暫停', async () => {
    playerStore.playVideo({ id: 1, video_id: 'solo', title: '單曲' })
    reportApiMock.mockResolvedValueOnce({
      data: { data: { status: 'available', removed: false } },
    })

    await handler.handlePlayerError({ data: 150 })

    expect(playerStore.isPlaying).toBe(false)
    expect(toastMock.warning).toHaveBeenCalledWith('「單曲」無法播放，已暫停播放')
  })

  it('清單 id 與 item_count 為字串、playlists[].id 為整數時仍正確扣減且不重複扣', () => {
    playlistStore.playlists = [
      { id: '10', name: '清單 10', item_count: '3' },
      { id: '20', name: '清單 20', item_count: '1' },
    ]
    playlistStore.selectedPlaylist = { id: '10', name: '清單 10', item_count: '3', items: [] }
    playlistStore.playlistItems = [
      { id: 1, video_id: 'bad1', title: 'bad1' },
      { id: 2, video_id: 'good2', title: 'good2' },
    ]

    playlistStore.syncRemovedVideo('bad1', [{ id: 10, name: '清單 10' }])
    expect(playlistStore.playlists[0].item_count).toBe(2)
    expect(playlistStore.playlists[1].item_count).toBe('1')
    expect(playlistStore.selectedPlaylist.item_count).toBe(2)

    // 重複執行（無論整數或字串 id）都不會重複扣減
    playlistStore.syncRemovedVideo('bad1', [{ id: '10', name: '清單 10' }])
    expect(playlistStore.playlists[0].item_count).toBe(2)
  })

  it('playlistItems 為物件或 undefined 時 syncRemovedVideo 不拋錯且仍更新 playlists 數量', () => {
    playlistStore.playlists = [{ id: '10', name: '清單 10', item_count: '4' }]

    // 模擬 addItemToPlaylist 後 playlistItems 為單一物件
    playlistStore.playlistItems = { id: 1, video_id: 'bad1' }
    expect(() => playlistStore.syncRemovedVideo('bad1', [{ id: 10, name: '清單 10' }])).not.toThrow()
    expect(playlistStore.playlists[0].item_count).toBe(3)

    // 模擬 reorderItems 後 playlistItems 為 undefined
    playlistStore.playlistItems = undefined
    expect(() => playlistStore.syncRemovedVideo('bad2', [{ id: 10, name: '清單 10' }])).not.toThrow()
    expect(playlistStore.playlists[0].item_count).toBe(2)
  })

  it('後端回報 removed: true 後本地同步拋錯時，只記錄 console.error，仍顯示已移除提示且不呼叫 next', async () => {
    playerStore.playPlaylist(makePlaylist(['bad1', 'good2'], 10), 0)
    const nextSpy = vi.spyOn(playerStore, 'next')
    vi.spyOn(playerStore, 'removeFromQueue').mockRejectedValueOnce(new Error('queue error'))
    vi.spyOn(playlistStore, 'syncRemovedVideo').mockImplementationOnce(() => {
      throw new Error('sync error')
    })
    const consoleSpy = vi.spyOn(console, 'error').mockImplementation(() => {})

    reportApiMock.mockResolvedValue({
      data: {
        data: {
          status: 'unavailable',
          removed: true,
          video_id: 'bad1',
          title: '壞掉影片',
          reason: 'not_found',
          playlists: [{ id: 10, name: '清單 10' }],
        },
      },
    })

    await handler.handlePlayerError({ data: 100 })

    expect(consoleSpy).toHaveBeenCalled()
    expect(toastMock.info).toHaveBeenCalledWith('「壞掉影片」已失效，已自動移除並留下紀錄')
    expect(toastMock.warning).not.toHaveBeenCalled()
    expect(toastMock.error).not.toHaveBeenCalled()
    expect(nextSpy).not.toHaveBeenCalled()

    // 驗證 pendingVideoIds 已在 finally 清除，後續同一 video_id 仍可再次處理
    await handler.handlePlayerError({ data: 100 })
    expect(reportApiMock).toHaveBeenCalledTimes(2)

    consoleSpy.mockRestore()
  })
})
