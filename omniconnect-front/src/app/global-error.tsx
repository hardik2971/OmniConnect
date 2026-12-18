"use client"

import { useEffect } from "react"
import "./globals.css"
import { T } from "@/lib/i18n"

/** Last-resort boundary for errors in the root layout itself (it replaces <html>). */
export default function GlobalError({ error, reset, retry }: { error: unknown; reset?: () => void; retry?: () => void }) {
  useEffect(() => {
    console.error(error)
  }, [error])

  return (
    <html lang="en">
      <body className="min-h-full">
        <div className="app-canvas flex min-h-dvh flex-col items-center justify-center gap-4 px-4 text-center" role="alert">
          <p className="text-lg font-semibold text-fg"><T>OmniConnect couldn&apos;t load</T></p>
          <p className="max-w-md text-sm text-muted"><T>Something went wrong. Try again, or reload the page.</T></p>
          <div className="flex gap-2">
            <button
              type="button"
              onClick={() => (retry ?? reset)?.()}
              className="h-9 rounded-md bg-primary px-4 text-sm font-medium text-primary-fg"
            >
              <T>Try again</T>
            </button>
            <button
              type="button"
              onClick={() => window.location.reload()}
              className="h-9 rounded-md border border-border bg-surface px-4 text-sm font-medium text-fg"
            >
              <T>Reload</T>
            </button>
          </div>
        </div>
      </body>
    </html>
  )
}
