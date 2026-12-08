"use client"

import { create } from "zustand"
import { persist } from "zustand/middleware"

interface UiState {
  collapsed: boolean
  mobileNav: boolean
  palette: boolean
  toggleCollapsed: () => void
  setMobileNav: (v: boolean) => void
  setPalette: (v: boolean) => void
}

export const useUiStore = create<UiState>()(
  persist(
    (set) => ({
      collapsed: false,
      mobileNav: false,
      palette: false,
      toggleCollapsed: () => set((s) => ({ collapsed: !s.collapsed })),
      setMobileNav: (v) => set({ mobileNav: v }),
      setPalette: (v) => set({ palette: v }),
    }),
    { name: "omniconnect-ui", partialize: (s) => ({ collapsed: s.collapsed }) },
  ),
)
