import { z } from "zod";

/** Shared between the client forms and the API route handlers. */

const phone = z
  .string()
  .trim()
  .min(7, "Enter a phone number with country code")
  .max(20, "That phone number looks too long")
  .regex(/^[+\d][\d\s()-]+$/, "Use digits, spaces and an optional leading +");

export const teamSizes = ["1-10", "11-50", "51-200", "201-1000", "1000+"] as const;

export const contactSalesSchema = z.object({
  name: z.string().trim().min(2, "Enter your full name").max(80),
  email: z.email("Enter a valid work email").max(120),
  company: z.string().trim().min(2, "Enter your company name").max(120),
  phone,
  teamSize: z.enum(teamSizes, "Pick a team size"),
  interest: z.string().trim().max(60).optional().or(z.literal("")),
  message: z.string().trim().min(10, "Tell us a little more (10+ characters)").max(2000),
  consent: z.literal(true, "Please accept so we can contact you"),
});
export type ContactSalesInput = z.infer<typeof contactSalesSchema>;

export const demoSlots = ["Morning (10am – 12pm IST)", "Afternoon (2pm – 4pm IST)", "Evening (5pm – 7pm IST)"] as const;

export const bookDemoSchema = z.object({
  name: z.string().trim().min(2, "Enter your full name").max(80),
  email: z.email("Enter a valid work email").max(120),
  company: z.string().trim().min(2, "Enter your company name").max(120),
  phone,
  teamSize: z.enum(teamSizes, "Pick a team size"),
  date: z
    .string()
    .regex(/^\d{4}-\d{2}-\d{2}$/, "Pick a preferred date"),
  slot: z.enum(demoSlots, "Pick a time slot"),
  goals: z.array(z.string().max(60)).max(10).optional(),
  notes: z.string().trim().max(1000).optional().or(z.literal("")),
});
export type BookDemoInput = z.infer<typeof bookDemoSchema>;

/**
 * Non-lead metadata sent alongside a form as `_meta`: spam signals and
 * attribution. Lenient by design; bad values are dropped, not reported.
 */
const short = z.string().trim().max(300).optional().catch(undefined);
export const leadMetaSchema = z.object({
  hp: z.string().max(500).optional().catch(undefined),
  startedAt: z.number().int().positive().optional().catch(undefined),
  turnstileToken: z.string().max(4096).optional().catch(undefined),
  page: short,
  referrer: short,
  utm: z
    .object({ source: short, medium: short, campaign: short, term: short, content: short })
    .optional()
    .catch(undefined),
});
export type LeadMeta = z.infer<typeof leadMetaSchema>;

/** Flatten zod issues into a { field: message } map (first message wins). */
export function fieldErrors(error: z.ZodError) {
  const out: Record<string, string> = {};
  for (const issue of error.issues) {
    const key = String(issue.path[0] ?? "form");
    if (!out[key]) out[key] = issue.message;
  }
  return out;
}
