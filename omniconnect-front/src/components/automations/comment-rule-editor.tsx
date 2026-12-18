"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { Check, ImageOff, Info, Plus, Sparkles, X } from "lucide-react"
import { aiChatbotsApi } from "@/api/ai-chatbots.api"
import { botApi } from "@/api/automations.api"
import { commentAutomationsApi, type CommentChannelState, type CommentOverview, type CommentPost, type CommentRule, type CommentRuleBody } from "@/api/comment-automations.api"
import { Button, buttonClass } from "@/components/ui/button"
import { Card } from "@/components/ui/card"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Skeleton, SkeletonRows } from "@/components/ui/skeleton"
import { Switch } from "@/components/ui/switch"
import { PlatformIcon } from "@/components/automations/comment-dm-view"
import { ChipInput } from "@/components/shared/chip-input"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError, errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { canAccess } from "@/lib/rbac"
import { useRoles } from "@/store/auth-store"
import { cn } from "@/lib/utils"

const EMPTY: CommentRuleBody = {
  name: "",
  channel: "both",
  channel_connection_id: null,
  post_scope: "all",
  posts: [],
  trigger_type: "keywords",
  keywords: [],
  match_type: "contains",
  intent: null,
  like_comment: false,
  public_reply: true,
  public_replies: [""],
  send_dm: true,
  dm_text: "",
  follow_up: "none",
  bot_flow_id: null,
  ai_chatbot_id: null,
  once_per_post: true,
  cooldown_minutes: 0,
  is_active: true,
}

function Choice({ on, title, description, onClick, disabled, icon }: { on: boolean; title: string; description: string; onClick: () => void; disabled?: boolean; icon?: React.ReactNode }) {
  const t = useT()
  return (
    <button
      type="button"
      aria-pressed={on}
      disabled={disabled}
      onClick={onClick}
      className={cn(
        "flex min-h-16 flex-1 flex-col items-start gap-0.5 rounded-xl border px-4 py-3 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-50",
        on ? "border-primary bg-primary-soft" : "border-border hover:bg-surface-2",
      )}
    >
      <span className="flex items-center gap-2 text-sm font-medium">
        {icon}
        {t(title)}
        {on && <Check className="size-4 text-primary" />}
      </span>
      <span className="text-xs text-muted">{t(description)}</span>
    </button>
  )
}

function Section({ title, description, children }: { title: string; description: string; children: React.ReactNode }) {
  const t = useT()
  return (
    <Card className="grid grid-cols-1 gap-6 p-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
      <div>
        <h2 className="font-display text-base font-semibold">{t(title)}</h2>
        <p className="mt-1 text-sm text-muted">{t(description)}</p>
      </div>
      <div className="min-w-0 space-y-4">{children}</div>
    </Card>
  )
}

