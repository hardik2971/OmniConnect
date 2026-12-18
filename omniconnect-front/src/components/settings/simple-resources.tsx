"use client"

import { useState } from "react"
import { Badge } from "@/components/ui/badge"
import { Select } from "@/components/ui/input"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { cannedResponsesApi } from "@/api/inbox.api"
import { contactSourcesApi, tagsApi } from "@/api/contacts.api"
import { formatDate, formatNumber, hueFor } from "@/lib/utils"
import { AttachmentChip } from "@/components/shared/media-field"
import { CHANNELS, type Channel } from "@/lib/channels"
import { useT } from "@/lib/i18n"
import type { CannedResponse, Tag, UploadedMedia } from "@/types/models"

export function CannedResponsesView() {
  const t = useT()
  const [status, setStatus] = useState("")
  return (
    <>
      <PageHeader title="Canned responses" description="Saved replies. Type / followed by the shortcut in the inbox to insert one, or let it answer customers by itself." />
      <CrudSection<CannedResponse>
        queryKey={["canned-responses"]}
        api={cannedResponsesApi}
        entity="Response"
        createLabel="New response"
        filters={{ is_active: status || undefined }}
        toolbar={
          <Select aria-label={t("Status")} value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-36">
            <option value="">Any status</option>
            <option value="1">Active</option>
            <option value="0">Paused</option>
          </Select>
        }
        formSize="lg"
        toForm={(r) => ({ ...r, media_id: r.media ?? null, channels: r.channels ?? [] })}
        toBody={(v) => ({ ...v, media_id: (v.media_id as UploadedMedia | null)?.id ?? null, channels: (v.channels as string[] | undefined)?.length ? v.channels : null })}
        fields={[
          { name: "title", label: "Title", required: true },
          { name: "shortcut", label: "Shortcut", placeholder: "thanks", hint: "Letters, numbers and dashes." },
          { name: "body", label: "Message", type: "textarea", required: true, hint: "Fill in details with {{name}}, {{first_name}}, {{phone}}, {{email}} or {{business_name}}." },
          { name: "media_id", label: "File", type: "file", folder: "canned", full: true, hint: "Optional. Sent with the message: an image (JPG or PNG, up to 5 MB), a video (MP4, up to 16 MB) or a document such as a PDF." },
          {
            name: "channels",
            label: "Channels",
            type: "multiselect",
            full: true,
            hint: "Offered in chats on these channels only. Pick none to use it everywhere.",
            options: (Object.keys(CHANNELS) as Channel[]).map((c) => ({ value: c, label: CHANNELS[c].label })),
          },
          { name: "is_active", label: "Active", type: "switch", defaultValue: true },
          { name: "auto_reply", label: "Reply automatically", type: "switch", hint: "Only when no person, chatbot, AI agent or rule is handling the chat." },
          { name: "trigger_keywords", label: "Words that trigger it", type: "chips", placeholder: "opening hours, timings", showWhen: (v) => !!v.auto_reply },
          {
            name: "match_type",
            label: "Match",
            type: "select",
            required: true,
            full: true,
            defaultValue: "contains",
            showWhen: (v) => !!v.auto_reply,
            options: [
              { value: "contains", label: "The message contains the words" },
              { value: "exact", label: "The whole message is the words" },
              { value: "fuzzy", label: "Close enough, spelling mistakes allowed" },
            ],
          },
        ]}
        columns={[
          { key: "title", header: "Title", sortable: true, cell: (r) => <span className="font-medium">{r.title}</span> },
          { key: "shortcut", header: "Shortcut", cell: (r) => (r.shortcut ? <code className="rounded bg-surface-2 px-1.5 py-0.5 text-xs">/{r.shortcut}</code> : <span className="text-muted">—</span>) },
          {
            key: "body",
            header: "Message",
            hideOnMobile: true,
            cell: (r) => (
              <div className="max-w-md space-y-1">
                <p className="line-clamp-2 text-muted">{r.body}</p>
                {r.media && <AttachmentChip media={r.media} />}
              </div>
            ),
          },
          {
            key: "auto_reply",
            header: "Automatic reply",
            hideOnMobile: true,
            cell: (r) =>
              r.auto_reply ? (
                <span className="flex max-w-56 flex-wrap gap-1">
                  {(r.trigger_keywords ?? []).slice(0, 3).map((k) => (
                    <Badge key={k} tone="accent">
                      {k}
                    </Badge>
                  ))}
                  {(r.trigger_keywords?.length ?? 0) > 3 && <Badge>+{(r.trigger_keywords?.length ?? 0) - 3}</Badge>}
                </span>
              ) : (
                <span className="text-muted">{t("Off")}</span>
              ),
          },
          { key: "usage_count", header: "Used", sortable: true, hideOnMobile: true, cell: (r) => <span className="tabular-nums text-muted">{formatNumber(r.usage_count ?? 0)}</span> },
          { key: "is_active", header: "Status", cell: (r) => (r.is_active === false ? <Badge>{t("Paused")}</Badge> : <Badge tone="success" dot>{t("Active")}</Badge>) },
        ]}
        empty={{ title: "No canned responses yet", description: "Save the answers your team types most often." }}
      />
    </>
  )
}

export function TagsView() {
  return (
    <>
      <PageHeader title="Tags" description="Label contacts and conversations to filter, segment and automate." />
      <CrudSection<Tag>
        queryKey={["tags"]}
        api={tagsApi}
        entity="Tag"
        fields={[
          { name: "name", label: "Name", required: true, max: 255 },
          { name: "color", label: "Colour", type: "color", defaultValue: "#0e9f7e" },
        ]}
        columns={[
          {
            key: "name",
            header: "Tag",
            sortable: true,
            cell: (t) => (
              <span
                className="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[13px] font-medium"
                style={{ background: `color-mix(in oklab, ${t.color ?? `hsl(${hueFor(t.name)} 60% 45%)`} 16%, transparent)`, color: t.color ?? `hsl(${hueFor(t.name)} 50% 35%)` }}
              >
                <span className="size-1.5 rounded-full bg-current" />
                {t.name}
              </span>
            ),
          },
          { key: "usage_count", header: "Used on", cell: (t) => <span className="text-muted">{formatNumber(t.usage_count ?? 0)}</span> },
          { key: "created_at", header: "Created", hideOnMobile: true, cell: (t) => <span className="text-muted">{formatDate(t.created_at)}</span> },
        ]}
      />
    </>
  )
}

export function ContactSourcesView() {
  return (
    <>
      <PageHeader title="Contact sources" description="Track where contacts come from, like your website, a store or an event." />
      <CrudSection<{ id: string; name: string; created_at?: string }>
        queryKey={["contact-sources"]}
        api={contactSourcesApi}
        entity="Source"
        fields={[{ name: "name", label: "Name", required: true }]}
        columns={[
          { key: "name", header: "Source", sortable: true, cell: (s) => <span className="font-medium">{s.name}</span> },
          { key: "created_at", header: "Created", cell: (s) => <span className="text-muted">{formatDate(s.created_at)}</span> },
        ]}
      />
    </>
  )
}
