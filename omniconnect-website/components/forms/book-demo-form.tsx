"use client";

import { useState, type FormEvent } from "react";
import { bookDemoSchema, demoSlots, fieldErrors, teamSizes } from "@/lib/schemas";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { Field, Input, Select, Textarea, aria } from "./fields";
import { FormSuccess } from "./form-success";
import { useLeadGuard } from "./lead-guard";
import { track } from "@/lib/analytics";

const goals = ["Shared inbox", "Broadcasts", "Chatbots and AI", "Calling", "Ads", "Instagram", "Payments", "Integrations"];

function todayISO() {
  const d = new Date();
  return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
}

export function BookDemoForm() {
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [status, setStatus] = useState<"idle" | "sending" | "done" | "error">("idle");
  const [serverMessage, setServerMessage] = useState("");
  const guard = useLeadGuard();
  const [slot, setSlot] = useState<string>("");
  const [picked, setPicked] = useState<string[]>([]);

  async function onSubmit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const form = e.currentTarget;
    const fd = new FormData(form);
    const data = {
      name: fd.get("name"),
      email: fd.get("email"),
      company: fd.get("company"),
      phone: fd.get("phone"),
      teamSize: fd.get("teamSize"),
      date: fd.get("date"),
      slot,
      goals: picked,
      notes: fd.get("notes") ?? "",
    };
    const parsed = bookDemoSchema.safeParse(data);
    const errs = parsed.success ? {} : fieldErrors(parsed.error);
    if (typeof data.date === "string" && data.date && data.date < todayISO()) errs.date = "Pick today or a future date";
    if (!parsed.success || Object.keys(errs).length) {
      setErrors(errs);
      document.getElementById(Object.keys(errs)[0] === "slot" ? "slot-0" : Object.keys(errs)[0])?.focus();
      return;
    }
    if (guard.needsToken && !guard.hasToken) {
      setErrors({ turnstile: "Complete the verification below" });
      return;
    }
    setErrors({});
    setStatus("sending");
    try {
      const res = await fetch("/api/book-demo", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ ...parsed.data, _meta: guard.meta(form) }),
      });
      const json = (await res.json()) as { ok: boolean; errors?: Record<string, string>; message?: string };
      if (!res.ok || !json.ok) {
        if (json.errors) setErrors(json.errors);
        guard.reset();
        setServerMessage(json.message ?? "We couldn't book your demo. Check the highlighted fields and try again.");
        setStatus("error");
        return;
      }
      track("generate_lead", { form: "book-demo" });
      setStatus("done");
    } catch {
      setServerMessage("We couldn't reach the server. Check your connection and try again.");
      setStatus("error");
    }
  }

  if (status === "done") {
    return (
      <FormSuccess
        title="Demo requested"
        body="We'll confirm your slot by email and WhatsApp within a few hours, with a calendar invite and a short list of questions so the demo fits your team."
      />
    );
  }

  return (
    <form noValidate onSubmit={onSubmit} className="bubble relative grid gap-5 border border-line bg-white p-7 sm:grid-cols-2 sm:p-10">
      <Field id="name" label="Full name" error={errors.name}>
        <Input {...aria("name", errors.name)} autoComplete="name" />
      </Field>
      <Field id="email" label="Work email" error={errors.email}>
        <Input {...aria("email", errors.email)} type="email" autoComplete="email" />
      </Field>
      <Field id="company" label="Company" error={errors.company}>
        <Input {...aria("company", errors.company)} autoComplete="organization" />
      </Field>
      <Field id="phone" label="WhatsApp number" error={errors.phone} hint="We'll send the meeting link here too.">
        <Input {...aria("phone", errors.phone)} type="tel" autoComplete="tel" placeholder="+91" />
      </Field>
      <Field id="teamSize" label="Team size" error={errors.teamSize}>
        <Select {...aria("teamSize", errors.teamSize)} defaultValue="">
          <option value="" disabled>
            Select team size
          </option>
          {teamSizes.map((s) => (
            <option key={s} value={s}>
              {s} people
            </option>
          ))}
        </Select>
      </Field>
      <Field id="date" label="Preferred date" error={errors.date}>
        <Input {...aria("date", errors.date)} type="date" />
      </Field>

      <fieldset className="sm:col-span-2" aria-describedby={errors.slot ? "slot-error" : undefined}>
        <legend className="mb-1.5 text-sm font-semibold">Preferred time</legend>
        <div className="grid gap-2 sm:grid-cols-3">
          {demoSlots.map((s, i) => (
            <label
              key={s}
              className={cn(
                "flex cursor-pointer items-center gap-3 rounded-2xl border px-4 py-3 text-sm transition-colors has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-brand-100",
                slot === s ? "border-brand-500 bg-brand-50 font-semibold" : "border-line hover:border-brand-300",
              )}
            >
              <input id={`slot-${i}`} type="radio" name="slot" value={s} checked={slot === s} onChange={() => setSlot(s)} className="accent-brand-500" />
              {s}
            </label>
          ))}
        </div>
        {errors.slot && (
          <p id="slot-error" className="mt-1.5 text-sm text-[#c2410c]">
            {errors.slot}
          </p>
        )}
      </fieldset>

      <fieldset className="sm:col-span-2">
        <legend className="mb-1.5 text-sm font-semibold">What should we focus on? (optional)</legend>
        <div className="flex flex-wrap gap-2">
          {goals.map((g) => {
            const on = picked.includes(g);
            return (
              <label
                key={g}
                className={cn(
                  "cursor-pointer rounded-full border px-4 py-2.5 text-sm transition-colors has-[:focus-visible]:ring-4 has-[:focus-visible]:ring-brand-100",
                  on ? "border-lagoon-900 bg-lagoon-900 text-white" : "border-line hover:border-brand-300",
                )}
              >
                <input
                  type="checkbox"
                  className="sr-only"
                  checked={on}
                  onChange={() => setPicked((p) => (on ? p.filter((x) => x !== g) : [...p, g]))}
                />
                {g}
              </label>
            );
          })}
        </div>
      </fieldset>

      <Field id="notes" label="Anything we should know? (optional)" error={errors.notes} className="sm:col-span-2">
        <Textarea {...aria("notes", errors.notes)} className="min-h-24" placeholder="Current tools, monthly message volume, must-have integrations..." />
      </Field>

      {guard.fields}
      {errors.turnstile && (
        <p role="alert" className="text-sm text-[#c2410c] sm:col-span-2">
          {errors.turnstile}
        </p>
      )}
      {status === "error" && (
        <p role="alert" className="rounded-2xl bg-[#fff4ed] px-4 py-3 text-sm text-[#9a3412] sm:col-span-2">
          {serverMessage}
        </p>
      )}
      <div className="sm:col-span-2">
        <Button type="submit" size="lg" disabled={status === "sending"} className="w-full sm:w-auto">
          {status === "sending" ? "Booking..." : "Book my demo"}
        </Button>
      </div>
    </form>
  );
}
