"use client"

/* eslint-disable @next/next/no-img-element */
import { useRef, useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { FileText, Film, Image as ImageIcon, Music, Trash2, Upload } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { CrudSection, type CrudResource } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { Stagger, StaggerItem } from "@/components/shared/motion"
import { confirm } from "@/components/shared/confirm"
import type { FieldDef } from "@/components/shared/resource-form"
import {
  contactAttributeMaterialsApi, mediaMaterialsApi, notificationMaterialsApi, teamAssignmentMaterialsApi, teamsApi,
  textMaterialsApi, userAssignmentMaterialsApi, usersApi, type Material, type MediaType,
} from "@/api/settings.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { formatDate } from "@/lib/utils"
import { useT } from "@/lib/i18n"

type Kind = "text" | "media" | "notification" | "attribute" | "team" | "user"

const MEDIA_TYPES: { value: MediaType; label: string; upload: string; empty: string; icon: React.ReactNode; accept: string }[] = [
  { value: "image", label: "Images", upload: "Upload image", empty: "No images yet", icon: <ImageIcon />, accept: "image/*" },
  { value: "video", label: "Videos", upload: "Upload video", empty: "No videos yet", icon: <Film />, accept: "video/*" },
  { value: "audio", label: "Audio", upload: "Upload audio", empty: "No audio yet", icon: <Music />, accept: "audio/*" },
  { value: "document", label: "Documents", upload: "Upload document", empty: "No documents yet", icon: <FileText />, accept: ".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv" },
]

function MediaLibrary() {
  const t = useT()
  const [type, setType] = useState<MediaType>("image")
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ["media-materials", type], queryFn: () => mediaMaterialsApi.list(type, { per_page: 60 }) })
  const [file, setFile] = useState<File | null>(null)
  const [title, setTitle] = useState("")
  const [busy, setBusy] = useState(false)
  const fileRef = useRef<HTMLInputElement>(null)
  const remove = useMutate((id: string) => mediaMaterialsApi.remove(id), { success: "File deleted", invalidate: [["media-materials"]] })
  const meta = MEDIA_TYPES.find((m) => m.value === type)!

  const upload = async () => {
    if (!file) return
    setBusy(true)
    try {
      await mediaMaterialsApi.upload(type, file, title || file.name)
      qc.invalidateQueries({ queryKey: ["media-materials"] })
      toast.success(t("File uploaded"))
      setFile(null)
      setTitle("")
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  const items = q.data?.items ?? []
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Tabs size="sm" value={type} onChange={setType} items={MEDIA_TYPES.map((m) => ({ value: m.value, label: m.label }))} />
        <Button size="sm" onClick={() => fileRef.current?.click()}>
          <Upload /> {t(meta.upload)}
        </Button>
        <input
          ref={fileRef}
          type="file"
          accept={meta.accept}
          hidden
          onChange={(e) => {
            const f = e.target.files?.[0] ?? null
            setFile(f)
            setTitle(f?.name.replace(/\.[^.]+$/, "") ?? "")
            e.target.value = ""
          }}
        />
      </div>
      {q.isLoading ? (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
          {Array.from({ length: 8 }).map((_, i) => (
            <Skeleton key={i} className="aspect-[4/3] rounded-xl" />
          ))}
        </div>
      ) : q.error ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : items.length === 0 ? (
        <EmptyState icon={meta.icon} title={meta.empty} description="Upload files once and reuse them in replies, campaigns and chatbots." />
      ) : (
        <Stagger className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
          {items.map((m) => (
            <StaggerItem key={m.id} className="group overflow-hidden rounded-xl border border-border bg-surface shadow-soft">
              <div className="flex aspect-[4/3] items-center justify-center bg-surface-2 text-muted [&_svg]:size-8">
                {type === "image" && m.url ? <img src={m.url} alt={m.title ?? ""} className="size-full object-cover" /> : meta.icon}
              </div>
              <div className="flex items-center gap-2 p-2.5">
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm font-medium">{m.title ?? t("Untitled")}</p>
                  <p className="truncate text-[11px] text-muted">{m.file_name ? `${m.file_name} · ` : ""}{formatDate(m.created_at)}</p>
                </div>
                <Button
                  variant="ghost"
                  size="icon-sm"
                  aria-label="Delete file"
                  onClick={async () => {
                    if (await confirm({ title: "Delete this file?", danger: true, confirmLabel: "Delete" })) remove.mutate(m.id)
                  }}
                >
                  <Trash2 />
                </Button>
              </div>
            </StaggerItem>
          ))}
        </Stagger>
      )}
      <Dialog
        open={!!file}
        onClose={() => setFile(null)}
        title="Upload file"
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setFile(null)}>
              Cancel
            </Button>
            <Button loading={busy} onClick={upload}>
              Upload
            </Button>
          </>
        }
      >
        <div className="space-y-3">
          <p className="truncate rounded-lg bg-surface-2 px-3 py-2 text-sm">{file?.name}</p>
          <Field label="Title" htmlFor="mat-title">
            <Input id="mat-title" value={title} onChange={(e) => setTitle(e.target.value)} />
          </Field>
        </div>
      </Dialog>
    </div>
  )
}

