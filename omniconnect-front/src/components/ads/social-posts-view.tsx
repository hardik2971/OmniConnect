"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Camera, Copy, ExternalLink, ImagePlus, MoreHorizontal, Pencil, Plus, Trash2, X } from "lucide-react"
import { toast } from "sonner"
import { socialPostsApi, type SocialPost, type SocialPostBody, type SocialTarget } from "@/api/ads.api"
import { uploadsApi } from "@/api/inbox.api"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { SkeletonRows } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { Checkbox } from "@/components/ui/switch"
import { CampaignsNav } from "@/components/campaigns/campaigns-nav"
import { MetaAccountCard } from "@/components/connectors/meta-account"
import { confirm } from "@/components/shared/confirm"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { useCanSpend } from "@/components/ads/ads-shared"
import { useDebounce } from "@/hooks/use-debounce"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { T, translate, useT } from "@/lib/i18n"
import { formatDate, humanize } from "@/lib/utils"

const STATUSES = ["draft", "scheduled", "published", "partly", "failed"] as const
const statusLabel = (s: string) => (s === "partly" ? "Partly published" : humanize(s))
const key = (p: SocialTarget) => `${p.type}:${p.page_id}`
const localTime = (iso: string) => {
  const d = new Date(iso)
  return new Date(d.getTime() - d.getTimezoneOffset() * 60_000).toISOString().slice(0, 16)
}

function PlaceIcon({ type }: { type: SocialTarget["type"] }) {
  return type === "instagram" ? <Camera className="size-4 shrink-0 text-muted" aria-label="Instagram" /> : <span className="w-4 shrink-0 text-center font-display font-bold text-muted" role="img" aria-label="Facebook">f</span>
}

