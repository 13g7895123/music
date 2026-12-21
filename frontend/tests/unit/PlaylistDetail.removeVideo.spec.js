import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { setActivePinia, createPinia } from 'pinia'
import PlaylistDetail from '@/views/PlaylistDetail.vue'
import { usePlaylistStore } from '@/stores/playlistStore'
import { useGlobalPlayerStore } from '@/stores/globalPlayerStore'
import { playlistService } from '@/services/api'

const mockRoute = {
  params: { id: '1' },
}

const toastMock = {
  show: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
  warning: vi.fn(),
  info: vi.fn(),
}

vi.mock('vue-router', () => ({
  useRoute: () => mockRoute,
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => toastMock,
}))

vi.mock('@/services/api', () => ({
  playlistService: {
    getPlaylists: vi.fn(),
    getPlaylist: vi.fn(),
    createPlaylist: vi.fn(),
    updatePlaylist: vi.fn(),
    deletePlaylist: vi.fn(),
    addItemToPlaylist: vi.fn(),
    removeItemFromPlaylist: vi.fn(),
    reorderItems: vi.fn(),
  },
  videoService: {
    getVideos: vi.fn(),
    reportUnavailable: vi.fn(),
  },
}))

const makeApiPlaylist = (overrides = {}) => ({
  id: '1',
  name: '測試播放清單',
  description: '清單描述',
  item_count: '3',
  is_active: true,
  created_at: '2026-12-01T00:00:00Z',
  items: [
    {
      playlist_item_id: '11',
      playlist_id: '1',
      id: '3',
      video_db_id: '3',
      video_id: 'vidA',
      position: '1',
      title: '第一首',
      duration: 120,
    },
    {
      playlist_item_id: '12',
      playlist_id: '1',
      id: '5',
      video_db_id: '5',
      video_id: 'jNQXAC9IVRw',
      position: '2',
      title: '第二首',
      duration: 19,
    },
    {
      playlist_item_id: '13',
      playlist_id: '1',
      id: '8',
      video_db_id: '8',
      video_id: 'vidC',
      position: '3',
      title: '第三首',
      duration: 210,
    },
  ],
  ...overrides,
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

const mountPlaylistDetail = () =>
  mount(PlaylistDetail, {
    global: {
      directives: {
        tooltip: () => {},
      },
      stubs: {
        'router-link': true,
        Teleport: true,
      },
    },
  })

describe('PlaylistDetail.vue 手動移除影片', () => {
  let playlistStore
  let playerStore

  beforeEach(() => {
    setActivePinia(createPinia())
    playlistStore = usePlaylistStore()
    playerStore = useGlobalPlayerStore()
    mockRoute.params.id = '1'
    vi.clearAllMocks()
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  it('傳給 API 的是 playlist_item_id（而非 id/video_id），且數量只扣一次', async () => {
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: makeApiPlaylist() },
    })
    playlistService.removeItemFromPlaylist.mockResolvedValueOnce({
      data: { success: true, message: 'Removed' },
    })

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    expect(wrapper.text()).toContain('3 個影片')
    expect(wrapper.findAll('.video-item')).toHaveLength(3)

    // 點擊第二首（playlist_item_id: '12', id: '5', video_id: 'jNQXAC9IVRw'）的移除按鈕
    await wrapper.findAll('.btn-remove')[1].trigger('click')
    expect(wrapper.find('.confirm-modal').exists()).toBe(true)

    await wrapper.find('.confirm-modal .btn-danger').trigger('click')
    await flushPromises()

    expect(playlistService.removeItemFromPlaylist).toHaveBeenCalledTimes(1)
    expect(playlistService.removeItemFromPlaylist).toHaveBeenCalledWith('1', '12')
    expect(wrapper.findAll('.video-item')).toHaveLength(2)
    expect(wrapper.text()).toContain('2 個影片')
    expect(wrapper.text()).not.toContain('第二首')
    expect(playlistStore.selectedPlaylist.item_count).toBe(2)
    expect(toastMock.success).toHaveBeenCalledWith('影片已從播放清單移除')
    expect(wrapper.find('.confirm-modal').exists()).toBe(false)

    wrapper.unmount()
  })

  it('支援 route.params.id 為字串而 currentPlaylist.id 為數字或字串時的佇列同步', async () => {
    const apiPlaylist = makeApiPlaylist({ id: 1, item_count: 3 })
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: apiPlaylist },
    })
    playlistService.removeItemFromPlaylist.mockResolvedValueOnce({
      data: { success: true, message: 'Removed' },
    })

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    // 點播第一首，使 playerStore.currentPlaylist.id 為數字 1，且與頁面共用 items 陣列參照
    await wrapper.findAll('.video-item')[0].trigger('click')
    const sharedRef = playerStore.currentPlaylist.items
    expect(playerStore.currentPlaylist.id).toBe(1)

    await wrapper.findAll('.btn-remove')[1].trigger('click')
    await wrapper.find('.confirm-modal .btn-danger').trigger('click')
    await flushPromises()

    expect(sharedRef).toHaveLength(3)
    expect(playerStore.currentPlaylist.items).not.toBe(sharedRef)
    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['vidA', 'vidC'])
    expect(playerStore.currentVideo.video_id).toBe('vidA')

    wrapper.unmount()
  })

  it('移除目前正在播放的項目時，佇列自動接續播放下一首', async () => {
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: makeApiPlaylist() },
    })
    playlistService.removeItemFromPlaylist.mockResolvedValueOnce({
      data: { success: true, message: 'Removed' },
    })

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    // 播放第二首（index 1）
    await wrapper.findAll('.video-item')[1].trigger('click')
    expect(playerStore.currentIndex).toBe(1)
    expect(playerStore.currentVideo.video_id).toBe('jNQXAC9IVRw')
    expect(playerStore.isPlaying).toBe(true)

    // 移除目前正在播放的第二首
    await wrapper.findAll('.btn-remove')[1].trigger('click')
    await wrapper.find('.confirm-modal .btn-danger').trigger('click')
    await flushPromises()

    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['vidA', 'vidC'])
    expect(playerStore.currentIndex).toBe(1)
    expect(playerStore.currentVideo.video_id).toBe('vidC')
    expect(playerStore.isPlaying).toBe(true)

    wrapper.unmount()
  })

  it('移除目前播放項目前面的項目時，不中斷播放並前移 currentIndex', async () => {
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: makeApiPlaylist() },
    })
    playlistService.removeItemFromPlaylist.mockResolvedValueOnce({
      data: { success: true, message: 'Removed' },
    })

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    // 播放第三首（index 2）
    await wrapper.findAll('.video-item')[2].trigger('click')
    const playingVideoRef = playerStore.currentVideo
    expect(playerStore.currentIndex).toBe(2)

    // 移除前面的第一首（index 0）
    await wrapper.findAll('.btn-remove')[0].trigger('click')
    await wrapper.find('.confirm-modal .btn-danger').trigger('click')
    await flushPromises()

    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['jNQXAC9IVRw', 'vidC'])
    expect(playerStore.currentIndex).toBe(1)
    expect(playerStore.currentVideo).toBe(playingVideoRef)
    expect(playerStore.currentVideo.video_id).toBe('vidC')
    expect(playerStore.isPlaying).toBe(true)

    wrapper.unmount()
  })

  it('移除目前播放項目後面的項目時，不中斷播放且 currentIndex 不變', async () => {
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: makeApiPlaylist() },
    })
    playlistService.removeItemFromPlaylist.mockResolvedValueOnce({
      data: { success: true, message: 'Removed' },
    })

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    // 播放第一首（index 0）
    await wrapper.findAll('.video-item')[0].trigger('click')
    const playingVideoRef = playerStore.currentVideo
    expect(playerStore.currentIndex).toBe(0)

    // 移除後面的第三首（index 2）
    await wrapper.findAll('.btn-remove')[2].trigger('click')
    await wrapper.find('.confirm-modal .btn-danger').trigger('click')
    await flushPromises()

    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['vidA', 'jNQXAC9IVRw'])
    expect(playerStore.currentIndex).toBe(0)
    expect(playerStore.currentVideo).toBe(playingVideoRef)
    expect(playerStore.currentVideo.video_id).toBe('vidA')
    expect(playerStore.isPlaying).toBe(true)

    wrapper.unmount()
  })

  it('正在播放其他清單或「所有影片」時，移除本清單項目不會影響播放佇列', async () => {
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: makeApiPlaylist() },
    })
    playlistService.removeItemFromPlaylist.mockResolvedValue({
      data: { success: true, message: 'Removed' },
    })

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    // 情境 1：播放其他清單（id: 2），即使包含相同的 video_id
    playerStore.playPlaylist(
      {
        id: 2,
        name: '其他清單',
        items: [
          { playlist_item_id: '21', id: '5', video_id: 'jNQXAC9IVRw', title: '別清單同影片' },
          { playlist_item_id: '22', id: '9', video_id: 'other1', title: '其他歌曲' },
        ],
      },
      0
    )

    await wrapper.findAll('.btn-remove')[1].trigger('click')
    await wrapper.find('.confirm-modal .btn-danger').trigger('click')
    await flushPromises()

    expect(playerStore.currentPlaylist.id).toBe(2)
    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['jNQXAC9IVRw', 'other1'])
    expect(playerStore.currentVideo.video_id).toBe('jNQXAC9IVRw')

    // 情境 2：播放「所有影片」系統清單
    playerStore.playPlaylist(
      {
        id: 'all-videos',
        name: '所有影片',
        items: [
          { id: 'all-videos-item-3', video_id: 'vidA', title: '第一首' },
          { id: 'all-videos-item-8', video_id: 'vidC', title: '第三首' },
        ],
      },
      0
    )

    await wrapper.findAll('.btn-remove')[0].trigger('click')
    await wrapper.find('.confirm-modal .btn-danger').trigger('click')
    await flushPromises()

    expect(playerStore.currentPlaylist.id).toBe('all-videos')
    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['vidA', 'vidC'])

    wrapper.unmount()
  })

  it('API 失敗時頁面清單、數量、store 與播放佇列全部不變，並顯示錯誤提示', async () => {
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: makeApiPlaylist() },
    })
    playlistService.removeItemFromPlaylist.mockRejectedValueOnce(new Error('刪除失敗 500'))

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    await wrapper.findAll('.video-item')[0].trigger('click')
    await wrapper.findAll('.btn-remove')[1].trigger('click')
    await wrapper.find('.confirm-modal .btn-danger').trigger('click')
    await flushPromises()

    expect(wrapper.findAll('.video-item')).toHaveLength(3)
    expect(wrapper.text()).toContain('3 個影片')
    expect(playlistStore.playlistItems).toHaveLength(3)
    expect(playlistStore.selectedPlaylist.item_count).toBe('3')
    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['vidA', 'jNQXAC9IVRw', 'vidC'])
    expect(playerStore.currentVideo.video_id).toBe('vidA')
    expect(toastMock.error).toHaveBeenCalledWith('移除影片失敗: 刪除失敗 500')

    wrapper.unmount()
  })

  it('連點確認移除按鈕只會送出一次 API 請求', async () => {
    const deferred = createDeferred()
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: makeApiPlaylist() },
    })
    playlistService.removeItemFromPlaylist.mockReturnValueOnce(deferred.promise)

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    await wrapper.findAll('.btn-remove')[0].trigger('click')
    const confirmBtn = wrapper.find('.confirm-modal .btn-danger')

    // 同步連點兩次，並於 DOM 更新後再點一次
    const click1 = confirmBtn.trigger('click')
    const click2 = confirmBtn.trigger('click')
    await Promise.all([click1, click2])
    await confirmBtn.trigger('click')

    expect(playlistService.removeItemFromPlaylist).toHaveBeenCalledTimes(1)
    expect(confirmBtn.attributes('disabled')).toBeDefined()

    deferred.resolve({ data: { success: true, message: 'Removed' } })
    await flushPromises()

    expect(wrapper.findAll('.video-item')).toHaveLength(2)
    expect(wrapper.find('.confirm-modal').exists()).toBe(false)

    wrapper.unmount()
  })

  it('等待 API 期間關閉確認視窗，完成後不崩潰且正確同步佇列與顯示成功提示', async () => {
    const deferred = createDeferred()
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: makeApiPlaylist() },
    })
    playlistService.removeItemFromPlaylist.mockReturnValueOnce(deferred.promise)

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    await wrapper.findAll('.video-item')[0].trigger('click')
    await wrapper.findAll('.btn-remove')[1].trigger('click')
    await wrapper.find('.confirm-modal .btn-danger').trigger('click')

    // 等待 API 期間使用者關閉確認視窗
    await wrapper.find('.confirm-modal .btn-secondary').trigger('click')
    expect(wrapper.find('.confirm-modal').exists()).toBe(false)

    deferred.resolve({ data: { success: true, message: 'Removed' } })
    await flushPromises()

    expect(wrapper.findAll('.video-item')).toHaveLength(2)
    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['vidA', 'vidC'])
    expect(toastMock.success).toHaveBeenCalledWith('影片已從播放清單移除')

    wrapper.unmount()
  })

  it('等待 API 期間切到別份清單或離開頁面（unmount）能安全處理', async () => {
    const deferred1 = createDeferred()
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: makeApiPlaylist() },
    })
    playlistService.removeItemFromPlaylist.mockReturnValueOnce(deferred1.promise)

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    await wrapper.findAll('.video-item')[0].trigger('click')
    await wrapper.findAll('.btn-remove')[1].trigger('click')
    await wrapper.find('.confirm-modal .btn-danger').trigger('click')

    // 等待 API 期間：使用者切去播別份清單（id: 9）並離開頁面
    playerStore.playPlaylist(
      {
        id: 9,
        name: '清單 9',
        items: [{ playlist_item_id: '91', video_id: 'jNQXAC9IVRw', title: '他清單歌曲' }],
      },
      0
    )
    wrapper.unmount()

    deferred1.resolve({ data: { success: true, message: 'Removed' } })
    await flushPromises()

    // 原清單 store 已同步，但播放器正播的清單 9 完全不受影響
    expect(playlistStore.playlistItems.map((i) => i.playlist_item_id)).toEqual(['11', '13'])
    expect(playerStore.currentPlaylist.id).toBe(9)
    expect(playerStore.currentPlaylist.items.map((i) => i.video_id)).toEqual(['jNQXAC9IVRw'])
  })

  it('playlistItems 非陣列時在元件中執行移除不會拋錯', async () => {
    playlistService.getPlaylist.mockResolvedValueOnce({
      data: { data: makeApiPlaylist() },
    })
    playlistService.removeItemFromPlaylist.mockResolvedValueOnce({
      data: { success: true, message: 'Removed' },
    })

    const wrapper = mountPlaylistDetail()
    await flushPromises()

    playlistStore.playlistItems = null

    await wrapper.findAll('.btn-remove')[0].trigger('click')
    await wrapper.find('.confirm-modal .btn-danger').trigger('click')
    await flushPromises()

    expect(playlistService.removeItemFromPlaylist).toHaveBeenCalledWith('1', '11')
    expect(toastMock.success).toHaveBeenCalledWith('影片已從播放清單移除')

    wrapper.unmount()
  })
})
