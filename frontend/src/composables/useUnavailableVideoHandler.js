import { useGlobalPlayerStore } from '@/stores/globalPlayerStore'
import { useVideoStore } from '@/stores/videoStore'
import { usePlaylistStore } from '@/stores/playlistStore'
import { useToast } from '@/composables/useToast'
import { videoService } from '@/services/api'

export const REPORTABLE_ERROR_CODES = new Set([2, 100, 101, 150])

const defaultExtractVideoId = (url) => {
  if (!url) return null
  const match = url.match(/[?&]v=([^&]+)/)
  return match ? match[1] : null
}

/**
 * 處理 YouTube 播放器 onError 與防無限跳歌機制。
 * 依 §3 / §5.3 規則區分可回報錯誤碼與播放器錯誤碼，並在等待 API 期間保護目前播放狀態。
 */
export function useUnavailableVideoHandler({
  playerStore = useGlobalPlayerStore(),
  videoStore = useVideoStore(),
  playlistStore = usePlaylistStore(),
  toast = useToast(),
  reportApi = (videoId, errorCode) => videoService.reportUnavailable(videoId, errorCode),
  extractVideoId = defaultExtractVideoId,
} = {}) {
  const pendingVideoIds = new Set()
  let consecutiveUnremovedFailures = 0
  let lastPlaylistId = playerStore.currentPlaylist?.id ?? null

  const getVideoId = (video) => {
    if (!video) return null
    return video.video_id || extractVideoId(video.youtube_url)
  }

  const syncPlaylistScope = () => {
    const currentId = playerStore.currentPlaylist?.id ?? null
    if (currentId !== lastPlaylistId) {
      lastPlaylistId = currentId
      consecutiveUnremovedFailures = 0
    }
  }

  const isSamePlaybackContext = (snapshot) => {
    if (!playerStore.isVisible) return false
    const currentPlaylistId = playerStore.currentPlaylist?.id ?? null
    if (currentPlaylistId !== snapshot.playlistId) return false
    const currentVideoId = getVideoId(playerStore.currentVideo)
    if (currentVideoId !== snapshot.videoId) return false
    if (playerStore.hasPlaylist && playerStore.currentIndex !== snapshot.index) return false
    return true
  }

  const handleUnremovedFailure = async (snapshot) => {
    if (!isSamePlaybackContext(snapshot)) return

    if (!playerStore.hasPlaylist || playerStore.playlistLength <= 1) {
      playerStore.pause()
      consecutiveUnremovedFailures = 0
      toast.warning(`「${snapshot.title}」無法播放，已暫停播放`)
      return
    }

    consecutiveUnremovedFailures += 1
    if (consecutiveUnremovedFailures >= playerStore.playlistLength) {
      playerStore.pause()
      consecutiveUnremovedFailures = 0
      toast.error('清單中的影片皆無法播放，已暫停播放')
      return
    }

    toast.warning(`「${snapshot.title}」無法播放，已略過`)
    await playerStore.next()
  }

  const handlePlayerPlaying = () => {
    syncPlaylistScope()
    consecutiveUnremovedFailures = 0
  }

  const handlePlayerError = async (eventOrCode) => {
    const errorCode = typeof eventOrCode === 'number' ? eventOrCode : eventOrCode?.data
    if (errorCode === undefined || errorCode === null) return

    syncPlaylistScope()

    const currentVideo = playerStore.currentVideo
    if (!currentVideo || !playerStore.isVisible) return

    const videoId = getVideoId(currentVideo)
    if (!videoId) return

    if (pendingVideoIds.has(videoId)) return

    const snapshot = {
      videoId,
      title: currentVideo.title || videoId,
      playlistId: playerStore.currentPlaylist?.id ?? null,
      index: playerStore.currentIndex,
    }

    if (!REPORTABLE_ERROR_CODES.has(Number(errorCode))) {
      await handleUnremovedFailure(snapshot)
      return
    }

    pendingVideoIds.add(videoId)
    try {
      let response
      try {
        response = await reportApi(videoId, Number(errorCode))
      } catch (_error) {
        await handleUnremovedFailure(snapshot)
        return
      }

      const data = response?.data?.data

      if (data?.removed === true) {
        const displayTitle = data.title || snapshot.title
        try {
          await playerStore.removeFromQueue(videoId)
        } catch (syncError) {
          console.error('Failed to remove unavailable video from queue:', syncError)
        }
        try {
          videoStore.removeVideoByYoutubeId(videoId)
        } catch (syncError) {
          console.error('Failed to sync videoStore after removal:', syncError)
        }
        try {
          playlistStore.syncRemovedVideo(videoId, data.playlists || [])
        } catch (syncError) {
          console.error('Failed to sync playlistStore after removal:', syncError)
        }
        toast.info(`「${displayTitle}」已失效，已自動移除並留下紀錄`)
        return
      }

      if (data?.status === 'not_in_library') {
        await playerStore.removeFromQueue(videoId)
        return
      }

      await handleUnremovedFailure(snapshot)
    } finally {
      pendingVideoIds.delete(videoId)
    }
  }

  return {
    handlePlayerError,
    handlePlayerPlaying,
  }
}
