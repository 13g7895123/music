import { describe, it, expect, beforeEach } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'
import { useGlobalPlayerStore } from '@/stores/globalPlayerStore'

const makeItems = (ids) =>
  ids.map((vid, i) => ({
    id: i + 1,
    video_id: vid,
    title: `歌曲 ${vid}`,
  }))

const makePlaylist = (ids, id = 1) => ({
  id,
  name: `清單 ${id}`,
  item_count: ids.length,
  items: makeItems(ids),
})

describe('globalPlayerStore.removeFromQueue', () => {
  let store

  beforeEach(() => {
    setActivePinia(createPinia())
    store = useGlobalPlayerStore()
  })

  it('建立新的 items 陣列，不變動與 PlaylistDetail 共用的原陣列參照', async () => {
    const sharedItems = makeItems(['a', 'b', 'c'])
    store.playPlaylist({ id: 1, name: '共用清單', items: sharedItems }, 0)

    await store.removeFromQueue('b')

    expect(sharedItems.map((i) => i.video_id)).toEqual(['a', 'b', 'c'])
    expect(store.currentPlaylist.items).not.toBe(sharedItems)
    expect(store.currentPlaylist.items.map((i) => i.video_id)).toEqual(['a', 'c'])
  })

  describe('順序模式', () => {
    it('移除目前這首前面的曲目：不中斷播放並前移 currentIndex', async () => {
      store.playPlaylist(makePlaylist(['a', 'b', 'c', 'd']), 2) // c
      const originalVideo = store.currentVideo

      await store.removeFromQueue('a')

      expect(store.currentPlaylist.items.map((i) => i.video_id)).toEqual(['b', 'c', 'd'])
      expect(store.currentIndex).toBe(1)
      expect(store.currentVideo).toBe(originalVideo)
      expect(store.currentVideo.video_id).toBe('c')
      expect(store.isPlaying).toBe(true)
    })

    it('移除目前這首後面的曲目：不中斷播放且 currentIndex 不變', async () => {
      store.playPlaylist(makePlaylist(['a', 'b', 'c', 'd']), 1) // b
      const originalVideo = store.currentVideo

      await store.removeFromQueue('d')

      expect(store.currentPlaylist.items.map((i) => i.video_id)).toEqual(['a', 'b', 'c'])
      expect(store.currentIndex).toBe(1)
      expect(store.currentVideo).toBe(originalVideo)
      expect(store.isPlaying).toBe(true)
    })

    it('移除目前這首（非最後一首）：改播原本的下一首，被移除者不進歷史', async () => {
      store.playPlaylist(makePlaylist(['a', 'b', 'c']), 0)
      await store.next() // -> 1 (b), playHistory = [0]

      await store.removeFromQueue('b')

      expect(store.currentPlaylist.items.map((i) => i.video_id)).toEqual(['a', 'c'])
      expect(store.currentIndex).toBe(1)
      expect(store.currentVideo.video_id).toBe('c')
      expect(store.playHistory).toEqual([0])
      expect(store.isPlaying).toBe(true)
    })

    it('移除目前這首（最後一首）：循環回到第一首，被移除者不進歷史', async () => {
      store.playPlaylist(makePlaylist(['a', 'b', 'c']), 0)
      await store.next() // 1
      await store.next() // 2 (c), playHistory = [0, 1]

      await store.removeFromQueue('c')

      expect(store.currentPlaylist.items.map((i) => i.video_id)).toEqual(['a', 'b'])
      expect(store.currentIndex).toBe(0)
      expect(store.currentVideo.video_id).toBe('a')
      expect(store.playHistory).toEqual([0, 1])
      expect(store.isPlaying).toBe(true)
    })

    it('清單中有重複 video_id 時一併移除，並正確重新對應歷史與下一首', async () => {
      store.playPlaylist(makePlaylist(['a', 'b', 'b', 'c', 'd']), 0)
      await store.playAt(3) // d? no, index 3 is c; playHistory = [0]
      await store.playAt(1) // index 1 is first b; playHistory = [0, 3]

      await store.removeFromQueue('b')

      // 剩下 ['a', 'c', 'd']；舊 0 -> 0，舊 3 -> 1，原本下一首存活為舊 3 (c) -> 新 1
      expect(store.currentPlaylist.items.map((i) => i.video_id)).toEqual(['a', 'c', 'd'])
      expect(store.currentIndex).toBe(1)
      expect(store.currentVideo.video_id).toBe('c')
      expect(store.playHistory).toEqual([0, 1])
    })

    it('移除清單中唯一一首：呼叫 clear()', async () => {
      store.playPlaylist(makePlaylist(['only']), 0)

      await store.removeFromQueue('only')

      expect(store.currentPlaylist).toBeNull()
      expect(store.currentVideo).toBeNull()
      expect(store.currentIndex).toBe(0)
      expect(store.isVisible).toBe(false)
      expect(store.isPlaying).toBe(false)
    })

    it('單一影片播放（無播放清單）被移除：呼叫 clear()', async () => {
      store.playVideo({ id: 9, video_id: 'solo', title: '單曲' })

      await store.removeFromQueue('solo')

      expect(store.currentVideo).toBeNull()
      expect(store.isVisible).toBe(false)
      expect(store.isPlaying).toBe(false)
    })
  })

  describe('隨機模式', () => {
    it('移除非目前曲目：重新對應 playHistory、playForward、shuffleBag 與 currentIndex', async () => {
      store.playPlaylist(makePlaylist(['a', 'b', 'c', 'd', 'e']), 2) // c
      store.toggleShuffle()
      // 手動建立可預測的歷史與前進／隨機池索引（對應舊陣列）
      store.playHistory = [0, 3, 4]
      store.playForward = [1, 4]
      store.shuffleBag = [0, 1, 4]

      // 移除 index 1 ('b')；舊 0->0, 2->1, 3->2, 4->3
      await store.removeFromQueue('b')

      expect(store.currentPlaylist.items.map((i) => i.video_id)).toEqual(['a', 'c', 'd', 'e'])
      expect(store.currentIndex).toBe(1)
      expect(store.currentVideo.video_id).toBe('c')
      expect(store.playHistory).toEqual([0, 2, 3])
      expect(store.playForward).toEqual([3])
      expect(store.shuffleBag).toEqual([0, 3])
    })

    it('移除目前這首時優先沿 playForward 前進，被移除者不進歷史', async () => {
      store.playPlaylist(makePlaylist(['a', 'b', 'c', 'd']), 1) // b
      store.toggleShuffle()
      store.playHistory = [0]
      store.playForward = [3, 2] // pop 會先取 2 ('c')
      store.shuffleBag = []

      await store.removeFromQueue('b')

      // 剩下 ['a', 'c', 'd']：舊 0->0, 2->1, 3->2
      expect(store.currentIndex).toBe(1)
      expect(store.currentVideo.video_id).toBe('c')
      expect(store.playHistory).toEqual([0])
      expect(store.playForward).toEqual([2])
    })

    it('移除目前這首且 playForward 為空時，從重新對應後的 shuffleBag 抽下一首', async () => {
      store.playPlaylist(makePlaylist(['a', 'b', 'c', 'd']), 1) // b
      store.toggleShuffle()
      store.playHistory = [0]
      store.playForward = []
      store.shuffleBag = [3, 2]

      await store.removeFromQueue('b')

      // 剩下 ['a', 'c', 'd']：shuffleBag 對應為 [2, 1]，shift() 抽出 2 ('d')
      expect(store.currentIndex).toBe(2)
      expect(store.currentVideo.video_id).toBe('d')
      expect(store.playHistory).toEqual([0])
      expect(store.shuffleBag).toEqual([1])
    })

    it('移除目前這首且 shuffleBag 為空時，會從剩餘全部索引重新洗牌', async () => {
      store.playPlaylist(makePlaylist(['a', 'b', 'c']), 1) // b
      store.toggleShuffle()
      store.playHistory = [0, 2]
      store.playForward = []
      store.shuffleBag = []

      await store.removeFromQueue('b')

      // 剩下 ['a', 'c']（索引 0 與 1）
      expect([0, 1]).toContain(store.currentIndex)
      expect(['a', 'c']).toContain(store.currentVideo.video_id)
      expect(store.playHistory).toEqual([0, 1])
      expect(store.shuffleBag.length).toBe(1)
    })

    it('隨機模式移除唯一一首：clear()', async () => {
      store.playPlaylist(makePlaylist(['only']), 0)
      store.toggleShuffle()

      await store.removeFromQueue('only')

      expect(store.currentPlaylist).toBeNull()
      expect(store.currentVideo).toBeNull()
      expect(store.isVisible).toBe(false)
    })
  })

  it('等待期間播放器已關閉時，移除目前這首只更新佇列不重啟播放', async () => {
    store.playPlaylist(makePlaylist(['a', 'b']), 0)
    store.close()

    await store.removeFromQueue('a')

    expect(store.currentPlaylist.items.map((i) => i.video_id)).toEqual(['b'])
    expect(store.currentIndex).toBe(0)
    expect(store.currentVideo.video_id).toBe('b')
    expect(store.isPlaying).toBe(false)
    expect(store.isVisible).toBe(false)
  })
})
