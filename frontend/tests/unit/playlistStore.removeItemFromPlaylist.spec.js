import { describe, it, expect, beforeEach, vi } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'
import { usePlaylistStore } from '@/stores/playlistStore'
import { playlistService } from '@/services/api'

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
}))

const makeApiItems = () => [
  {
    playlist_item_id: '11',
    playlist_id: '1',
    id: '3',
    video_db_id: '3',
    video_id: 'dQw4w9WgXcQ',
    position: '1',
    title: '第一首歌',
  },
  {
    playlist_item_id: '12',
    playlist_id: '1',
    id: '7',
    video_db_id: '7',
    video_id: 'jNQXAC9IVRw',
    position: '2',
    title: '第二首歌',
  },
  {
    playlist_item_id: '13',
    playlist_id: '1',
    id: '12',
    video_db_id: '12',
    video_id: '9bZkp7q19f0',
    position: '3',
    title: '第三首歌（id 剛好是 12）',
  },
]

describe('playlistStore.removeItemFromPlaylist', () => {
  let store

  beforeEach(() => {
    setActivePinia(createPinia())
    store = usePlaylistStore()
    vi.clearAllMocks()
  })

  it('以 playlist_item_id 呼叫 API 並過濾本地清單，不誤刪 id 相同但 playlist_item_id 不同的項目', async () => {
    const items = makeApiItems()
    store.selectedPlaylist = {
      id: '1',
      name: '我的清單',
      item_count: '3',
      items,
    }
    store.playlistItems = items
    const beforeItems = store.playlistItems

    playlistService.removeItemFromPlaylist.mockResolvedValueOnce({
      data: { success: true, message: 'Removed' },
    })

    await store.removeItemFromPlaylist('1', '12')

    expect(playlistService.removeItemFromPlaylist).toHaveBeenCalledWith('1', '12')
    expect(store.playlistItems.map((i) => i.playlist_item_id)).toEqual(['11', '13'])
    expect(store.playlistItems).not.toBe(beforeItems)
    expect(items).toHaveLength(3)
    expect(store.selectedPlaylist.item_count).toBe(2)
  })

  it('支援字串與數字 ID 混合比對（playlistId 與 playlist_item_id）', async () => {
    store.selectedPlaylist = {
      id: 1,
      name: '數字 ID 清單',
      item_count: 2,
    }
    store.playlistItems = [
      { playlist_item_id: 11, playlist_id: 1, id: 3, video_id: 'aaa', title: 'A' },
      { playlist_item_id: '12', playlist_id: '1', id: '4', video_id: 'bbb', title: 'B' },
    ]

    playlistService.removeItemFromPlaylist.mockResolvedValue({
      data: { success: true, message: 'Removed' },
    })

    // 字串 playlistId + 數字 playlist_item_id 對應字串 '12'
    await store.removeItemFromPlaylist('1', 12)
    expect(store.playlistItems.map((i) => i.playlist_item_id)).toEqual([11])
    expect(store.selectedPlaylist.item_count).toBe(1)

    // 數字 playlistId + 字串 '11' 對應數字 11
    await store.removeItemFromPlaylist(1, '11')
    expect(store.playlistItems).toEqual([])
    expect(store.selectedPlaylist.item_count).toBe(0)
  })

  it('playlistItems 不是陣列時不會拋錯，且能正常更新 selectedPlaylist.item_count', async () => {
    playlistService.removeItemFromPlaylist.mockResolvedValue({
      data: { success: true, message: 'Removed' },
    })

    store.selectedPlaylist = { id: '1', item_count: '2' }
    store.playlistItems = null

    await expect(store.removeItemFromPlaylist('1', '12')).resolves.toBeUndefined()
    expect(store.playlistItems).toBeNull()
    expect(store.selectedPlaylist.item_count).toBe(1)

    store.playlistItems = 'not-an-array'
    await expect(store.removeItemFromPlaylist('1', '13')).resolves.toBeUndefined()
    expect(store.selectedPlaylist.item_count).toBe(0)
  })

  it('API 失敗時維持 playlistItems 與 item_count 不變並拋出錯誤', async () => {
    const items = makeApiItems()
    store.selectedPlaylist = { id: '1', item_count: '3', items }
    store.playlistItems = items
    const beforeItems = store.playlistItems

    playlistService.removeItemFromPlaylist.mockRejectedValueOnce(new Error('Server Error'))

    await expect(store.removeItemFromPlaylist('1', '12')).rejects.toThrow('Server Error')

    expect(store.playlistItems).toBe(beforeItems)
    expect(store.playlistItems).toStrictEqual(items)
    expect(store.playlistItems).toHaveLength(3)
    expect(store.selectedPlaylist.item_count).toBe('3')
    expect(store.error).toBe('Server Error')
  })
})
