/** The Sanctum token lives in a first-party cookie so the edge proxy can do an
 *  optimistic auth redirect, and in the persisted auth store for the client. */
export const TOKEN_COOKIE = "oc_token"
export const ROLES_COOKIE = "oc_roles"

const MAX_AGE = 60 * 60 * 24 * 30

function write(name: string, value: string, maxAge: number) {
  if (typeof document === "undefined") return
  const secure = typeof location !== "undefined" && location.protocol === "https:" ? "; Secure" : ""
  document.cookie = `${name}=${encodeURIComponent(value)}; Path=/; Max-Age=${maxAge}; SameSite=Lax${secure}`
}

export function readCookie(name: string): string | null {
  if (typeof document === "undefined") return null
  const match = document.cookie.split("; ").find((c) => c.startsWith(`${name}=`))
  return match ? decodeURIComponent(match.split("=").slice(1).join("=")) : null
}

export function setAuthCookies(token: string, roles: string[]) {
  write(TOKEN_COOKIE, token, MAX_AGE)
  write(ROLES_COOKIE, roles.join(","), MAX_AGE)
}

export function setRolesCookie(roles: string[]) {
  write(ROLES_COOKIE, roles.join(","), MAX_AGE)
}

export function clearAuthCookies() {
  write(TOKEN_COOKIE, "", 0)
  write(ROLES_COOKIE, "", 0)
}

export function getToken(): string | null {
  return readCookie(TOKEN_COOKIE)
}
