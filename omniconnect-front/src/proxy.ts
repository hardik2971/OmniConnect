import { NextResponse, type NextRequest } from "next/server"
import { canAccess, homeFor, moduleForPath } from "@/lib/rbac"

const TOKEN_COOKIE = "oc_token"
const ROLES_COOKIE = "oc_roles"
/** On Firebase Hosting only `__session` reaches the server ("1:<roles>"). */
const SESSION_COOKIE = "__session"

const AUTH_PAGES = ["/signin", "/signup", "/forgot-password"]
// /pay: buyer receipt after a Razorpay/Creem payment; /book: appointment booking; /unsubscribe: campaign mail (end customers have no session).
const PUBLIC_PAGES = ["/accept-invite", "/auth", "/access-denied", "/pay", "/book", "/unsubscribe"]
const LEGACY_PATHS: Record<string, string> = { "/login": "/signin", "/register": "/signup", "/invitation": "/accept-invite" }

/** Optimistic edge guard: bounces signed-out visitors to /signin and blocks
 *  routes the member's roles cannot open. The API remains the authority. */
export function proxy(request: NextRequest) {
  const { pathname, search } = request.nextUrl
  // Legacy paths still found in e-mails sent before the routes were renamed.
  const legacy = LEGACY_PATHS[pathname]
  if (legacy) return NextResponse.redirect(new URL(legacy + search, request.url))
  const session = decodeURIComponent(request.cookies.get(SESSION_COOKIE)?.value ?? "")
  const fromSession = session.startsWith("1:")
  const token = fromSession || request.cookies.get(TOKEN_COOKIE)?.value
  const roles = (fromSession ? session.slice(2) : (request.cookies.get(ROLES_COOKIE)?.value ?? "")).split(",").filter(Boolean)

  const isAuthPage = AUTH_PAGES.some((p) => pathname === p || pathname.startsWith(p + "/"))
  const isPublic = PUBLIC_PAGES.some((p) => pathname === p || pathname.startsWith(p + "/"))

  if (isAuthPage) {
    if (token) return NextResponse.redirect(new URL(homeFor(roles), request.url))
    return NextResponse.next()
  }
  if (isPublic) return NextResponse.next()

  if (!token) {
    const url = new URL("/signin", request.url)
    if (pathname !== "/") url.searchParams.set("next", pathname + search)
    return NextResponse.redirect(url)
  }

  if (pathname === "/") return NextResponse.redirect(new URL(homeFor(roles), request.url))

  const mod = moduleForPath(pathname)
  if (mod && roles.length && !canAccess(roles, mod)) {
    return NextResponse.redirect(new URL("/access-denied", request.url))
  }
  return NextResponse.next()
}

export const config = {
  matcher: ["/((?!_next/static|_next/image|favicon.ico|sw.js|.*\\.(?:png|jpg|jpeg|svg|gif|webp|ico|txt|xml)$).*)"],
}
