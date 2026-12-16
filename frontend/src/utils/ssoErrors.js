/**
 * SSO 錯誤碼對應的說明（錯誤碼定義見 docs/SPEC-portal-sso.md §4）
 */
const SSO_ERROR_MESSAGES = {
  sso_disabled: 'Portal 登入目前未啟用，請改用 LINE 登入。',
  invalid_request: 'Portal 登入資料不完整，請重新從 Portal 登入或重新綁定。',
  invalid_ticket: 'Portal 登入憑證無效或已過期，請重新從 Portal 登入或重新綁定。',
  ticket_used: '這個 Portal 登入憑證已使用過，請重新從 Portal 登入或重新綁定。',
  not_linked: '這個 Portal 帳號尚未綁定。請先用 LINE 登入，再到帳號設定綁定 Portal。',
  account_disabled: '這個帳號目前無法使用 Portal 登入，請改用 LINE 登入。',
  invalid_link_token: '綁定要求無效或已過期，請回帳號設定重新綁定。',
  portal_already_linked: '這個 Portal 帳號已綁定其他使用者，請先用該使用者登入並解除綁定。',
  user_already_linked: '你的帳號已綁定另一個 Portal 帳號，請先到帳號設定解除綁定。'
}

export function ssoErrorCode(error) {
  return error?.response?.data?.code || ''
}

export function ssoErrorMessage(error, fallback) {
  if (error?.response?.status === 401) {
    return '登入狀態已失效，請重新用 LINE 登入。'
  }
  return SSO_ERROR_MESSAGES[ssoErrorCode(error)] || fallback
}
