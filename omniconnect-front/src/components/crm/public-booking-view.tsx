"use client"

import { useState } from "react"
import { useSearchParams } from "next/navigation"
import { keepPreviousData, useQuery } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { ArrowLeft, CalendarCheck, CalendarX2, ChevronLeft, ChevronRight, Clock, Globe } from "lucide-react"
import { bookingApi } from "@/api/crm.api"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { ApiError, errorMessage } from "@/lib/http"
import { browserTimezone, timezoneOptions } from "@/lib/timezones"
import { cn } from "@/lib/utils"
import { addDays, addMonths, dateIn, formatDay, formatTimeIn, monthGrid } from "@/lib/zoned"
import { T, useT } from "@/lib/i18n"

/** Public booking page (`/book?l=<slug>`): pick a day, a time, then leave your details. */
export function PublicBookingView() {
  const slug = useSearchParams().get("l") ?? ""
  const tr = useT()
  const [zone, setZone] = useState(browserTimezone)
  const today = dateIn(new Date(), zone)
  const [month, setMonth] = useState(today)
  const [pickedDay, setDay] = useState<string | null>(null)
  const [slot, setSlot] = useState<string | null>(null)
  const [done, setDone] = useState<{ starts_at: string; staff_name: string | null } | null>(null)

  const page = useQuery({ queryKey: ["booking", slug], queryFn: () => bookingApi.get(slug), enabled: !!slug, retry: false })
  const first = `${month.slice(0, 7)}-01`
  const from = first < today ? today : first
  const to = addDays(addMonths(first, 1), -1)
  const slots = useQuery({
    queryKey: ["booking", slug, "slots", from, to, zone],
    queryFn: () => bookingApi.slots(slug, { from, to, timezone: zone }),
    enabled: page.isSuccess,
    placeholderData: keepPreviousData,
  })

  if (!slug || (page.error instanceof ApiError && page.error.status === 404))
    return <EmptyState icon={<CalendarX2 />} title="This booking page isn't available" description="The link may be old, or the business has stopped taking bookings here. Ask them for a new link." />
  if (page.error) return <ErrorState error={page.error} onRetry={() => page.refetch()} />
  if (!page.data) return <Skeleton className="h-[480px] w-full max-w-4xl rounded-[var(--radius-xl)]" />

  const info = page.data
  const free = slots.data?.days ?? {}
  // Until a day is chosen, show the first one with free times.
  const day = pickedDay && pickedDay >= from && pickedDay <= to ? pickedDay : (Object.keys(free).sort()[0] ?? null)
  const lastDay = addDays(today, info.max_days_ahead)
  const times = day ? (free[day] ?? []) : []

  return (
    <motion.div initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }} className="w-full max-w-4xl overflow-hidden rounded-[var(--radius-xl)] border border-border bg-surface shadow-lift">
      <header className="border-b border-border p-5 sm:p-6">
        <div className="flex items-center gap-3">
          <Avatar name={info.business_name} src={info.logo_url} size={40} />
          <p className="text-sm text-muted">{info.business_name}</p>
        </div>
        <h1 className="mt-3 text-2xl font-semibold">{info.name}</h1>
        <p className="mt-1 flex items-center gap-1.5 text-sm text-muted">
          <Clock className="size-4" /> {tr("{n} minutes", { n: info.duration_minutes })}
        </p>
        {info.description && <p className="mt-2 max-w-2xl whitespace-pre-line text-sm">{info.description}</p>}
      </header>

      {done ? (
        <div className="flex flex-col items-center gap-3 px-6 py-14 text-center" role="status">
          <span className="flex size-14 items-center justify-center rounded-2xl bg-success-soft text-success">
            <CalendarCheck className="size-7" />
          </span>
          <h2 className="text-xl font-semibold">{tr("You're booked")}</h2>
          <p className="text-sm">
            {formatDay(dateIn(done.starts_at, zone), { weekday: "long", month: "long", day: "numeric", year: "numeric" })}, {formatTimeIn(done.starts_at, zone)} ({zone.replace(/_/g, " ")})
            {done.staff_name ? ` ${tr("with {name}", { name: done.staff_name })}` : ""}
          </p>
          <p className="max-w-sm text-sm text-muted">{tr("Keep a note of the time. To change it, contact {business}.", { business: info.business_name })}</p>
        </div>
      ) : slot ? (
        <DetailsForm
          slug={slug}
          slot={slot}
          zone={zone}
          onBack={() => setSlot(null)}
          onTaken={() => {
            setSlot(null)
            void slots.refetch()
          }}
          onDone={setDone}
        />
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-[1fr_260px]">
          <div className="p-5 sm:p-6">
            <div className="mb-3 flex items-center justify-between">
              <h2 className="text-base font-semibold" aria-live="polite">
                {formatDay(first, { month: "long", year: "numeric" })}
              </h2>
              <div className="flex gap-1">
                <Button variant="outline" size="icon-sm" aria-label="Previous month" disabled={first <= today} onClick={() => setMonth(addMonths(first, -1))}>
                  <ChevronLeft />
                </Button>
                <Button variant="outline" size="icon-sm" aria-label="Next month" disabled={addMonths(first, 1) > lastDay} onClick={() => setMonth(addMonths(first, 1))}>
                  <ChevronRight />
                </Button>
              </div>
            </div>
            <div className={cn("grid grid-cols-7 gap-1 transition-opacity", slots.isFetching && "opacity-50")}>
              {monthGrid(first).map((d, i) => {
                const open = !!free[d]?.length
                const outside = d.slice(0, 7) !== first.slice(0, 7)
                return (
                  <div key={d} className="text-center">
                    {i < 7 && <div className="pb-1 text-xs text-muted">{formatDay(d, { weekday: "short" })}</div>}
                    {!outside && (
                      <button
                        type="button"
                        disabled={!open}
                        aria-pressed={d === day}
                        aria-label={`${formatDay(d, { weekday: "long", month: "long", day: "numeric" })}${open ? "" : `, ${tr("no free times")}`}`}
                        onClick={() => setDay(d)}
                        className={cn(
                          "aspect-square w-full max-w-12 rounded-full text-sm tabular-nums transition-colors",
                          d === day ? "bg-primary font-semibold text-primary-fg" : open ? "bg-primary-soft font-medium text-primary-strong hover:bg-primary/25" : "text-muted/50",
                        )}
                      >
                        {Number(d.slice(8))}
                      </button>
                    )}
                  </div>
                )
              })}
            </div>
            <label className="mt-5 flex items-center gap-2 text-sm text-muted">
              <Globe className="size-4 shrink-0" />
              <span className="sr-only">{tr("Timezone")}</span>
              <Select
                value={zone}
                onChange={(e) => {
                  setZone(e.target.value)
                  setDay(null)
                }}
                className="h-9"
              >
                {timezoneOptions(zone).map((t) => (
                  <option key={t.value} value={t.value}>
                    {t.label}
                  </option>
                ))}
              </Select>
            </label>
          </div>
          <div className="border-t border-border bg-surface-2/40 p-5 md:border-l md:border-t-0">
            {slots.error ? (
              <ErrorState error={slots.error} onRetry={() => slots.refetch()} />
            ) : slots.isLoading ? (
              <Skeleton className="h-48" />
            ) : times.length ? (
              <>
                <h2 className="mb-3 text-sm font-semibold">{formatDay(day!, { weekday: "long", month: "long", day: "numeric" })}</h2>
                <ul className="scrollbar-thin grid max-h-80 grid-cols-2 gap-2 overflow-y-auto md:grid-cols-1">
                  {times.map((t) => (
                    <li key={t}>
                      <Button variant="outline" className="w-full tabular-nums" onClick={() => setSlot(t)}>
                        {formatTimeIn(t, zone)}
                      </Button>
                    </li>
                  ))}
                </ul>
              </>
            ) : (
              <p className="py-8 text-center text-sm text-muted">{tr("No free times this month. Try the next one.")}</p>
            )}
          </div>
        </div>
      )}
    </motion.div>
  )
}

