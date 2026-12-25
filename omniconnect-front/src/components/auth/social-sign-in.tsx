"use client"

import { useEffect, useRef, useState } from "react"
import { useRouter } from "next/navigation"
import { toast } from "sonner"
import { T, translate, useT } from "@/lib/i18n"
import { Button } from "@/components/ui/button"
import { authApi } from "@/api/auth.api"
import { env } from "@/lib/env"
import { errorMessage } from "@/lib/http"
import { routeAfterAuth } from "@/lib/post-login"
import type { AuthPayload } from "@/types/models"

/**
 * Google, Facebook and Apple sign-in. Each button shows only when its public client id is set:
 * NEXT_PUBLIC_GOOGLE_CLIENT_ID (Google Identity Services), NEXT_PUBLIC_FACEBOOK_APP_ID (Facebook
 * OAuth redirect, token returned to /signin) and NEXT_PUBLIC_APPLE_CLIENT_ID (Sign in with Apple JS,
 * popup). The provider token goes to /auth/{google,facebook,apple}; the API verifies it.
 */
export const socialConfig = {
  google: process.env.NEXT_PUBLIC_GOOGLE_CLIENT_ID ?? "",
  facebook: process.env.NEXT_PUBLIC_FACEBOOK_APP_ID ?? "",
  facebookVersion: process.env.NEXT_PUBLIC_META_GRAPH_VERSION || "v23.0",
  apple: process.env.NEXT_PUBLIC_APPLE_CLIENT_ID ?? "",
  /** Must be a Return URL registered for the Apple Services ID; the API callback also handles the non-popup fallback. */
  appleRedirect: process.env.NEXT_PUBLIC_APPLE_REDIRECT_URI || `${env.apiUrl}/auth/apple/callback`,
}

export const socialEnabled = () => Boolean(socialConfig.google || socialConfig.facebook || socialConfig.apple)

const STATE_KEY = "oc_social_state"

interface GoogleId {
  initialize: (o: { client_id: string; callback: (r: { credential?: string }) => void; ux_mode?: "popup"; auto_select?: boolean }) => void
  renderButton: (el: HTMLElement, o: Record<string, unknown>) => void
}
interface AppleIdAuth {
  init: (o: { clientId: string; scope: string; redirectURI: string; state?: string; usePopup: boolean }) => void
  signIn: () => Promise<{
    authorization: { id_token: string; code?: string; state?: string }
    user?: { name?: { firstName?: string; lastName?: string }; email?: string }
  }>
}
type SdkWindow = Window & { google?: { accounts?: { id?: GoogleId } }; AppleID?: { auth: AppleIdAuth } }

const scripts = new Map<string, Promise<void>>()
function loadScript(src: string): Promise<void> {
  const cached = scripts.get(src)
  if (cached) return cached
  const p = new Promise<void>((resolve, reject) => {
    const s = document.createElement("script")
    s.src = src
    s.async = true
    s.defer = true
    s.onload = () => resolve()
    s.onerror = () => {
      scripts.delete(src)
      reject(new Error("Couldn't load the sign-in provider. Check your network or ad blocker."))
    }
    document.head.appendChild(s)
  })
  scripts.set(src, p)
  return p
}

function randomState() {
  const a = new Uint8Array(16)
  crypto.getRandomValues(a)
  return Array.from(a, (b) => b.toString(16).padStart(2, "0")).join("")
}

/** Sends the user to the right place after a social sign-in (new accounts go through onboarding). */
function useFinish(next?: string | null) {
  const router = useRouter()
  return (res: AuthPayload) => router.replace(routeAfterAuth(res, res.is_new_user ? "/onboarding" : next, res.user?.email))
}