function PostDialog({ post, onClose }: { post: SocialPost | null; onClose: () => void }) {
  const t = useT()
  const places = useQuery({ queryKey: ["social-posts", "places"], queryFn: socialPostsApi.places, retry: false })
  const [text, setText] = useState(post?.text ?? "")
  const [media, setMedia] = useState(post?.media ?? null)
  const [targets, setTargets] = useState<SocialTarget[]>(post?.targets.map(({ type, page_id, name }) => ({ type, page_id, name })) ?? [])
  const [send, setSend] = useState<SocialPostBody["send"]>(post?.scheduled_at ? "schedule" : "now")
  const [at, setAt] = useState(post?.scheduled_at ? localTime(post.scheduled_at) : "")
  const [uploading, setUploading] = useState(false)
  const instagram = targets.some((x) => x.type === "instagram")
  const save = useMutate(
    (as: SocialPostBody["send"]) => {
      const body: SocialPostBody = { text: text.trim() || null, media_id: media?.id ?? null, send: as, scheduled_at: as === "schedule" ? new Date(at).toISOString() : null, targets }
      return post ? socialPostsApi.update(post.id, body) : socialPostsApi.create(body)
    },
    {
      success: (p) => (p.status === "draft" ? "Draft saved" : p.status === "scheduled" ? "Post scheduled" : "Publishing. This can take a minute."),
      invalidate: [["social-posts"]],
      onSuccess: onClose,
    },
  )
  const problem = !text.trim() && !media
    ? "Write something or add a picture."
    : !targets.length
      ? "Choose where to post."
      : instagram && !media
        ? "Instagram needs a picture or a video."
        : instagram && text.length > 2200
          ? "Instagram allows at most 2,200 characters."
          : send === "schedule" && !at
            ? "Choose a day and time."
            : null

  return (
    <Dialog open onClose={onClose} title={post ? "Edit post" : "New post"} size="lg">
      <div className="space-y-5">
        <fieldset>
          <legend className="mb-2 text-[13px] font-medium">
            <T>Where to post</T>
          </legend>
          {places.isLoading ? (
            <SkeletonRows rows={2} />
          ) : places.error ? (
            <p role="alert" className="text-sm text-danger">
              {t(errorMessage(places.error))}
            </p>
          ) : !places.data?.length ? (
            <p className="text-sm text-muted">
              <T>No Facebook Page was allowed. Sign in with Facebook again and tick your Pages.</T>
            </p>
          ) : (
            <ul className="grid grid-cols-1 gap-1 sm:grid-cols-2">
              {places.data.map((p) => {
                const on = targets.some((x) => key(x) === key(p))
                return (
                  <li key={key(p)}>
                    <label className="flex min-h-10 cursor-pointer items-center gap-2.5 rounded-lg px-2 hover:bg-surface-2">
                      <Checkbox checked={on} label={`${t(humanize(p.type))}: ${p.name}`} onCheckedChange={(v) => setTargets(v ? [...targets, p] : targets.filter((x) => key(x) !== key(p)))} />
                      <PlaceIcon type={p.type} />
                      <span className="min-w-0 truncate text-sm">{p.name}</span>
                    </label>
                  </li>
                )
              })}
            </ul>
          )}
        </fieldset>
        <Field label="Text" htmlFor="post-text">
          <Textarea id="post-text" className="min-h-32" maxLength={5000} value={text} onChange={(e) => setText(e.target.value)} />
        </Field>
        <div className="flex items-center gap-3">
          {media && (
            <div className="relative size-24 shrink-0 overflow-hidden rounded-lg border border-border bg-surface-2">
              {media.media_type === "video" ? (
                <video src={media.url} className="size-full object-cover" muted />
              ) : (
                // eslint-disable-next-line @next/next/no-img-element
                <img src={media.url} alt={media.file_name ?? ""} className="size-full object-cover" />
              )}
              <button type="button" onClick={() => setMedia(null)} aria-label={t("Remove the file")} className="absolute right-1 top-1 rounded-full bg-surface p-1 shadow-soft">
                <X className="size-3.5" />
              </button>
            </div>
          )}
          <label className="inline-flex h-10 cursor-pointer items-center gap-2 rounded-[10px] border border-border px-3 text-sm focus-within:border-primary hover:bg-surface-2">
            <ImagePlus className="size-4" /> {t(uploading ? "Uploading…" : media ? "Change" : "Add a picture or video")}
            <input
              type="file"
              className="sr-only"
              accept="image/jpeg,image/png,video/mp4"
              disabled={uploading}
              onChange={async (e) => {
                const f = e.target.files?.[0]
                e.target.value = ""
                if (!f) return
                setUploading(true)
                try {
                  const u = await uploadsApi.upload(f, "social")
                  setMedia({ id: u.id!, url: u.url, media_type: f.type.startsWith("video") ? "video" : "image", file_name: f.name })
                } catch (err) {
                  toast.error(translate(errorMessage(err)))
                } finally {
                  setUploading(false)
                }
              }}
            />
          </label>
        </div>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label="When" htmlFor="post-when">
            <Select id="post-when" value={send} onChange={(e) => setSend(e.target.value as SocialPostBody["send"])}>
              <option value="now">Right away</option>
              <option value="schedule">At a chosen time</option>
            </Select>
          </Field>
          {send === "schedule" && (
            <Field label="Day and time" htmlFor="post-at" hint="In the time of this device.">
              <Input id="post-at" type="datetime-local" value={at} onChange={(e) => setAt(e.target.value)} />
            </Field>
          )}
        </div>
        <div className="flex flex-wrap items-center gap-2 border-t border-border pt-4">
          <p className="min-w-0 flex-1 text-sm text-muted" role="status">
            {problem && t(problem)}
          </p>
          <Button variant="outline" loading={save.isPending && save.variables === "draft"} disabled={save.isPending || uploading || (!text.trim() && !media)} onClick={() => save.mutate("draft")}>
            Save as draft
          </Button>
          <Button loading={save.isPending && save.variables !== "draft"} disabled={!!problem || save.isPending || uploading} onClick={() => save.mutate(send)}>
            {send === "now" ? "Publish" : "Schedule"}
          </Button>
        </div>
      </div>
    </Dialog>
  )
}

