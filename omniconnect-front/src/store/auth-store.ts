"use client"

import { create } from "zustand"
import { persist } from "zustand/middleware"
import { clearAuthCookies, setAuthCookies, setRolesCookie } from "@/lib/auth-token"
import { registerUnauthorizedHandler } from "@/lib/http"
import type { AuthPayload, Business, Role, User, WorkspaceAccount } from "@/types/models"

interface AuthState {
  token: string | null
  user: User | null
  business: Business | null
  roles: Role[]
  /** Every workspace this person belongs to. */
  accounts: WorkspaceAccount[]
  challengeToken: string | null
  pendingEmail: string | null
  setSession: (p: AuthPayload) => void
  setProfile: (p: { user: User; business: Business | null; roles: Role[]; accounts?: WorkspaceAccount[] }) => void
  setPending: (p: { challengeToken?: string | null; email?: string | null }) => void
  updateUser: (patch: Partial<User>) => void
  updateBusiness: (patch: Partial<Business>) => void
  logout: () => void
}

export const useAuthStore = create<AuthState>()(
  persist(
    (set, get) => ({
      token: null,
      user: null,
      business: null,
      roles: [],
      accounts: [],
      challengeToken: null,
      pendingEmail: null,
      setSession: (p) => {
        const roles = (p.roles ?? p.business?.roles ?? p.user.roles ?? []) as Role[]
        if (p.token) setAuthCookies(p.token, roles)
        set({
          token: p.token ?? get().token,
          user: p.user,
          business: p.business ?? null,
          roles,
          accounts: p.accounts ?? [],
          challengeToken: null,
        })
      },
      setProfile: ({ user, business, roles, accounts }) => {
        setRolesCookie(roles)
        set((s) => ({ user, business, roles, accounts: accounts ?? s.accounts }))
      },
      setPending: ({ challengeToken, email }) =>
        set((s) => ({
          challengeToken: challengeToken === undefined ? s.challengeToken : challengeToken,
          pendingEmail: email === undefined ? s.pendingEmail : email,
        })),
      updateUser: (patch) => set((s) => ({ user: s.user ? { ...s.user, ...patch } : s.user })),
      updateBusiness: (patch) => set((s) => ({ business: s.business ? { ...s.business, ...patch } : s.business })),
      logout: () => {
        clearAuthCookies()
        set({ token: null, user: null, business: null, roles: [], accounts: [], challengeToken: null, pendingEmail: null })
      },
    }),
    { name: "omniconnect-auth" },
  ),
)

registerUnauthorizedHandler(() => useAuthStore.getState().logout())

export const useRoles = () => useAuthStore((s) => s.roles)
