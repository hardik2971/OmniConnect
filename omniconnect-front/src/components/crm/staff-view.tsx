"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { CalendarCheck2, Copy, Plus } from "lucide-react"
import { staffApi } from "@/api/crm.api"
import { usersApi } from "@/api/settings.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { CalendarNav } from "@/components/crm/calendar-view"
import { TintDot, TintPicker } from "@/components/crm/crm-shared"
import { useConnectedAccount } from "@/hooks/use-connected-account"
import { useMutate } from "@/hooks/use-mutate"
import { useWorkspaceZone } from "@/hooks/use-workspace-zone"
import { ApiError, errorMessage } from "@/lib/http"
import { useT } from "@/lib/i18n"
import { canAccess } from "@/lib/rbac"
import { timezoneOptions } from "@/lib/timezones"
import { cn, humanize } from "@/lib/utils"
import { useRoles } from "@/store/auth-store"
import type { CalendarCheck, StaffMember, Tint } from "@/types/crm"
import type { BusinessHoursDay } from "@/types/models"

/** Their own Google calendar: saved with the form, checked on demand against the workspace's Google connection. */
function StaffCalendar({ staff, value, onChange, error }: { staff: StaffMember | null; value: string; onChange: (v: string) => void; error?: string }) {
  const t = useT()
  const google = useConnectedAccount("google_calendar").account
  const [check, setCheck] = useState<CalendarCheck | null>(null)
  const verify = useMutate((id: string) => staffApi.verifyCalendar(staff!.id, id), { onSuccess: (r) => setCheck(r), invalidate: [["staff"]] })
  const saved = staff && value.trim() === (staff.google_calendar_id ?? "")
  const role = check && check.calendar_id === value.trim() ? check.access_role : saved ? staff?.google_calendar_access : null
  const account = google?.name ?? t("the connected Google account")
  return (
    <Field
      label="Google calendar"
      htmlFor="st-gcal"
      error={error}
      className="sm:col-span-2"
      hint={
        google?.connected
          ? t("Share the calendar with {account} with permission to make changes to events. Appointments go into it and busy times there block bookings. Left empty, the workspace calendar is used.", { account })
          : t("Connect Google Calendar on the Integrations page first. Until then this calendar is not used.")
      }
    >
      <div className="flex flex-wrap gap-2">
        <Input id="st-gcal" className="min-w-0 flex-1" value={value} maxLength={255} placeholder={t("primary or name@company.com")} onChange={(e) => onChange(e.target.value)} />
        {staff && (
          <Button variant="outline" disabled={!value.trim() || !google?.connected} loading={verify.isPending} onClick={() => verify.mutate(value.trim())}>
            <CalendarCheck2 /> Verify access
          </Button>
        )}
      </div>
      {role && (
        <p role="status" className={cn("mt-1.5 text-xs", role === "owner" || role === "writer" ? "text-success" : role === "none" ? "text-danger" : "text-warning")}>
          {role === "owner" || role === "writer"
            ? check?.name
              ? t("Access confirmed for “{name}”.", { name: check.name })
              : t("Access confirmed.")
            : role === "none"
              ? t("{account} can't see this calendar. Share it, then check again.", { account })
              : t("{account} can see this calendar but not change it. Share it with permission to make changes to events.", { account })}
        </p>
      )}
    </Field>
  )
}

const DAYS: BusinessHoursDay["day"][] = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"]
const defaultHours = (): BusinessHoursDay[] => DAYS.map((day) => ({ day, enabled: day !== "saturday" && day !== "sunday", start: "09:00", end: "18:00" }))