function useNameOptions(kind: Kind) {
  const teams = useQuery({ queryKey: ["teams", "names"], queryFn: teamsApi.names, enabled: kind === "team" })
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names, enabled: kind === "user" || kind === "notification" })
  return {
    teams: (Array.isArray(teams.data) ? teams.data : []).map((t) => ({ value: t.id, label: t.name })),
    users: (Array.isArray(users.data) ? users.data : []).map((u) => ({ value: u.id, label: u.name || u.email || u.id })),
  }
}

type Values = Record<string, unknown>
const str = (v: unknown) => (typeof v === "string" ? v.trim() : "")

/** "attribute = value" per line ⇄ [{attribute, value}]. */
function attributesToText(rows: Material["attributes"]) {
  return (Array.isArray(rows) ? rows : []).map((r) => `${r.attribute} = ${r.value ?? ""}`).join("\n")
}
function textToAttributes(text: unknown) {
  return str(text)
    .split("\n")
    .map((line) => line.trim())
    .filter(Boolean)
    .map((line) => {
      const i = line.indexOf("=")
      return i < 0 ? { attribute: line, value: "" } : { attribute: line.slice(0, i).trim(), value: line.slice(i + 1).trim() }
    })
    .filter((r) => r.attribute)
}

interface KindConfig {
  api: CrudResource<Material>
  fields: FieldDef[]
  entity: string
  key: string
  desc: string
  toForm: (m: Material) => Values
  toBody: (v: Values) => Values
  label: (m: Material) => string
  content: (m: Material) => string
}