/** Adds a post, reel or boosted-ad post by its ID; the API checks that it belongs to the account first. */
function PostIdInput({ connectionId, value, onChange }: { connectionId: string; value: CommentPost[]; onChange: (v: CommentPost[]) => void }) {
  const [id, setId] = useState("")
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const add = async () => {
    const postId = id.trim()
    if (!postId) return
    setBusy(true)
    setError(null)
    try {
      const p = await commentAutomationsApi.lookupPost(connectionId, postId)
      if (!value.some((x) => x.id === p.id)) onChange([...value, { id: p.id, caption: p.caption ?? null, thumbnail_url: p.thumbnail_url ?? null, permalink: p.permalink ?? null }])
      setId("")
    } catch (e) {
      setError(e instanceof ApiError ? (e.errors?.post_id?.[0] ?? e.message) : errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Field label="Add a post by its ID" htmlFor="cr-post-id" hint="For an older post, a reel, or the post behind a boosted ad. We check that it belongs to this account." error={error ?? undefined}>
      <div className="flex gap-2">
        <Input
          id="cr-post-id"
          value={id}
          maxLength={120}
          onChange={(e) => setId(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === "Enter") {
              e.preventDefault()
              void add()
            }
          }}
          placeholder="Post, reel or ad post ID"
        />
        <Button variant="outline" loading={busy} disabled={!id.trim()} onClick={() => void add()}>
          <Plus /> <T>Add</T>
        </Button>
      </div>
    </Field>
  )
}

function PostPicker({ connectionId, value, onChange }: { connectionId: string; value: CommentPost[]; onChange: (v: CommentPost[]) => void }) {
  const t = useT()
  const posts = useQuery({ queryKey: ["comment-automations", "posts", connectionId], queryFn: () => commentAutomationsApi.posts(connectionId), retry: false })
  const latest = posts.data ?? []
  // Chosen posts that aren't among the latest (typed by hand, or older) come first so they can be removed.
  const list = [...value.filter((p) => !latest.some((x) => x.id === p.id)), ...latest]
  const chosen = new Set(value.map((p) => p.id))
  return (
    <div className="space-y-3">
      <PostIdInput connectionId={connectionId} value={value} onChange={onChange} />
      {posts.isLoading && <SkeletonRows rows={2} />}
      {posts.error && <p role="alert" className="text-sm text-danger">{t(errorMessage(posts.error))}</p>}
      {!posts.isLoading && !posts.error && !list.length && <p className="text-sm text-muted">{t("No posts were found on this account.")}</p>}
      {list.length > 0 && <PostGrid list={list} chosen={chosen} value={value} onChange={onChange} />}
    </div>
  )
}

function PostGrid({ list, chosen, value, onChange }: { list: CommentPost[]; chosen: Set<string>; value: CommentPost[]; onChange: (v: CommentPost[]) => void }) {
  const t = useT()
  return (
    <ul className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-4">
      {list.map((p) => {
        const on = chosen.has(p.id)
        return (
          <li key={p.id}>
            <button
              type="button"
              aria-pressed={on}
              onClick={() => onChange(on ? value.filter((x) => x.id !== p.id) : [...value, { id: p.id, caption: p.caption ?? null, thumbnail_url: p.thumbnail_url ?? null, permalink: p.permalink ?? null }])}
              className={cn("relative block w-full overflow-hidden rounded-xl border text-left", on ? "border-primary ring-2 ring-primary" : "border-border hover:bg-surface-2")}
            >
              {p.thumbnail_url ? (
                // eslint-disable-next-line @next/next/no-img-element
                <img src={p.thumbnail_url} alt="" className="aspect-square w-full object-cover" />
              ) : (
                <span className="flex aspect-square w-full items-center justify-center bg-surface-2 text-muted">
                  <ImageOff className="size-5" />
                </span>
              )}
              <span className="line-clamp-2 block p-2 text-xs">{p.caption || <span className="text-muted">{t("No caption")}</span>}</span>
              {on && (
                <span className="absolute right-2 top-2 rounded-full bg-primary p-1 text-primary-fg">
                  <Check className="size-3.5" />
                </span>
              )}
            </button>
          </li>
        )
      })}
    </ul>
  )
}

function Form({ rule, overview }: { rule: CommentRule | null; overview: CommentOverview }) {
  const t = useT()
  const isAdmin = canAccess(useRoles(), "settings") // only administrators connect channels
  const router = useRouter()
  const [f, setF] = useState<CommentRuleBody>(() => (rule ? { ...EMPTY, ...rule, public_replies: rule.public_replies.length ? rule.public_replies : [""] } : EMPTY))
  const set = (patch: Partial<CommentRuleBody>) => setF((x) => ({ ...x, ...patch }))
  const flows = useQuery({ queryKey: ["bot", "flows", "all"], queryFn: () => botApi.list({ per_page: 100 }), enabled: f.follow_up === "flow" })
  const agents = useQuery({ queryKey: ["ai-chatbots", "names"], queryFn: aiChatbotsApi.names, enabled: f.follow_up === "ai_agent" })
  const accounts = overview.channels.filter((c) => f.channel === "both" || c.platform === f.channel)
  const account: CommentChannelState | undefined = overview.channels.find((c) => c.id === f.channel_connection_id)
  const save = useMutate(
    () => {
      const body = { ...f, public_replies: f.public_replies.filter((x) => x.trim()) }
      return rule ? commentAutomationsApi.update(rule.id, body) : commentAutomationsApi.create(body)
    },
    { success: rule ? "Rule saved" : "Rule created", invalidate: [["comment-automations"]], onSuccess: () => router.push("/automations/comments") },
  )
  const errors = save.error instanceof ApiError ? save.error.errors ?? {} : {}
  const err = (k: string) => errors[k]?.[0] ?? Object.entries(errors).find(([key]) => key.startsWith(`${k}.`))?.[1]?.[0]

  return (
    <>
      <PageHeader
        title={rule ? "Edit comment rule" : "New comment rule"}
        back="/automations/comments"
        actions={
          <div className="flex gap-2">
            <Link href="/automations/comments" className={buttonClass("outline")}>
              <T>Cancel</T>
            </Link>
            <Button loading={save.isPending} onClick={() => save.mutate(undefined)}>
              {rule ? "Save" : "Create rule"}
            </Button>
          </div>
        }
      />
      {!overview.channels.length && (
        <Card className="mb-6 flex flex-col gap-3 border-warning p-4 sm:flex-row sm:items-center">
          <p className="min-w-0 flex-1 text-sm">
            <T>No Facebook Page or Instagram account is connected yet. You can save the rule now; it answers comments once a channel is connected.</T>
          </p>
          {isAdmin ? (
            <Link href="/settings/channels" className={buttonClass("outline")}>
              <T>Connect a channel</T>
            </Link>
          ) : (
            <p className="text-xs text-muted">
              <T>Ask an administrator to connect one.</T>
            </p>
          )}
        </Card>
      )}
      <div className="space-y-6">
        <Section title="Where" description="Name the rule and choose which accounts and posts it watches.">
          <Field label="Rule name" htmlFor="cr-name" error={err("name")} required>
            <Input id="cr-name" maxLength={150} value={f.name} onChange={(e) => set({ name: e.target.value })} placeholder="Price questions on the launch reel" />
          </Field>
          <div>
            <p className="mb-2 text-[13px] font-medium">{t("Channel")}</p>
            <div className="flex flex-col gap-2 sm:flex-row">
              {(["both", "facebook", "instagram"] as const).map((c) => (
                <Choice
                  key={c}
                  on={f.channel === c}
                  icon={<PlatformIcon platform={c} />}
                  title={c === "both" ? "Facebook and Instagram" : c === "facebook" ? "Facebook" : "Instagram"}
                  description={c === "both" ? "Every connected Page and account" : c === "facebook" ? "Comments on Page posts" : "Comments on posts and reels"}
                  onClick={() => set({ channel: c, channel_connection_id: null, post_scope: c === "both" ? "all" : f.post_scope, posts: [] })}
                />
              ))}
            </div>
          </div>
          {f.channel !== "both" && (
            <Field label="Account" htmlFor="cr-account" error={err("channel_connection_id")}>
              <Select id="cr-account" value={f.channel_connection_id ?? ""} onChange={(e) => set({ channel_connection_id: e.target.value || null, posts: [], post_scope: e.target.value ? f.post_scope : "all" })}>
                <option value="">{t("Every connected account")}</option>
                {accounts.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.name}
                    {c.username ? ` (@${c.username})` : ""}
                  </option>
                ))}
              </Select>
            </Field>
          )}
          {account && account.state !== "ready" && (
            <p className="flex items-start gap-2 rounded-lg bg-warning-soft p-3 text-sm">
              <Info className="mt-0.5 size-4 shrink-0" />
              {t("This account is not answering comments yet. Turn comments on for it on the Comment to DM page.")}
            </p>
          )}
          <div>
            <p className="mb-2 text-[13px] font-medium">{t("Posts")}</p>
            <div className="flex flex-col gap-2 sm:flex-row">
              <Choice on={f.post_scope === "all"} title="All posts" description="Every post, reel and video, old and new" onClick={() => set({ post_scope: "all", posts: [] })} />
              <Choice
                on={f.post_scope === "selected"}
                title="Chosen posts"
                description={f.channel_connection_id ? "Only the posts you pick below" : "Pick one account above first"}
                disabled={!f.channel_connection_id}
                onClick={() => set({ post_scope: "selected" })}
              />
            </div>
            {err("posts") && <p className="mt-1 text-xs text-danger">{t(err("posts")!)}</p>}
          </div>
          {f.post_scope === "selected" && f.channel_connection_id && <PostPicker connectionId={f.channel_connection_id} value={f.posts} onChange={(posts) => set({ posts })} />}
        </Section>

        <Section title="When" description="Answer every comment, only comments with certain words, or let AI judge what the comment is about.">
          <div className="flex flex-col gap-2 sm:flex-row">
            <Choice on={f.trigger_type === "keywords"} title="Keywords" description="Comments with certain words" onClick={() => set({ trigger_type: "keywords" })} />
            <Choice on={f.trigger_type === "any"} title="Any comment" description="Every new comment" onClick={() => set({ trigger_type: "any" })} />
            <Choice
              on={f.trigger_type === "ai_intent"}
              icon={<Sparkles className="size-4 text-accent" />}
              title="AI intent"
              description={overview.ai_available ? "Described in your own words" : "AI is not set up for this workspace"}
              disabled={!overview.ai_available && f.trigger_type !== "ai_intent"}
              onClick={() => set({ trigger_type: "ai_intent" })}
            />
          </div>
          {f.trigger_type === "keywords" && (
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-[12rem_minmax(0,1fr)]">
              <Field label="Match" htmlFor="cr-match">
                <Select id="cr-match" value={f.match_type} onChange={(e) => set({ match_type: e.target.value as CommentRuleBody["match_type"] })}>
                  <option value="contains">{t("Comment contains a word")}</option>
                  <option value="exact">{t("Comment is exactly a word")}</option>
                </Select>
              </Field>
              <Field label="Keywords" error={err("keywords")} hint="Upper and lower case don't matter.">
                <ChipInput value={f.keywords} onChange={(keywords) => set({ keywords })} placeholder={t("Type a word and press Enter")} />
              </Field>
            </div>
          )}
          {f.trigger_type === "ai_intent" && (
            <Field label="Answer comments that…" htmlFor="cr-intent" error={err("intent")} hint="For example: ask about the price, or want to buy.">
              <Textarea id="cr-intent" maxLength={500} value={f.intent ?? ""} onChange={(e) => set({ intent: e.target.value })} />
            </Field>
          )}
          {f.trigger_type === "ai_intent" && (
            <Field label="Backup keywords (optional)" hint="Each AI check uses one of your plan's AI replies. When they run out for the month, these words decide instead.">
              <ChipInput value={f.keywords} onChange={(keywords) => set({ keywords })} placeholder={t("Type a word and press Enter")} />
            </Field>
          )}
        </Section>

        <Section title="In public" description="A like and a short public answer show others you reply. Several answers are used in turn so Meta doesn't see the same text again and again.">
          <Switch
            checked={f.like_comment && f.channel !== "instagram"}
            disabled={f.channel === "instagram"}
            onCheckedChange={(v) => set({ like_comment: v })}
            label={f.channel === "instagram" ? t("Like the comment (Facebook only: Instagram doesn't allow it)") : t("Like the comment (Facebook only)")}
          />
          <Switch checked={f.public_reply} onCheckedChange={(v) => set({ public_reply: v })} label={t("Reply under the comment")} />
          {f.public_reply && (
            <div className="space-y-2">
              {f.public_replies.map((text, i) => (
                <div key={i} className="flex items-start gap-2">
                  <Textarea
                    aria-label={t("Public reply {n}", { n: i + 1 })}
                    className="min-h-16"
                    maxLength={1000}
                    value={text}
                    onChange={(e) => set({ public_replies: f.public_replies.map((x, j) => (j === i ? e.target.value : x)) })}
                    placeholder="Thanks! We sent you a message."
                  />
                  {f.public_replies.length > 1 && (
                    <Button variant="ghost" size="icon-sm" aria-label={t("Remove reply {n}", { n: i + 1 })} onClick={() => set({ public_replies: f.public_replies.filter((_, j) => j !== i) })}>
                      <X />
                    </Button>
                  )}
                </div>
              ))}
              {err("public_replies") && <p className="text-xs text-danger">{t(err("public_replies")!)}</p>}
              {f.public_replies.length < 10 && (
                <Button variant="outline" size="sm" onClick={() => set({ public_replies: [...f.public_replies, ""] })}>
                  <Plus /> {t("Add another reply")}
                </Button>
              )}
            </div>
          )}
        </Section>

        <Section title="In private" description="One private message goes to the person who commented. It appears in the inbox, and their answer opens the chat.">
          <Switch checked={f.send_dm} onCheckedChange={(v) => set({ send_dm: v, follow_up: v ? f.follow_up : "none" })} label={t("Send a private message")} />
          {f.send_dm && (
            <Field label="Message" htmlFor="cr-dm" error={err("dm_text")} hint="{name} is replaced by the person's name. Meta allows one message until they answer.">
              <Textarea id="cr-dm" className="min-h-24" maxLength={1000} value={f.dm_text ?? ""} onChange={(e) => set({ dm_text: e.target.value })} placeholder="Hi {name}, here is the link you asked for:" />
            </Field>
          )}
          {f.send_dm && (
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="When they answer" htmlFor="cr-follow" error={err("follow_up")}>
                <Select id="cr-follow" value={f.follow_up} onChange={(e) => set({ follow_up: e.target.value as CommentRuleBody["follow_up"] })}>
                  <option value="none">{t("Use the usual automations")}</option>
                  <option value="flow">{t("Start a chatbot flow")}</option>
                  <option value="ai_agent">{t("Hand over to an AI agent")}</option>
                </Select>
              </Field>
              {f.follow_up === "flow" && (
                <Field label="Chatbot flow" htmlFor="cr-flow" error={err("bot_flow_id")}>
                  <Select id="cr-flow" value={f.bot_flow_id ?? ""} onChange={(e) => set({ bot_flow_id: e.target.value || null })}>
                    <option value="">{t(flows.isLoading ? "Loading…" : "Choose a flow")}</option>
                    {flows.data?.items.filter((x) => x.trigger_type !== "phone_call").map((x) => (
                      <option key={x.id} value={x.id}>
                        {x.name}
                      </option>
                    ))}
                  </Select>
                </Field>
              )}
              {f.follow_up === "ai_agent" && (
                <Field label="AI agent" htmlFor="cr-agent" error={err("ai_chatbot_id")}>
                  <Select id="cr-agent" value={f.ai_chatbot_id ?? ""} onChange={(e) => set({ ai_chatbot_id: e.target.value || null })}>
                    <option value="">{t("The default AI agent")}</option>
                    {agents.data?.map((x) => (
                      <option key={x.id} value={x.id}>
                        {x.name}
                      </option>
                    ))}
                  </Select>
                </Field>
              )}
            </div>
          )}
          {err("send_dm") && <p className="text-xs text-danger">{t(err("send_dm")!)}</p>}
        </Section>

        <Section title="Limits" description="Keep a person who comments many times from getting the same answer again and again.">
          <Switch checked={f.once_per_post} onCheckedChange={(v) => set({ once_per_post: v })} label={t("Answer each person once per post")} />
          <Field label="Wait before answering the same person again (minutes)" htmlFor="cr-cooldown" error={err("cooldown_minutes")} hint="0 means no wait.">
            <Input id="cr-cooldown" type="number" min={0} max={10080} className="w-32" value={f.cooldown_minutes} onChange={(e) => set({ cooldown_minutes: Math.max(0, Number(e.target.value) || 0) })} />
          </Field>
          <Switch checked={f.is_active} onCheckedChange={(v) => set({ is_active: v })} label={t("Rule is switched on")} />
        </Section>
      </div>
    </>
  )
}

export function CommentRuleEditor() {
  const id = useSearchParams().get("id")
  const overview = useQuery({ queryKey: ["comment-automations", "overview"], queryFn: commentAutomationsApi.overview })
  const rule = useQuery({ queryKey: ["comment-automations", "rule", id], queryFn: () => commentAutomationsApi.get(id!), enabled: !!id })
  const error = overview.error ?? rule.error
  if (error) return <ErrorState error={error} onRetry={() => (overview.error ? overview.refetch() : rule.refetch())} />
  if (!overview.data || (id && !rule.data)) return <Skeleton className="h-96 rounded-[var(--radius-lg)]" />
  return <Form key={rule.data?.id ?? "new"} rule={rule.data ?? null} overview={overview.data} />
}