function DetailsForm({
  slug,
  slot,
  zone,
  onBack,
  onTaken,
  onDone,
}: {
  slug: string
  slot: string
  zone: string
  onBack: () => void
  onTaken: () => void
  onDone: (r: { starts_at: string; staff_name: string | null }) => void
}) {
  const [form, setForm] = useState({ name: "", country_code: "", phone: "", email: "", notes: "" })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)
  const t = useT()
  const set = (k: keyof typeof form) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => setForm((f) => ({ ...f, [k]: e.target.value }))

  const submit = async (e: React.FormEvent) => {
    e.preventDefault()
    const missing: Record<string, string> = {}
    if (!form.name.trim()) missing.name = "Enter your name"
    if (!form.country_code.replace(/\D/g, "")) missing.country_code = "Required"
    if (!form.phone.replace(/\D/g, "")) missing.phone = "Enter your phone number"
    setErrors(missing)
    if (Object.keys(missing).length) return
    setBusy(true)
    try {
      const r = await bookingApi.book(slug, {
        starts_at: slot,
        name: form.name.trim(),
        country_code: form.country_code.replace(/\D/g, ""),
        phone: form.phone.replace(/\D/g, ""),
        email: form.email.trim() || null,
        notes: form.notes.trim() || null,
      })
      onDone(r)
    } catch (err) {
      if (err instanceof ApiError && err.errors) setErrors(Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k, v[0]])))
      else setErrors({ form: errorMessage(err) })
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} noValidate className="mx-auto max-w-xl space-y-4 p-5 sm:p-6">
      <button type="button" onClick={onBack} className="inline-flex items-center gap-1 text-sm text-muted hover:text-fg">
        <ArrowLeft className="size-4" /> <T>Choose another time</T>
      </button>
      <p className="rounded-xl bg-primary-soft px-4 py-3 text-sm font-medium text-primary-strong">
        {formatDay(dateIn(slot, zone), { weekday: "long", month: "long", day: "numeric" })}, {formatTimeIn(slot, zone)}
      </p>
      {errors.starts_at && (
        <div role="alert" className="flex flex-wrap items-center gap-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">
          <span className="flex-1">{t(errors.starts_at)}</span>
          <Button size="sm" variant="outline" onClick={onTaken}>
            See free times
          </Button>
        </div>
      )}
      {errors.form && (
        <p role="alert" className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">
          {t(errors.form)}
        </p>
      )}
      <Field label="Your name" required htmlFor="bk-name" error={errors.name}>
        <Input id="bk-name" autoComplete="name" value={form.name} onChange={set("name")} />
      </Field>
      <div className="grid grid-cols-[110px_1fr] gap-3">
        <Field label="Country code" required htmlFor="bk-cc" error={errors.country_code}>
          <Input id="bk-cc" inputMode="tel" autoComplete="tel-country-code" placeholder="+91" value={form.country_code} onChange={set("country_code")} />
        </Field>
        <Field label="Phone number" required htmlFor="bk-phone" error={errors.phone}>
          <Input id="bk-phone" type="tel" autoComplete="tel-national" value={form.phone} onChange={set("phone")} />
        </Field>
      </div>
      <Field label="Email" htmlFor="bk-email" error={errors.email}>
        <Input id="bk-email" type="email" autoComplete="email" value={form.email} onChange={set("email")} />
      </Field>
      <Field label="Anything we should know?" htmlFor="bk-notes" error={errors.notes}>
        <Textarea id="bk-notes" maxLength={1000} value={form.notes} onChange={set("notes")} />
      </Field>
      <Button type="submit" size="lg" className="w-full" loading={busy}>
        Confirm booking
      </Button>
    </form>
  )
}