function GoogleButton({ mode, onToken }: { mode: "signin" | "signup"; onToken: (credential: string) => void }) {
  const t = useT()
  const ref = useRef<HTMLDivElement>(null)
  const cb = useRef(onToken)
  useEffect(() => {
    cb.current = onToken
  })
  useEffect(() => {
    let cancelled = false
    loadScript("https://accounts.google.com/gsi/client")
      .then(() => {
        const id = (window as SdkWindow).google?.accounts?.id
        if (cancelled || !id || !ref.current) return
        id.initialize({ client_id: socialConfig.google, ux_mode: "popup", callback: (r) => r.credential && cb.current(r.credential) })
        id.renderButton(ref.current, {
          type: "standard",
          theme: "outline",
          size: "large",
          shape: "rectangular",
          logo_alignment: "center",
          text: mode === "signup" ? "signup_with" : "signin_with",
          width: Math.min(400, Math.max(200, ref.current.offsetWidth)),
        })
      })
      .catch((e) => toast.error(translate(errorMessage(e))))
    return () => {
      cancelled = true
    }
  }, [mode])
  return <div ref={ref} className="flex min-h-11 w-full justify-center" aria-label={t("Continue with Google")} />
}

function FacebookMark() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden className="size-4">
      <path fill="#1877F2" d="M24 12.07C24 5.4 18.63 0 12 0S0 5.4 0 12.07c0 6.02 4.39 11.01 10.13 11.93v-8.44H7.08v-3.49h3.05V9.41c0-3.02 1.79-4.69 4.53-4.69 1.31 0 2.68.24 2.68.24v2.97h-1.51c-1.49 0-1.96.93-1.96 1.88v2.26h3.33l-.53 3.49h-2.8V24C19.61 23.08 24 18.09 24 12.07Z" />
    </svg>
  )
}

function AppleMark() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden className="size-4 fill-current">
      <path d="M16.37 12.73c-.02-2.3 1.88-3.41 1.96-3.46-1.07-1.56-2.73-1.78-3.32-1.8-1.41-.14-2.76.83-3.47.83-.72 0-1.82-.81-2.99-.79-1.54.02-2.96.9-3.75 2.27-1.6 2.78-.41 6.89 1.15 9.14.76 1.1 1.67 2.34 2.86 2.3 1.15-.05 1.58-.74 2.97-.74 1.38 0 1.77.74 2.98.72 1.23-.02 2.01-1.12 2.76-2.23.87-1.28 1.23-2.52 1.25-2.58-.03-.01-2.39-.92-2.41-3.66ZM14.1 5.98c.63-.77 1.06-1.83.94-2.89-.91.04-2.01.61-2.66 1.37-.58.67-1.1 1.76-.96 2.79 1.02.08 2.05-.51 2.68-1.27Z" />
    </svg>
  )
}

