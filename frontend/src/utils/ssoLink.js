/**
 * 綁定 Portal 帳號用的 link token 暫存。
 *
 * 只存在發起綁定的分頁（sessionStorage）。Portal 導回 /sso/callback 時，
 * 有 link token 代表是本人剛發起的綁定；沒有就當成一般登入。
 */
const STORAGE_KEY = 'music.sso.link'
const MAX_AGE_MS = 10 * 60 * 1000

export function savePendingLink(token) {
  sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ token, createdAt: Date.now() }))
}

export function clearPendingLink() {
  try {
    sessionStorage.removeItem(STORAGE_KEY)
  } catch {
    // sessionStorage 不可用時不會有殘留的 token
  }
}

/**
 * 取出並立即刪除 link token；不存在、格式錯誤或超過 10 分鐘時回傳空字串。
 */
export function takePendingLink() {
  try {
    const raw = sessionStorage.getItem(STORAGE_KEY)
    clearPendingLink()
    if (!raw) return ''

    const { token, createdAt } = JSON.parse(raw)
    const age = Date.now() - createdAt
    const isFresh = age >= 0 && age < MAX_AGE_MS
    return typeof token === 'string' && isFresh ? token : ''
  } catch {
    return ''
  }
}
