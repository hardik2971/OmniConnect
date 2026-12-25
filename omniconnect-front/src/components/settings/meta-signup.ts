"use client"

/** Meta Embedded Signup for WhatsApp Business. Needs NEXT_PUBLIC_META_APP_ID and
 *  NEXT_PUBLIC_META_CONFIG_ID; returns null config when not set so the UI falls
 *  back to manual credentials. */

import { translate } from "@/lib/i18n"

interface FBLoginResponse {
  authResponse?: { code?: string } | null
  status?: string
}
interface FBSdk {
  init: (o: Record<string, unknown>) => void
  login: (cb: (r: FBLoginResponse) => void, o: Record<string, unknown>) => void
}

declare global {
  interface Window {
    FB?: FBSdk
    fbAsyncInit?: () => void
  }
}

export const metaConfig = {
  appId: process.env.NEXT_PUBLIC_META_APP_ID ?? "",
  configId: process.env.NEXT_PUBLIC_META_CONFIG_ID ?? "",
  version: process.env.NEXT_PUBLIC_META_GRAPH_VERSION ?? "v23.0",
}

export const embeddedSignupEnabled = () => Boolean(metaConfig.appId && metaConfig.configId)

let sdkPromise: Promise<FBSdk> | null = null

function loadSdk(): Promise<FBSdk> {
  if (sdkPromise) return sdkPromise
  sdkPromise = new Promise((resolve, reject) => {
    if (window.FB) return resolve(window.FB)
    window.fbAsyncInit = () => {
      window.FB!.init({ appId: metaConfig.appId, autoLogAppEvents: true, xfbml: false, version: metaConfig.version })
      resolve(window.FB!)
    }
    const s = document.createElement("script")
    s.src = "https://connect.facebook.net/en_US/sdk.js"
    s.async = true
    s.defer = true
    s.crossOrigin = "anonymous"
    s.onerror = () => {
      sdkPromise = null
      reject(new Error(translate("Couldn't load the Facebook SDK. Check your network or ad blocker.")))
    }
    document.body.appendChild(s)
  })
  return sdkPromise
}

/** Opens the Meta popup; resolves with the auth code plus the WABA/phone ids Meta posts back. */
export async function runEmbeddedSignup(): Promise<{ code: string; waba_id?: string; phone_number_id?: string }> {
  const FB = await loadSdk()
  let ids: { waba_id?: string; phone_number_id?: string } = {}
  const onMessage = (event: MessageEvent) => {
    if (!String(event.origin).endsWith("facebook.com")) return
    try {
      const data = typeof event.data === "string" ? JSON.parse(event.data) : event.data
      if (data?.type === "WA_EMBEDDED_SIGNUP" && data?.data) {
        ids = { waba_id: data.data.waba_id, phone_number_id: data.data.phone_number_id }
      }
    } catch {
      /* non-JSON messages from the SDK are ignored */
    }
  }
  window.addEventListener("message", onMessage)
  try {
    const code = await new Promise<string>((resolve, reject) => {
      FB.login(
        (r) => (r.authResponse?.code ? resolve(r.authResponse.code) : reject(new Error(translate("Signup was closed before it finished.")))),
        { config_id: metaConfig.configId, response_type: "code", override_default_response_type: true, extras: { setup: {}, sessionInfoVersion: "3" } },
      )
    })
    return { code, ...ids }
  } finally {
    window.removeEventListener("message", onMessage)
  }
}
