"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { appointmentsApi, schedulingLinksApi, staffApi } from "@/api/crm.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { ContactPicker } from "@/components/crm/crm-shared"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError, errorMessage } from "@/lib/http"
import { dateIn, timeIn, toUtc } from "@/lib/zoned"
import type { Appointment, AppointmentStatus } from "@/types/crm"
import { useT } from "@/lib/i18n"

export const APPOINTMENT_STATUS: Record<AppointmentStatus, { label: string; tone: "primary" | "success" | "danger" | "warning" }> = {
  scheduled: { label: "Scheduled", tone: "primary" },
  completed: { label: "Completed", tone: "success" },
  cancelled: { label: "Cancelled", tone: "danger" },
  no_show: { label: "No-show", tone: "warning" },
}

/** Book or change an appointment. Times are in the workspace timezone (`zone`). */
export function AppointmentDialog({
  appointment,
  date,
  contact: initialContact = null,
  zone,
  onClose,
}: {
  appointment?: Appointment | null
  date?: string
  contact?: { id: string; name: string } | null
  zone: string
  onClose: () => void
}) {
  const [contact, setContact] = useState(initialContact)
  const [link, setLink] = useState("")
  const [staff, setStaff] = useState(appointment?.staff_member_id ?? "")
  const [day, setDay] = useState(appointment ? dateIn(appointment.starts_at, zone) : (date ?? dateIn(new Date(), zone)))
  const [time, setTime] = useState(appointment ? timeIn(appointment.starts_at, zone) : "10:00")
  const [status, setStatus] = useState<AppointmentStatus>(appointment?.status ?? "scheduled")
  const [notes, setNotes] = useState(appointment?.notes ?? "")
  const [errors, setErrors] = useState<Record<string, string>>({})
  const t = useT()
  const links = useQuery({ queryKey: ["scheduling-links", "all"], queryFn: () => schedulingLinksApi.list({ per_page: 100 }), enabled: !appointment })
  const people = useQuery({ queryKey: ["staff", "all"], queryFn: () => staffApi.list({ per_page: 100 }) })
  const service = links.data?.items.find((l) => l.id === link)
  const staffOptions = (people.data?.items ?? []).filter((s) => s.id === staff || (s.is_active && (!service || service.staff.some((x) => x.id === s.id))))

  const save = useMutate(
    () => {
      const starts_at = toUtc(day, time, zone)
      if (!appointment)
        return appointmentsApi.create({ contact_id: contact!.id, scheduling_link_id: link || null, staff_member_id: staff || null, starts_at, notes: notes.trim() || null })
      const moved = starts_at !== new Date(appointment.starts_at).toISOString()
      return appointmentsApi.update(appointment.id, {
        ...(moved ? { starts_at } : {}),
        ...(staff !== (appointment.staff_member_id ?? "") ? { staff_member_id: staff || null } : {}),
        ...(status !== appointment.status ? { status } : {}),
        notes: notes.trim() || null,
      })
    },
    {
      success: appointment ? "Appointment saved" : "Appointment booked",
      invalidate: [["appointments"], ["contact-activity"], ["scheduling-links"]],
      onSuccess: onClose,
      silent: true,
    },
  )

  const submit = () => {
    const missing: Record<string, string> = {}
    if (!appointment && !contact) missing.contact_id = "Choose a contact"
    if (!day || !time) missing.starts_at = "Choose a date and time"
    setErrors(missing)
    if (Object.keys(missing).length) return
    save.mutate(undefined, {
      onError: (e) =>
        setErrors(e instanceof ApiError && e.errors ? Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])) : { form: errorMessage(e) }),
    })
  }

  return (
    <Dialog
      open
      onClose={onClose}
      title={appointment ? (appointment.service_name ?? "Appointment") : "New appointment"}
      description={t("Times are in {zone}.", { zone: zone.replace(/_/g, " ") })}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button onClick={submit} loading={save.isPending}>
            {appointment ? "Save" : "Book appointment"}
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
        {appointment ? (
          <div className="rounded-xl bg-surface-2/60 p-3 text-sm sm:col-span-2">
            <Link href={`/contacts/details?id=${appointment.contact_id}`} className="font-medium text-primary hover:underline">
              {appointment.contact_name ?? t("Deleted contact")}
            </Link>
            <p className="text-muted">
              {appointment.contact_phone}
              {appointment.source === "link" ? ` ${t("Booked from your booking page.")}` : ""}
            </p>
          </div>
        ) : (
          <>
            <Field label="Contact" required htmlFor="ap-contact" error={errors.contact_id} className="sm:col-span-2">
              <ContactPicker id="ap-contact" value={contact} onChange={setContact} />
            </Field>
            <Field label="Service" htmlFor="ap-link" error={errors.scheduling_link_id} hint={service ? t("{n} minutes", { n: service.duration_minutes }) : "30 minutes without a service"}>
              <Select
                id="ap-link"
                value={link}
                onChange={(e) => {
                  setLink(e.target.value)
                  setStaff("")
                }}
              >
                <option value="">No service</option>
                {links.data?.items.map((l) => (
                  <option key={l.id} value={l.id}>
                    {l.name}
                  </option>
                ))}
              </Select>
            </Field>
          </>
        )}
        <Field label="Staff" htmlFor="ap-staff" error={errors.staff_member_id}>
          <Select id="ap-staff" value={staff} onChange={(e) => setStaff(e.target.value)}>
            <option value="">{service ? "Anyone who's free" : "Nobody"}</option>
            {staffOptions.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
        </Field>
        {appointment && (
          <Field label="Status" htmlFor="ap-status" error={errors.status}>
            <Select id="ap-status" value={status} onChange={(e) => setStatus(e.target.value as AppointmentStatus)}>
              {Object.entries(APPOINTMENT_STATUS).map(([v, s]) => (
                <option key={v} value={v}>
                  {s.label}
                </option>
              ))}
            </Select>
          </Field>
        )}
        <Field label="Date" required htmlFor="ap-date" error={errors.starts_at}>
          <Input id="ap-date" type="date" value={day} onChange={(e) => setDay(e.target.value)} />
        </Field>
        <Field label="Time" required htmlFor="ap-time">
          <Input id="ap-time" type="time" value={time} onChange={(e) => setTime(e.target.value)} />
        </Field>
        <Field label="Notes" htmlFor="ap-notes" error={errors.notes} className="sm:col-span-2">
          <Textarea id="ap-notes" value={notes} maxLength={2000} onChange={(e) => setNotes(e.target.value)} />
        </Field>
        <button type="submit" hidden />
      </form>
    </Dialog>
  )
}
