"use client"

import { useEffect, useState } from "react"
import { QueryClient, QueryClientProvider } from "@tanstack/react-query"
import { ThemeProvider } from "next-themes"
import { MotionConfig } from "framer-motion"
import { Toaster } from "sonner"
import { ApiError } from "@/lib/http"
import { ConfirmHost } from "@/components/shared/confirm"
import { applyLanguage, isLanguage, rememberedLanguage } from "@/lib/i18n"
import { useAuthStore } from "@/store/auth-store"

/** The choice on this device comes first, then the one on the profile. */
function useInterfaceLanguage() {
  const profile = useAuthStore((s) => s.user?.language)
  useEffect(() => {
    void applyLanguage(rememberedLanguage() ?? (isLanguage(profile) ? profile : "en"))
  }, [profile])
}

export function Providers({ children }: { children: React.ReactNode }) {
  useInterfaceLanguage()
  const [client] = useState(
    () =>
      new QueryClient({
        defaultOptions: {
          queries: {
            staleTime: 30_000,
            refetchOnWindowFocus: false,
            retry: (count, err) => {
              if (err instanceof ApiError && [401, 403, 404, 422].includes(err.status)) return false
              return count < 1
            },
          },
        },
      }),
  )
  return (
    <ThemeProvider attribute="class" defaultTheme="system" enableSystem disableTransitionOnChange>
      <QueryClientProvider client={client}>
        <MotionConfig reducedMotion="user">
          {children}
          <ConfirmHost />
          <Toaster
            position="bottom-right"
            toastOptions={{
              classNames: {
                toast: "!rounded-xl !border-border !bg-surface !text-fg !shadow-float",
                description: "!text-muted",
              },
            }}
          />
        </MotionConfig>
      </QueryClientProvider>
    </ThemeProvider>
  )
}
