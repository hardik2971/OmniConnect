import type { Metadata } from "next"
import Link from "next/link"
import { ShieldOff } from "lucide-react"
import { BrandWordmark } from "@/components/layout/brand"
import { T } from "@/lib/i18n"

export const metadata: Metadata = { title: "Access denied" }

export default function Page() {
  return (
    <div className="app-canvas flex min-h-dvh flex-col items-center justify-center gap-5 p-6 text-center">
      <BrandWordmark />
      <div className="flex size-14 items-center justify-center rounded-2xl bg-danger-soft text-danger">
        <ShieldOff className="size-7" />
      </div>
      <div>
        <h1 className="text-2xl font-semibold"><T>Your role can&apos;t open that page</T></h1>
        <p className="mt-1 text-sm text-muted"><T>Ask a workspace owner or administrator to grant you access.</T></p>
      </div>
      <Link href="/" className="rounded-[10px] bg-primary px-4 py-2 text-sm font-medium text-primary-fg">
        <T>Go to your home page</T>
      </Link>
    </div>
  )
}
