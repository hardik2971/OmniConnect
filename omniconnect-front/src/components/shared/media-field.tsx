"use client"

import { useState } from "react"
import { Loader2, Upload } from "lucide-react"
import { toast } from "sonner"
import { uploadsApi } from "@/api/inbox.api"
import { Input } from "@/components/ui/input"
import { errorMessage } from "@/lib/http"

const ACCEPT: Record<string, string | undefined> = { IMAGE: "image/jpeg,image/png", VIDEO: "video/mp4,video/3gpp" }

/** A file picked from the computer or given as a link. */
export function MediaField({
  value,
  onChange,
  format,
  label,
  folder = "templates",
}: {
  value: string
  onChange: (url: string) => void
  /** WhatsApp header format: limits what can be picked. */
  format?: string
  label: string
  folder?: string
}) {
  const [busy, setBusy] = useState(false)
  return (
    <div className="flex gap-2">
      <Input className="min-w-0 flex-1" aria-label={label} value={value} onChange={(e) => onChange(e.target.value)} placeholder="https://" />
      <label className="inline-flex h-10 cursor-pointer items-center gap-2 rounded-[10px] border border-border px-3 text-sm focus-within:border-primary hover:bg-surface-2">
        {busy ? <Loader2 className="size-4 animate-spin" /> : <Upload className="size-4" />} Upload
        <input
          type="file"
          className="sr-only"
          aria-label={`Upload ${label.toLowerCase()}`}
          accept={format ? ACCEPT[format] : undefined}
          disabled={busy}
          onChange={async (e) => {
            const f = e.target.files?.[0]
            e.target.value = ""
            if (!f) return
            setBusy(true)
            try {
              onChange((await uploadsApi.upload(f, folder)).url)
            } catch (err) {
              toast.error(errorMessage(err))
            } finally {
              setBusy(false)
            }
          }}
        />
      </label>
    </div>
  )
}
