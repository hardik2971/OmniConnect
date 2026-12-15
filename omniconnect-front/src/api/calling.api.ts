import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"
import type { Call, InitiateCallResult } from "@/types/models"

export interface CallPermissions {
  can_view_calls: boolean
  can_make_calls: boolean
  can_answer_calls: boolean
  can_manage_settings: boolean
  /** New inbound calls ring this member only when true. */
  available_to_take_calls?: boolean
  /** Play the ringtone for incoming calls. */
  call_sound?: boolean
  /** Calls are written out: this browser records both sides and sends the sound after the call. */
  transcribe_calls?: boolean
}

/** `from`/`to` are dates (YYYY-MM-DD) in the workspace's timezone, both included. */
export interface CallFilters {
  direction?: string
  status?: string
  from?: string
  to?: string
}

export const callingApi = {
  settings: () => http.get<Record<string, unknown>>("/calling/settings"),
  updateSettings: (body: Record<string, unknown>) => http.patch("/calling/settings", body),
  /** Role-based call permissions plus the caller's own call settings (from notification preferences). */
  permissions: () => http.get<CallPermissions>("/calling/permissions"),
  readiness: () => http.get<{ ready: boolean; checks?: { key: string; label: string; ok: boolean; hint?: string }[] }>("/calling/readiness"),
  calls: (params?: ListParams & CallFilters) => http.list<Call>("/calling/calls", params),
  /** The list as CSV, with the same filters. */
  export: (params?: CallFilters & { search?: string }) => http.blob("/calling/calls/export", { ...params }),
  call: (id: string) => http.get<Call>(`/calling/calls/${id}`),
  /** Business-initiated call. `sdp` is the browser's WebRTC offer (ICE candidates included). */
  initiate: (body: { contact_id?: string; phone?: string; sdp?: string }) => http.post<InitiateCallResult>("/calling/initiate", body),
  /** Picks up an inbound call with the browser's WebRTC answer. */
  answer: (id: string, body: { sdp: string }) => http.post<Call>(`/calling/calls/${id}/answer`, body),
  /** Hang up (answered), decline (ringing inbound) or cancel (ringing outbound). */
  end: (id: string) => http.post<Call>(`/calling/calls/${id}/end`),
  /** Both sides of a finished call, to be written out. */
  recording: (id: string, agent: Blob, customer: Blob) => {
    const form = new FormData()
    const ext = (b: Blob) => (b.type.includes("mp4") ? "mp4" : "webm")
    if (agent.size) form.append("agent", agent, `agent.${ext(agent)}`)
    if (customer.size) form.append("customer", customer, `customer.${ext(customer)}`)
    return http.upload<null>(`/calling/calls/${id}/recording`, form)
  },
  /** Local/testing only: fakes a ringing inbound call. */
  simulateIncoming: (body: { contact_id?: string; phone?: string }) => http.post<Call>("/calling/_simulate/incoming", body),
}
