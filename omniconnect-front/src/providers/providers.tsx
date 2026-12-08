"use client"

import { useState } from "react"
import { QueryClient, QueryClientProvider } from "@tanstack/react-query"
import { ThemeProvider } from "next-themes"
import { MotionConfig } from "framer-motion"
import { Toaster } from "sonner"
import { ApiError } from "@/lib/http"
import { ConfirmHost } from "@/components/shared/confirm"

export function Providers({ children }: { children: React.ReactNode }) {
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
