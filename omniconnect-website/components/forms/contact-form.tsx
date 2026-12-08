"use client";

import { useState, type FormEvent } from "react";
import { contactSalesSchema, fieldErrors, teamSizes } from "@/lib/schemas";
import { Button } from "@/components/ui/button";
import { Field, Input, Select, Textarea, aria } from "./fields";
import { FormSuccess } from "./form-success";
import { useLeadGuard } from "./lead-guard";
import { track } from "@/lib/analytics";

const interests = ["Team inbox", "Campaigns", "Chatbots and AI", "WhatsApp calling", "Click-to-WhatsApp ads", "Enterprise plan", "API and integrations", "Something else"];

export function ContactForm() {
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [status, setStatus] = useState<"idle" | "sending" | "done" | "error">("idle");
  const [serverMessage, setServerMessage] = useState("");
  const guard = useLeadGuard();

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
      interest: fd.get("interest") ?? "",
      message: fd.get("message"),
      consent: fd.get("consent") === "on",
    };
    const parsed = contactSalesSchema.safeParse(data);
    if (!parsed.success) {
      const errs = fieldErrors(parsed.error);
      setErrors(errs);
      const first = Object.keys(errs)[0];
      document.getElementById(first)?.focus();
      return;
    }
    if (guard.needsToken && !guard.hasToken) {
      setErrors({ turnstile: "Complete the verification below" });
      return;
    }
    setErrors({});
    setStatus("sending");
    try {
      const res = await fetch("/api/contact-sales", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ ...parsed.data, _meta: guard.meta(form) }),
      });
      const json = (await res.json()) as { ok: boolean; errors?: Record<string, string>; message?: string };
      if (!res.ok || !json.ok) {
        if (json.errors) setErrors(json.errors);
        guard.reset();
        setServerMessage(json.message ?? "We couldn't send your message. Check the highlighted fields and try again.");
        setStatus("error");
        return;
      }
      track("generate_lead", { form: "contact-sales" });
      setStatus("done");
    } catch {
      setServerMessage("We couldn't reach the server. Check your connection and try again.");
      setStatus("error");
    }
  }

  if (status === "done") {
    return <FormSuccess title="Message sent" body="Thanks for reaching out. A product specialist will reply within one business day, usually much sooner." />;
  }

  return (
    <form noValidate onSubmit={onSubmit} className="bubble relative grid gap-5 border border-line bg-white p-7 sm:grid-cols-2 sm:p-10">
      <Field id="name" label="Full name" error={errors.name}>
        <Input {...aria("name", errors.name)} autoComplete="name" placeholder="Priya Sharma" />
      </Field>
      <Field id="email" label="Work email" error={errors.email}>
        <Input {...aria("email", errors.email)} type="email" autoComplete="email" placeholder="priya@company.com" />
      </Field>
      <Field id="company" label="Company" error={errors.company}>
        <Input {...aria("company", errors.company)} autoComplete="organization" placeholder="Company name" />
      </Field>
      <Field id="phone" label="Phone (with country code)" error={errors.phone}>
        <Input {...aria("phone", errors.phone)} type="tel" autoComplete="tel" placeholder="+91 98765 43210" />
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
      <Field id="interest" label="Most interested in" error={errors.interest}>
        <Select {...aria("interest", errors.interest)} defaultValue="">
          <option value="">Choose one (optional)</option>
          {interests.map((s) => (
            <option key={s} value={s}>
              {s}
            </option>
          ))}
        </Select>
      </Field>
      <Field id="message" label="How can we help?" error={errors.message} className="sm:col-span-2">
        <Textarea {...aria("message", errors.message)} placeholder="Tell us about your team, your current setup and what you'd like to achieve." />
      </Field>
      <div className="sm:col-span-2">
        <label className="flex items-start gap-3 text-sm text-muted">
          <input
            type="checkbox"
            id="consent"
            name="consent"
            aria-invalid={errors.consent ? true : undefined}
            aria-describedby={errors.consent ? "consent-error" : undefined}
            className="mt-0.5 size-4.5 shrink-0 accent-brand-500"
          />
          <span>I agree to be contacted by OmniConnect about my enquiry, by email, phone or WhatsApp, as described in the privacy policy.</span>
        </label>
        {errors.consent && (
          <p id="consent-error" className="mt-1.5 text-sm text-[#c2410c]">
            {errors.consent}
          </p>
        )}
      </div>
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
          {status === "sending" ? "Sending..." : "Send message"}
        </Button>
      </div>
    </form>
  );
}
