import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type {
  Appointment, AppointmentStatus, BookingBody, BookingPage, CalendarCheck, Deal, DealBody, DealStatus, Pipeline, PipelineBoard, PipelineStage,
  PipelineStats, SchedulingLink, StaffMember,
} from "@/types/crm"

export type StageBody = Partial<Pick<PipelineStage, "name" | "color" | "probability" | "rotting_days">>

/** Filters shared by the board and the deals table. `owner_id: "none"` = unassigned. */
export interface DealFilters {
  search?: string
  status?: string
  priority?: string
  owner_id?: string
}

export const pipelinesApi = {
  list: () => http.get<Pipeline[]>("/pipelines"),
  create: (body: { name: string }) => http.post<Pipeline>("/pipelines", body),
  update: (id: string, body: { name?: string; is_default?: true }) => http.patch<Pipeline>(`/pipelines/${id}`, body),
  remove: (id: string) => http.delete(`/pipelines/${id}`),
  board: (id: string, filters: DealFilters) => http.get<PipelineBoard>(`/pipelines/${id}/board`, { ...filters }),
  stats: (id: string) => http.get<PipelineStats>(`/pipelines/${id}/stats`),
  addStage: (id: string, body: StageBody & { name: string }) => http.post<PipelineStage>(`/pipelines/${id}/stages`, body),
  orderStages: (id: string, stage_ids: string[]) => http.put(`/pipelines/${id}/stages/order`, { stage_ids }),
  updateStage: (id: string, body: StageBody) => http.patch<PipelineStage>(`/pipeline-stages/${id}`, body),
  /** `move_to` is required while the stage still has deals. */
  removeStage: (id: string, move_to?: string) => http.delete(`/pipeline-stages/${id}`, move_to ? { move_to } : undefined),
}

export const dealsApi = {
  ...crud<Deal, DealBody, Partial<DealBody>>("/deals"),
  list: (params?: ListParams & DealFilters & { pipeline_id?: string; contact_id?: string }) => http.list<Deal>("/deals", params),
  move: (id: string, stage_id: string, index?: number) => http.patch<Deal>(`/deals/${id}/move`, { stage_id, index }),
  setStatus: (id: string, status: DealStatus) => http.patch<Deal>(`/deals/${id}/status`, { status }),
}

export const staffApi = {
  ...crud<StaffMember>("/staff"),
  /** Can the workspace's Google account see and change this calendar? Without calendar_id, the saved one is checked. */
  verifyCalendar: (id: string, calendarId?: string) => http.post<CalendarCheck>(`/staff/${id}/google-calendar/verify`, { calendar_id: calendarId || null }),
}

export type SchedulingLinkBody = Partial<Omit<SchedulingLink, "staff">> & { staff_ids?: string[] }
export const schedulingLinksApi = crud<SchedulingLink, SchedulingLinkBody, SchedulingLinkBody>("/scheduling-links")

export const appointmentsApi = {
  list: (params?: ListParams & { from?: string; to?: string; status?: string; staff_member_id?: string; contact_id?: string }) =>
    http.list<Appointment>("/appointments", params),
  create: (body: { contact_id: string; staff_member_id?: string | null; scheduling_link_id?: string | null; starts_at: string; notes?: string | null }) =>
    http.post<Appointment>("/appointments", body),
  update: (id: string, body: { starts_at?: string; staff_member_id?: string | null; status?: AppointmentStatus; notes?: string | null }) =>
    http.patch<Appointment>(`/appointments/${id}`, body),
}

/** Public booking page; no sign-in. */
export const bookingApi = {
  get: (slug: string) => http.get<BookingPage>(`/booking/${encodeURIComponent(slug)}`),
  slots: (slug: string, params: { from: string; to: string; timezone: string }) =>
    http.get<{ timezone: string; days: Record<string, string[]> }>(`/booking/${encodeURIComponent(slug)}/slots`, params),
  book: (slug: string, body: BookingBody) =>
    http.post<{ starts_at: string; ends_at: string; service_name: string; staff_name: string | null }>(`/booking/${encodeURIComponent(slug)}`, body),
}