export function MaterialsView() {
  const t = useT()
  const [kind, setKind] = useState<Kind>("text")
  const opts = useNameOptions(kind)
  const userName = (id: string) => opts.users.find((u) => u.value === id)?.label ?? t("Removed member")

  const config: Record<Exclude<Kind, "media">, KindConfig> = {
    text: {
      api: textMaterialsApi,
      entity: "Text",
      key: "text-materials",
      desc: "Reusable message text for chatbots, rules and sequences.",
      fields: [
        { name: "title", label: "Title", required: true, max: 255 },
        { name: "content", label: "Text", type: "textarea", required: true, max: 4096 },
      ],
      toForm: (m) => ({ title: m.title ?? "", content: m.content ?? "" }),
      toBody: (v) => ({ title: str(v.title), content: str(v.content) }),
      label: (m) => m.title ?? t("Untitled"),
      content: (m) => m.content ?? "",
    },
    notification: {
      api: notificationMaterialsApi,
      entity: "Notification",
      key: "notification-materials",
      desc: "Alert these members in OmniConnect when a chatbot or rule uses it.",
      fields: [
        { name: "title", label: "Alert title", required: true, max: 255 },
        { name: "user_ids", label: "Notify these members", type: "multiselect", options: opts.users, required: true },
      ],
      toForm: (m) => ({ title: m.title ?? "", user_ids: Array.isArray(m.user_ids) ? m.user_ids : [] }),
      toBody: (v) => ({ title: str(v.title), user_ids: Array.isArray(v.user_ids) ? v.user_ids : [] }),
      label: (m) => m.title ?? t("Untitled"),
      content: (m) => (Array.isArray(m.user_ids) ? m.user_ids.map(userName).join(", ") : ""),
    },
    attribute: {
      api: contactAttributeMaterialsApi,
      entity: "Attribute preset",
      key: "contact-attribute-materials",
      desc: "Set contact attributes to fixed values from a chatbot or rule.",
      fields: [
        { name: "name", label: "Name", required: true, max: 255 },
        {
          name: "attributes_text",
          label: "Attributes",
          type: "textarea",
          required: true,
          placeholder: "plan = gold\nsource = website",
          hint: "One per line, as attribute = value. New attributes are created for you.",
        },
      ],
      toForm: (m) => ({ name: m.name ?? "", attributes_text: attributesToText(m.attributes) }),
      toBody: (v) => ({ name: str(v.name), attributes: textToAttributes(v.attributes_text) }),
      label: (m) => m.name ?? t("Untitled"),
      content: (m) => (Array.isArray(m.attributes) ? m.attributes.map((a) => `${a.attribute} = ${a.value}`).join(", ") : ""),
    },
    team: {
      api: teamAssignmentMaterialsApi,
      entity: "Team assignment",
      key: "team-assignment-materials",
      desc: "Route a conversation to a team.",
      fields: [
        { name: "name", label: "Name", required: true, max: 255 },
        { name: "assigned_to", label: "Team", type: "select", options: opts.teams, required: true },
        { name: "description", label: "Description", type: "textarea", max: 1000 },
      ],
      toForm: (m) => ({ name: m.name ?? "", assigned_to: m.assigned_to ?? "", description: m.description ?? "" }),
      toBody: (v) => ({ name: str(v.name), assigned_to: v.assigned_to, description: str(v.description) || null }),
      label: (m) => m.name ?? t("Untitled"),
      content: (m) => (m.assigned_team?.name ? t("Team: {name}", { name: m.assigned_team.name }) : ""),
    },
    user: {
      api: userAssignmentMaterialsApi,
      entity: "Member assignment",
      key: "user-assignment-materials",
      desc: "Route a conversation to a specific member.",
      fields: [
        { name: "name", label: "Name", required: true, max: 255 },
        { name: "assigned_to", label: "Member", type: "select", options: opts.users, required: true },
        { name: "description", label: "Description", type: "textarea", max: 1000 },
      ],
      toForm: (m) => ({ name: m.name ?? "", assigned_to: m.assigned_to ?? "", description: m.description ?? "" }),
      toBody: (v) => ({ name: str(v.name), assigned_to: v.assigned_to, description: str(v.description) || null }),
      label: (m) => m.name ?? t("Untitled"),
      content: (m) => (m.assigned_user ? t("Member: {name}", { name: m.assigned_user.name || m.assigned_user.email || "" }) : ""),
    },
  }

  return (
    <>
      <PageHeader title="Materials" description="Reusable building blocks for replies, chatbots and rules." />
      <Tabs<Kind>
        className="mb-5"
        value={kind}
        onChange={setKind}
        items={[
          { value: "text", label: "Text" },
          { value: "media", label: "Media" },
          { value: "notification", label: "Notifications" },
          { value: "attribute", label: "Attributes" },
          { value: "team", label: "Team assignment" },
          { value: "user", label: "Member assignment" },
        ]}
      />
      {kind === "media" ? (
        <MediaLibrary />
      ) : (
        <div key={kind}>
          <p className="mb-3 text-sm text-muted">{t(config[kind].desc)}</p>
          <CrudSection<Material>
            queryKey={[config[kind].key]}
            api={config[kind].api}
            entity={config[kind].entity}
            fields={config[kind].fields}
            toForm={config[kind].toForm}
            toBody={config[kind].toBody}
            formSize="lg"
            columns={[
              { key: "name", header: "Name", cell: (m) => <span className="font-medium">{config[kind].label(m)}</span> },
              {
                key: "content",
                header: "Content",
                hideOnMobile: true,
                cell: (m) => <p className="line-clamp-1 max-w-md text-muted">{config[kind].content(m) || "—"}</p>,
              },
              { key: "created_at", header: "Created", hideOnMobile: true, cell: (m) => <span className="text-muted">{formatDate(m.created_at)}</span> },
            ]}
          />
        </div>
      )}
    </>
  )
}