function StaffDialog({ staff, onClose }: { staff: StaffMember | null; onClose: () => void }) {
  const workspaceZone = useWorkspaceZone()
  const t = useT()
  const [name, setName] = useState(staff?.name ?? "")
  const [designation, setDesignation] = useState(staff?.designation ?? "")
  const [userId, setUserId] = useState(staff?.user_id ?? "")
  const [email, setEmail] = useState(staff?.email ?? "")
  const [phone, setPhone] = useState(staff?.phone ?? "")
  const [color, setColor] = useState<Tint>(staff?.color ?? "green")
  const [active, setActive] = useState(staff?.is_active ?? true)
  const [zone, setZone] = useState(staff?.timezone ?? "")
  const [hours, setHours] = useState<BusinessHoursDay[]>(staff?.working_hours?.length ? staff.working_hours : defaultHours())
  const [calendarId, setCalendarId] = useState(staff?.google_calendar_id ?? "")
  const [errors, setErrors] = useState<Record<string, string>>({})
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names })
  const setDay = (i: number, patch: Partial<BusinessHoursDay>) => setHours((h) => h.map((d, j) => (j === i ? { ...d, ...patch } : d)))

  const save = useMutate(
    (body: Partial<StaffMember>) => (staff ? staffApi.update(staff.id, body) : staffApi.create(body)),
    { success: staff ? "Staff member saved" : "Staff member added", invalidate: [["staff"], ["scheduling-links"], ["appointments"]], onSuccess: onClose, silent: true },
  )
  const submit = () => {
    if (!name.trim()) return setErrors({ name: "Name is required" })
    const bad = hours.find((d) => d.enabled && d.start === d.end)
    if (bad) return setErrors({ hours: t("{day} starts and ends at the same time.", { day: t(humanize(bad.day)) }) })
    setErrors({})
    save.mutate(
      {
        name: name.trim(), designation: designation.trim() || null, user_id: userId || null, email: email.trim() || null, phone: phone.trim() || null,
        color, is_active: active, timezone: zone || null, working_hours: hours, google_calendar_id: calendarId.trim() || null,
      },
      {
        onError: (e) =>
          setErrors(e instanceof ApiError && e.errors ? Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k.startsWith("working_hours") ? "hours" : k, v[0]])) : { form: errorMessage(e) }),
      },
    )
  }

  return (
    <Dialog
      open
      onClose={onClose}
      title={staff ? t("Edit {name}", { name: staff.name }) : "Add a staff member"}
      description="Customers can be booked with this person during their working hours."
      size="lg"
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button onClick={submit} loading={save.isPending}>
            {staff ? "Save" : "Add"}
          </Button>
        </>
      }
    >
      <form
        className="grid grid-cols-1 gap-4 sm:grid-cols-2"
        onSubmit={(e) => {
          e.preventDefault()
          submit()
        }}
      >
        {errors.form && (
          <p role="alert" className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger sm:col-span-2">
            {t(errors.form)}
          </p>
        )}
        <Field label="Name" required htmlFor="st-name" error={errors.name}>
          <Input id="st-name" value={name} maxLength={255} onChange={(e) => setName(e.target.value)} />
        </Field>
        <Field label="Job title" htmlFor="st-title" error={errors.designation}>
          <Input id="st-title" value={designation} maxLength={120} onChange={(e) => setDesignation(e.target.value)} placeholder="Consultant" />
        </Field>
        <Field label="Workspace member" htmlFor="st-user" error={errors.user_id} hint="They're notified about their new appointments." className="sm:col-span-2">
          <Select id="st-user" value={userId} onChange={(e) => setUserId(e.target.value)}>
            <option value="">Not a member</option>
            {userId && !users.data?.some((u) => u.id === userId) && <option value={userId}>{staff?.user_name ?? "Former member"}</option>}
            {users.data?.map((u) => (
              <option key={u.id} value={u.id}>
                {u.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Email" htmlFor="st-email" error={errors.email}>
          <Input id="st-email" type="email" value={email} onChange={(e) => setEmail(e.target.value)} />
        </Field>
        <Field label="Phone" htmlFor="st-phone" error={errors.phone}>
          <Input id="st-phone" type="tel" value={phone} maxLength={32} onChange={(e) => setPhone(e.target.value)} />
        </Field>
        <Field label="Calendar colour" error={errors.color}>
          <TintPicker value={color} onChange={setColor} />
        </Field>
        <Field label="Takes appointments">
          <div className="flex h-10 items-center">
            <Switch label={t("Takes appointments")} checked={active} onCheckedChange={setActive} />
          </div>
        </Field>
        <Field label="Timezone" htmlFor="st-zone" error={errors.timezone} className="sm:col-span-2">
          <Select id="st-zone" value={zone} onChange={(e) => setZone(e.target.value)}>
            <option value="">{t("Same as the workspace ({zone})", { zone: workspaceZone.replace(/_/g, " ") })}</option>
            {timezoneOptions(zone).map((t) => (
              <option key={t.value} value={t.value}>
                {t.label}
              </option>
            ))}
          </Select>
        </Field>
        <StaffCalendar staff={staff} value={calendarId} onChange={setCalendarId} error={errors.google_calendar_id} />
        <Field label="Working hours" error={errors.hours} hint="An end time before the start time means the shift ends the next day." className="sm:col-span-2">
          <ul className="divide-y divide-border rounded-xl border border-border">
            {hours.map((d, i) => (
              <li key={d.day} className="flex flex-wrap items-center gap-2.5 px-3 py-2">
                <Switch label={t("Works on {day}", { day: t(humanize(d.day)) })} checked={d.enabled} onCheckedChange={(v) => setDay(i, { enabled: v })} />
                <span className="w-24 text-sm">{t(humanize(d.day))}</span>
                {d.enabled ? (
                  <span className="flex items-center gap-2">
                    <Input type="time" value={d.start} onChange={(e) => setDay(i, { start: e.target.value })} className="h-9 w-[132px]" aria-label={t("{day} from", { day: t(humanize(d.day)) })} />
                    <span className="text-sm text-muted">{t("to")}</span>
                    <Input type="time" value={d.end} onChange={(e) => setDay(i, { end: e.target.value })} className="h-9 w-[132px]" aria-label={t("{day} until", { day: t(humanize(d.day)) })} />
                  </span>
                ) : (
                  <span className="text-sm text-muted">{t("Day off")}</span>
                )}
                {i === 0 && d.enabled && (
                  <Button variant="ghost" size="sm" className="ml-auto" onClick={() => setHours((h) => h.map((x, j) => (j < 5 ? { ...x, enabled: true, start: d.start, end: d.end } : x)))}>
                    <Copy /> Copy to weekdays
                  </Button>
                )}
              </li>
            ))}
          </ul>
        </Field>
        <button type="submit" hidden />
      </form>
    </Dialog>
  )
}

export function StaffView() {
  const canWrite = canAccess(useRoles(), "settings")
  const t = useT()
  const [status, setStatus] = useState("")
  const [editing, setEditing] = useState<{ staff: StaffMember | null } | null>(null)
  const add = (
    <Button size="sm" onClick={() => setEditing({ staff: null })}>
      <Plus /> Add staff
    </Button>
  )
  return (
    <>
      <PageHeader title="Staff" description="The people customers can book, and when they work.">
        <CalendarNav />
      </PageHeader>
      <CrudSection<StaffMember>
        queryKey={["staff"]}
        api={{ list: staffApi.list, remove: staffApi.remove }}
        entity="Staff member"
        canWrite={canWrite}
        filters={{ status: status || undefined }}
        onRowClick={canWrite ? (staff) => setEditing({ staff }) : undefined}
        rowActions={(staff) => [{ label: "Edit", onSelect: () => setEditing({ staff }) }]}
        toolbar={
          <>
            <Select aria-label={t("Status")} value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-40">
              <option value="">Everyone</option>
              <option value="active">Taking bookings</option>
              <option value="inactive">Not taking bookings</option>
            </Select>
            {canWrite && add}
          </>
        }
        empty={{ title: "No staff yet", description: canWrite ? "Add the people customers can book." : "An administrator can add the people customers can book." }}
        columns={[
          {
            key: "name",
            header: "Name",
            sortable: true,
            cell: (s) => (
              <span className="flex items-center gap-2.5">
                <TintDot color={s.color} />
                <span className="min-w-0">
                  <span className="block truncate font-medium">{s.name}</span>
                  {s.designation && <span className="block truncate text-xs text-muted">{s.designation}</span>}
                </span>
              </span>
            ),
          },
          { key: "member", header: "Workspace member", hideOnMobile: true, cell: (s) => s.user_name ?? <span className="text-muted">—</span> },
          { key: "days", header: "Works", hideOnMobile: true, cell: (s) => <span className="text-muted">{t(s.days_per_week === 1 ? "{n} day a week" : "{n} days a week", { n: s.days_per_week })}</span> },
          { key: "status", header: "Bookings", cell: (s) => <Badge tone={s.is_active ? "success" : "neutral"}>{s.is_active ? t("On") : t("Off")}</Badge> },
        ]}
      />
      {editing && <StaffDialog key={editing.staff?.id ?? "new"} staff={editing.staff} onClose={() => setEditing(null)} />}
    </>
  )
}
