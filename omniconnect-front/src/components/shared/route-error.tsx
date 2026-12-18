"use client"

import { useEffect, useRef } from "react"
import Link from "next/link"
import { usePathname } from "next/navigation"
import { AlertTriangle, Home, RefreshCw } from "lucide-react"
import { Button, buttonClass } from "@/components/ui/button"
import { T } from "@/lib/i18n"

export interface RouteErrorProps {
  error: unknown
  /** Clears the boundary and re-renders its children. */
  reset?: () => void
  /** Next 16: re-fetches the segment, then re-renders it. */
  retry?: () => void
  homeHref?: string
}

function messageOf(error: unknown) {
  if (error instanceof Error && error.message && process.env.NODE_ENV !== "production") return error.message
  return "Something went wrong while showing this page. Try again, or open another page."
}

/**
 * Fallback for a route segment's error boundary. It renders inside the app
 * shell, so the sidebar keeps working, and it clears itself as soon as the
 * pathname changes: a crash on one page never sticks to the next one.
 */
export function RouteError({ error, reset, retry, homeHref = "/dashboard" }: RouteErrorProps) {
  const pathname = usePathname()
  const crashedAt = useRef(pathname)

  useEffect(() => {
    console.error(error)
  }, [error])

  useEffect(() => {
    if (pathname !== crashedAt.current) reset?.()
  }, [pathname, reset])

  const digest = error && typeof error === "object" && "digest" in error ? String((error as { digest?: unknown }).digest ?? "") : ""

  return (
    <div className="flex flex-col items-center justify-center gap-4 py-16 text-center" role="alert">
      <div className="flex size-12 items-center justify-center rounded-2xl bg-danger-soft text-danger">
        <AlertTriangle className="size-6" />
      </div>
      <div>
        <p className="font-display text-base font-semibold text-fg"><T>This page couldn&apos;t load</T></p>
        <p className="mx-auto mt-1 max-w-md text-sm text-muted"><T>{messageOf(error)}</T></p>
        {digest && <p className="mt-2 font-mono text-xs text-muted"><T>Reference:</T> {digest}</p>}
      </div>
      <div className="flex flex-wrap items-center justify-center gap-2">
        <Button variant="primary" size="sm" onClick={() => (retry ?? reset)?.()}>
          <RefreshCw /> Try again
        </Button>
        <Link href={homeHref} className={buttonClass("outline", "sm")}>
          <Home className="size-4" /> <T>Go to dashboard</T>
        </Link>
      </div>
    </div>
  )
}

/** Default export shape expected by `error.tsx` files. */
export default function RouteErrorBoundary(props: RouteErrorProps) {
  return <RouteError {...props} />
}
