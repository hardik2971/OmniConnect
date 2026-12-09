"use client"

import { RouteError, type RouteErrorProps } from "@/components/shared/route-error"

export default function RootError(props: RouteErrorProps) {
  return (
    <div className="app-canvas flex min-h-dvh items-center justify-center px-4">
      <RouteError {...props} homeHref="/" />
    </div>
  )
}