export function SocialSignIn({
  mode,
  next,
  businessName,
}: {
  mode: "signin" | "signup"
  next?: string | null
  /** Sign-up only: the business name typed so far, used when a new account is created. */
  businessName?: () => string | undefined
}) {
  const finish = useFinish(next)
  const [busy, setBusy] = useState<"google" | "facebook" | "apple" | null>(null)
  if (!socialEnabled()) return null

  const extra = () => {
    const name = businessName?.()?.trim()
    return name && name.length >= 2 ? { business_name: name } : {}
  }

  const run = async (provider: "google" | "facebook" | "apple", call: () => Promise<AuthPayload>) => {
    setBusy(provider)
    try {
      finish(await call())
    } catch (e) {
      toast.error(translate(errorMessage(e)))
    } finally {
      setBusy(null)
    }
  }

  const facebook = () => {
    const state = randomState()
    try {
      sessionStorage.setItem(STATE_KEY, JSON.stringify({ state, provider: "facebook", next: next ?? null, ...extra() }))
    } catch {
      return toast.error(translate("Allow site storage in your browser to sign in with Facebook."))
    }
    const url = new URL(`https://www.facebook.com/${socialConfig.facebookVersion}/dialog/oauth`)
    url.search = new URLSearchParams({
      client_id: socialConfig.facebook,
      redirect_uri: `${window.location.origin}/signin`,
      response_type: "token",
      scope: "email,public_profile",
      state,
    }).toString()
    setBusy("facebook")
    window.location.assign(url.toString())
  }

  const apple = () =>
    run("apple", async () => {
      await loadScript("https://appleid.cdn-apple.com/appleauth/static/jsapi/appleid/1/en_US/appleid.auth.js")
      const AppleID = (window as SdkWindow).AppleID
      if (!AppleID) throw new Error("Couldn't load Sign in with Apple.")
      AppleID.auth.init({ clientId: socialConfig.apple, scope: "name email", redirectURI: socialConfig.appleRedirect, state: randomState(), usePopup: true })
      let res: Awaited<ReturnType<AppleIdAuth["signIn"]>>
      try {
        res = await AppleID.auth.signIn()
      } catch (e) {
        const code = (e as { error?: string })?.error
        throw new Error(code === "popup_closed_by_user" || code === "user_cancelled_authorize" ? "Apple sign-in was cancelled." : "Apple sign-in failed. Try again.")
      }
      const name = [res.user?.name?.firstName, res.user?.name?.lastName].filter(Boolean).join(" ") || undefined
      return authApi.apple({ id_token: res.authorization.id_token, name, ...extra() })
    })

  return (
    <div className="space-y-2.5">
      {socialConfig.google && <GoogleButton mode={mode} onToken={(credential) => run("google", () => authApi.google({ credential, ...extra() }))} />}
      {socialConfig.facebook && (
        <Button variant="outline" size="lg" className="w-full" loading={busy === "facebook"} disabled={!!busy} onClick={facebook}>
          {busy !== "facebook" && <FacebookMark />} Continue with Facebook
        </Button>
      )}
      {socialConfig.apple && (
        <Button variant="outline" size="lg" className="w-full" loading={busy === "apple"} disabled={!!busy} onClick={apple}>
          {busy !== "apple" && <AppleMark />} Continue with Apple
        </Button>
      )}
      {busy === "google" && <p className="text-center text-xs text-muted"><T>Signing you in with Google…</T></p>}
    </div>
  )
}

/**
 * Completes redirect-based social sign-in on /signin: the Facebook token in the URL fragment
 * (`#access_token=…&state=…`) and the Apple callback's `?apple_ticket=` / `?error=`.
 */
export function useSocialRedirectResult(next?: string | null) {
  const finish = useFinish(next)
  const [pending, setPending] = useState(false)
  const handled = useRef(false)

  useEffect(() => {
    if (handled.current) return
    handled.current = true
    const url = new URL(window.location.href)
    const hash = new URLSearchParams(url.hash.replace(/^#/, ""))
    const clean = () => window.history.replaceState(null, "", url.pathname + (next ? `?next=${encodeURIComponent(next)}` : ""))

    const go = (call: () => Promise<AuthPayload>) => {
      setPending(true)
      call()
        .then(finish)
        .catch((e) => toast.error(translate(errorMessage(e))))
        .finally(() => setPending(false))
    }

    const fbToken = hash.get("access_token")
    const fbError = hash.get("error") ?? url.searchParams.get("error_reason")
    if (fbToken || (hash.get("state") && fbError)) {
      let saved: { state?: string; next?: string | null; business_name?: string } = {}
      try {
        saved = JSON.parse(sessionStorage.getItem(STATE_KEY) ?? "{}")
        sessionStorage.removeItem(STATE_KEY)
      } catch {
        /* ignore */
      }
      clean()
      if (!fbToken) return void toast.error(translate("Facebook sign-in was cancelled."))
      if (!saved.state || saved.state !== hash.get("state")) return void toast.error(translate("Facebook sign-in expired. Try again."))
      go(() => authApi.facebook({ access_token: fbToken, ...(saved.business_name ? { business_name: saved.business_name } : {}) }))
      return
    }

    const ticket = url.searchParams.get("apple_ticket")
    if (ticket) {
      clean()
      go(() => authApi.apple({ ticket }))
      return
    }
    if (url.searchParams.get("error") === "apple_signin_failed") {
      clean()
      toast.error(translate("Apple sign-in failed. Try again."))
    }
  }, [finish, next])

  return pending
}