export function SocialPostsView() {
  const t = useT()
  const isAdmin = useCanSpend() // the Facebook sign-in is for owners and administrators
  const [status, setStatus] = useState("")
  const [channel, setChannel] = useState("")
  const [editing, setEditing] = useState<SocialPost | "new" | null>(null)
  const list = useList<SocialPost>(["social-posts", "list"], (p) => socialPostsApi.list(p), {
    filters: { status: status || undefined, channel: channel || undefined },
    pollWhile: (rows) => rows.some((r) => r.status === "publishing"),
  })
  const search = useDebounce(list.search, 300)
  const counts = useQuery({ queryKey: ["social-posts", "counts", search, channel], queryFn: () => socialPostsApi.counts({ search: search || undefined, channel: channel || undefined }) })
  const remove = useMutate((id: string) => socialPostsApi.remove(id), { success: "Removed from this list", invalidate: [["social-posts"]] })
  // A copy is a new draft with the same text, picture and places; nothing is published.
  const duplicate = useMutate(
    (p: SocialPost) => socialPostsApi.create({ text: p.text, media_id: p.media?.id ?? null, send: "draft", targets: p.targets.map(({ type, page_id, name }) => ({ type, page_id, name })) }),
    { success: "Copy saved as a draft", invalidate: [["social-posts"]] },
  )
  return (
    <>
      <PageHeader
        title="Social posts"
        description="Write once and publish on your Facebook Pages and Instagram accounts, now or later."
        actions={
          <Button onClick={() => setEditing("new")}>
            <Plus /> New post
          </Button>
        }
      />
      <CampaignsNav />
      <div className="mt-6" />
      {isAdmin && <MetaAccountCard why="Needed once to post on your Pages and Instagram accounts." />}
      <Tabs
        className="mb-4"
        value={status}
        onChange={setStatus}
        items={["", ...STATUSES].map((s) => ({ value: s, label: s ? statusLabel(s) : "All", count: counts.data?.[(s || "all") as keyof typeof counts.data] }))}
      />
      <DataTable<SocialPost>
        rows={list.items}
        rowKey={(p) => p.id}
        loading={list.isLoading}
        fetching={list.isFetching && !list.items.some((r) => r.status === "publishing")}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search posts"
        toolbar={
          <Select aria-label="Channel" className="h-9 w-40" value={channel} onChange={(e) => setChannel(e.target.value)}>
            <option value="">All channels</option>
            <option value="facebook">Facebook</option>
            <option value="instagram">Instagram</option>
          </Select>
        }
        empty={{ title: status || channel ? "No posts match" : "No posts yet", description: status || channel ? undefined : "Your drafts, scheduled and published posts are kept here." }}
        columns={[
          {
            key: "text",
            header: "Post",
            cell: (p) => (
              <div className="flex min-w-0 items-center gap-3">
                {p.media?.media_type === "image" && (
                  // eslint-disable-next-line @next/next/no-img-element
                  <img src={p.media.url} alt="" className="size-10 shrink-0 rounded-lg object-cover" />
                )}
                <p className="line-clamp-2 min-w-0 max-w-md break-words">{p.text ?? <span className="text-muted">{t(p.media?.media_type === "video" ? "Video without text" : "Picture without text")}</span>}</p>
              </div>
            ),
          },
          {
            key: "targets",
            header: "Where",
            hideOnMobile: true,
            cell: (p) => (
              <ul className="space-y-1">
                {p.targets.map((x) => (
                  <li key={key(x)} className="text-sm">
                    <span className="flex items-center gap-1.5">
                      <PlaceIcon type={x.type} /> <span className="truncate">{x.name}</span>
                      {x.url && (
                        <a href={x.url} target="_blank" rel="noreferrer" aria-label={t("Open the post on {name}", { name: x.name })} className="text-primary">
                          <ExternalLink className="size-3.5" />
                        </a>
                      )}
                    </span>
                    {x.error && <span className="block max-w-xs text-xs text-danger">{t(x.error)}</span>}
                  </li>
                ))}
                {p.targets.length === 0 && <span className="text-muted">—</span>}
              </ul>
            ),
          },
          { key: "status", header: "Status", cell: (p) => <StatusBadge status={p.status === "partly" ? "partly published" : p.status} /> },
          {
            key: "when",
            header: "When",
            hideOnMobile: true,
            cell: (p) => <span className="text-muted">{formatDate(p.published_at ?? p.scheduled_at ?? p.created_at, true)}</span>,
          },
          {
            key: "actions",
            header: <span className="sr-only">Actions</span>,
            className: "text-right",
            cell: (p) =>
              p.status === "publishing" ? null : (
                <Menu
                  portal
                  trigger={(m) => (
                    <Button variant="ghost" size="icon-sm" aria-label="Actions" {...m}>
                      <MoreHorizontal />
                    </Button>
                  )}
                  items={[
                    ...(["draft", "scheduled", "failed"].includes(p.status) ? [{ label: "Edit", icon: <Pencil />, onSelect: () => setEditing(p) }] : []),
                    { label: "Duplicate", icon: <Copy />, disabled: duplicate.isPending, onSelect: () => duplicate.mutate(p) },
                    {
                      label: "Remove",
                      icon: <Trash2 />,
                      danger: true,
                      onSelect: async () => {
                        const out = p.targets.some((x) => x.status === "published")
                        if (await confirm({ title: "Remove this post?", description: out ? "It disappears from this list only. Delete it on Facebook or Instagram yourself if it should go there too." : "It won't be published.", danger: true, confirmLabel: "Remove" })) remove.mutate(p.id)
                      },
                    },
                  ]}
                />
              ),
          },
        ]}
      />
      {editing && <PostDialog post={editing === "new" ? null : editing} onClose={() => setEditing(null)} />}
    </>
  )
}
