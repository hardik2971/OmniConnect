"use client"

import { useRef, useState } from "react"
import { FileText, Film, ImageIcon, Loader2, Paperclip, Upload, X } from "lucide-react"
import { toast } from "sonner"
import { uploadsApi } from "@/api/inbox.api"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { errorMessage } from "@/lib/http"
import { cn } from "@/lib/utils"
import { T, useT } from "@/lib/i18n"
import type { UploadedMedia } from "@/types/models"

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
  const t = useT()
  const [busy, setBusy] = useState(false)
  return (
    <div className="flex gap-2">
      <Input className="min-w-0 flex-1" aria-label={label} value={value} onChange={(e) => onChange(e.target.value)} placeholder="https://" />
      <label className="inline-flex h-10 cursor-pointer items-center gap-2 rounded-[10px] border border-border px-3 text-sm focus-within:border-primary hover:bg-surface-2">
        {busy ? <Loader2 className="size-4 animate-spin" /> : <Upload className="size-4" />} <T>Upload</T>
        <input
          type="file"
          className="sr-only"
          aria-label={t("Upload {name}", { name: t(label).toLowerCase() })}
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

/** Files a quick reply may carry, within WhatsApp's limits (the API checks them again). */
export const ATTACHMENT_ACCEPT = "image/jpeg,image/png,video/mp4,video/3gpp,application/pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.csv,.txt"

const KIND_ICON = { image: ImageIcon, video: Film, document: FileText } as const

function kindOf(m: Pick<UploadedMedia, "media_type" | "mime_type">): keyof typeof KIND_ICON {
  const t = m.media_type ?? (m.mime_type?.startsWith("image/") ? "image" : m.mime_type?.startsWith("video/") ? "video" : "document")
  return t === "image" || t === "video" ? t : "document"
}

/** A stored file shown as a small chip with an optional remove button. */
export function AttachmentChip({ media, onRemove, className }: { media: UploadedMedia; onRemove?: () => void; className?: string }) {
  const t = useT()
  const Icon = KIND_ICON[kindOf(media)]
  return (
    <span className={cn("inline-flex max-w-full items-center gap-1.5 rounded-lg border border-border bg-surface-2 px-2 py-1 text-xs", className)}>
      {kindOf(media) === "image" && media.url ? (
        // eslint-disable-next-line @next/next/no-img-element
        <img src={media.url} alt="" className="size-5 shrink-0 rounded object-cover" />
      ) : (
        <Icon className="size-3.5 shrink-0 text-muted" />
      )}
      <span className="min-w-0 truncate">{media.file_name || <T>File</T>}</span>
      {!!media.size && <span className="shrink-0 text-muted">{formatBytes(media.size)}</span>}
      {onRemove && (
        <button type="button" onClick={onRemove} aria-label={t("Remove the file")} className="shrink-0 rounded p-0.5 text-muted hover:text-fg">
          <X className="size-3" />
        </button>
      )}
    </span>
  )
}

/** One optional file (image, video or document) uploaded to /uploads; the value is the stored file or null. */
export function AttachmentField({
  value,
  onChange,
  label,
  accept = ATTACHMENT_ACCEPT,
  folder = "uploads",
}: {
  value: UploadedMedia | null
  onChange: (media: UploadedMedia | null) => void
  label: string
  accept?: string
  folder?: string
}) {
  const [busy, setBusy] = useState(false)
  const input = useRef<HTMLInputElement>(null)
  const pick = async (f: File) => {
    setBusy(true)
    try {
      const up = await uploadsApi.upload(f, folder)
      onChange({ id: up.id ?? "", url: up.url, mime_type: up.mime_type ?? f.type, file_name: up.file_name ?? f.name, size: up.size ?? f.size, media_type: up.media_type })
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className="flex flex-wrap items-center gap-2">
      {value ? (
        <>
          <AttachmentChip media={value} onRemove={() => onChange(null)} className="h-10 px-3 text-sm" />
          <Button type="button" variant="ghost" size="sm" loading={busy} onClick={() => input.current?.click()}>
            Replace
          </Button>
        </>
      ) : (
        <button
          type="button"
          disabled={busy}
          onClick={() => input.current?.click()}
          className="inline-flex h-10 w-full items-center justify-center gap-2 rounded-[10px] border border-dashed border-border text-sm text-muted hover:bg-surface-2 hover:text-fg disabled:opacity-60"
        >
          {busy ? <Loader2 className="size-4 animate-spin" /> : <Paperclip className="size-4" />} <T>Attach an image, video or document</T>
        </button>
      )}
      <input
        ref={input}
        type="file"
        className="sr-only"
        aria-label={label}
        accept={accept}
        onChange={(e) => {
          const f = e.target.files?.[0]
          e.target.value = ""
          if (f) void pick(f)
        }}
      />
    </div>
  )
}

function formatBytes(n: number) {
  return n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`
}
