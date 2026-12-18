import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"

export type CommentChannel = "facebook" | "instagram" | "both"
export type CommentTrigger = "any" | "keywords" | "ai_intent"
export type CommentFollowUp = "none" | "flow" | "ai_agent"

export interface CommentPost {
  id: string
  caption?: string | null
  thumbnail_url?: string | null
  permalink?: string | null
  created_at?: string | null
}

export interface CommentRuleBody {
  name: string
  channel: CommentChannel
  channel_connection_id: string | null
  post_scope: "all" | "selected"
  posts: CommentPost[]
  trigger_type: CommentTrigger
  keywords: string[]
  match_type: "contains" | "exact"
  intent: string | null
  like_comment: boolean
  public_reply: boolean
  public_replies: string[]
  send_dm: boolean
  dm_text: string | null
  follow_up: CommentFollowUp
  bot_flow_id: string | null
  ai_chatbot_id: string | null
  once_per_post: boolean
  cooldown_minutes: number
  is_active: boolean
}

export interface CommentRule extends CommentRuleBody {
  id: string
  connection: { id: string; name: string; platform: "facebook" | "instagram"; connected: boolean } | null
  stats: { hits: number; replies_sent: number; replies_failed: number; dms_sent: number; dms_failed: number; last_triggered_at: string | null }
  created_at: string
  updated_at: string
}

export interface CommentChannelState {
  id: string
  platform: "facebook" | "instagram"
  name: string
  username: string | null
  enabled: boolean
  /** ready, reconnect (sign in to Facebook again and allow the new permissions), not_linked (turn comments on), error */
  state: "ready" | "reconnect" | "not_linked" | "error"
  missing_permissions: string[] | null
  error: string | null
}

export interface CommentOverview {
  totals: { rules: number; active: number; comments: number; answered: number; dms_sent: number; replies_sent: number }
  channels: CommentChannelState[]
  facebook_connected: boolean
  ai_available: boolean
}

type ActionResult = { status: "sent" | "failed"; text?: string; error?: string }

export interface CommentActivity {
  id: string
  platform: "facebook" | "instagram"
  rule: { id: string; name: string } | null
  channel: { id: string; name: string } | null
  comment_id: string
  post_id: string | null
  author_name: string | null
  text: string | null
  status: "done" | "partial" | "failed" | "no_match" | "skipped"
  note: string | null
  actions: { like?: ActionResult; public_reply?: ActionResult; dm?: ActionResult }
  conversation_id: string | null
  follow_up_status: "pending" | "started" | "failed" | null
  created_at: string
}

export const commentAutomationsApi = {
  list: (params?: { search?: string; channel?: string; status?: string }) => http.get<CommentRule[]>("/comment-automations", params),
  overview: () => http.get<CommentOverview>("/comment-automations/overview"),
  get: (id: string) => http.get<CommentRule>(`/comment-automations/${id}`),
  create: (body: CommentRuleBody) => http.post<CommentRule>("/comment-automations", body),
  update: (id: string, body: Partial<CommentRuleBody>) => http.patch<CommentRule>(`/comment-automations/${id}`, body),
  remove: (id: string) => http.delete(`/comment-automations/${id}`),
  activity: (params?: ListParams & { rule_id?: string; status?: string }) => http.list<CommentActivity>("/comment-automations/activity", params),
  posts: (channelConnectionId: string) => http.get<CommentPost[]>("/comment-automations/posts", { channel_connection_id: channelConnectionId }),
  /** A post typed in by hand, checked to belong to the account (422 with errors.post_id when it does not). */
  lookupPost: (channelConnectionId: string, postId: string) =>
    http.get<CommentPost>("/comment-automations/posts/lookup", { channel_connection_id: channelConnectionId, post_id: postId }),
  link: (channelId: string) => http.post<CommentChannelState>(`/comment-automations/channels/${channelId}/link`),
}
