import { AlignLeft, CalendarDays, CheckSquare, ChevronDownSquare, CircleDot, FileCheck2, Heading, Star, TextCursorInput, Type, type LucideIcon } from "lucide-react"
import type { FormFieldType, WhatsAppFlow, WhatsAppFlowScreen } from "@/types/models"
import { translate } from "@/lib/i18n"

export interface FormField {
  key: string
  type: FormFieldType
  label: string
  required: boolean
  supporting_text: string
  options: string[]
}

export interface FormScreen {
  key: string
  title: string
  subtitle: string
  button_label: string
  fields: FormField[]
}

export interface FormState {
  name: string
  description: string
  category: string
  screens: FormScreen[]
}

export const FIELD_TYPES: { type: FormFieldType; label: string; caption: string; icon: LucideIcon }[] = [
  { type: "short-answer", label: "Short text", caption: "One line", icon: TextCursorInput },
  { type: "paragraph", label: "Long text", caption: "Several lines", icon: AlignLeft },
  { type: "dropdown", label: "Dropdown", caption: "Pick one from a menu", icon: ChevronDownSquare },
  { type: "single-choice", label: "Single choice", caption: "Pick one", icon: CircleDot },
  { type: "multi-choice", label: "Checkboxes", caption: "Pick several", icon: CheckSquare },
  { type: "rating", label: "Star rating", caption: "1 to 5 stars", icon: Star },
  { type: "date", label: "Date", caption: "Calendar", icon: CalendarDays },
  { type: "opt-in", label: "Consent", caption: "Agree to terms", icon: FileCheck2 },
  { type: "large-heading", label: "Heading", caption: "Text only", icon: Heading },
  { type: "small-text", label: "Small text", caption: "Text only", icon: Type },
]

export const FORM_CATEGORIES: { value: string; label: string }[] = [
  { value: "LEAD_GENERATION", label: "Lead generation" },
  { value: "APPOINTMENT_BOOKING", label: "Appointment booking" },
  { value: "SURVEY", label: "Survey" },
  { value: "CUSTOMER_SUPPORT", label: "Customer support" },
  { value: "CONTACT_US", label: "Contact us" },
  { value: "SIGN_UP", label: "Sign up" },
  { value: "SIGN_IN", label: "Sign in" },
  { value: "OTHER", label: "Other" },
]

export const isChoice = (t: FormFieldType) => t === "dropdown" || t === "single-choice" || t === "multi-choice"
export const isText = (t: FormFieldType) => t === "large-heading" || t === "small-text"
/** WhatsApp shows no help text under dropdowns and consent boxes. */
export const hasHelp = (t: FormFieldType) => !isText(t) && t !== "dropdown" && t !== "opt-in"

let n = 0
const key = () => `k${++n}`

export const newField = (type: FormFieldType, from: Partial<FormField> = {}): FormField => ({
  type,
  label: "",
  required: false,
  supporting_text: "",
  options: isChoice(type) ? ["", ""] : [],
  ...from,
  key: key(),
})

export const newScreen = (from: Partial<FormScreen> = {}): FormScreen => ({ title: "", subtitle: "", button_label: "", fields: [], ...from, key: key() })

const screenFrom = (s: WhatsAppFlowScreen): FormScreen =>
  newScreen({
    title: s.title ?? "",
    subtitle: s.subtitle ?? "",
    button_label: s.button_label ?? "",
    fields: s.fields.map((f) =>
      newField(f.type, { label: f.label ?? "", required: !!f.required, supporting_text: f.supporting_text ?? "", options: (f.options ?? []).map((o) => o ?? "") }),
    ),
  })

export const blankForm = (): FormState => ({ name: "", description: "", category: "LEAD_GENERATION", screens: [newScreen()] })

export const formFrom = (flow: WhatsAppFlow): FormState => ({
  name: flow.name,
  description: flow.description ?? "",
  category: flow.categories?.[0] ?? "OTHER",
  screens: flow.screens?.length ? flow.screens.map(screenFrom) : [newScreen()],
})

/** Screens as the API takes them. */
export const screensBody = (screens: FormScreen[]) =>
  screens.map((s) => ({
    title: s.title.trim(),
    subtitle: s.subtitle.trim() || null,
    button_label: s.button_label.trim(),
    fields: s.fields.map((f) => ({
      type: f.type,
      label: f.label.trim(),
      required: !isText(f.type) && f.required,
      ...(hasHelp(f.type) ? { supporting_text: f.supporting_text.trim() || null } : {}),
      ...(isChoice(f.type) ? { options: f.options.map((o) => o.trim()) } : {}),
    })),
  }))

/** What a question still needs before the form can be published (the API checks the same). */
export function fieldProblem(f: FormField): string | null {
  if (!f.label.trim()) return translate(isText(f.type) ? "Write the text." : "Write the question.")
  if (!isChoice(f.type)) return null
  const options = f.options.map((o) => o.trim().toLowerCase())
  if (!options.some(Boolean)) return translate("Add at least one option.")
  if (options.some((o) => !o)) return translate("Fill in or remove the empty option.")
  return new Set(options).size !== options.length ? translate("Two options are the same.") : null
}

const question = (type: FormFieldType, label: string, from: Partial<FormField> = {}) => newField(type, { label, required: true, ...from })

export interface Blueprint {
  name: string
  category: string
  description: string
  screens: () => FormScreen[]
}

export const BLUEPRINTS: Blueprint[] = [
  {
    name: "Quote request",
    category: "LEAD_GENERATION",
    description: "Find out who is asking, how big they are and what they need.",
    screens: () => [
      newScreen({
        title: "Get a quote",
        subtitle: "Tell us what you need",
        button_label: "Send request",
        fields: [
          question("short-answer", "Full name"),
          question("dropdown", "Company size", { options: ["1 to 10", "11 to 50", "51 to 200", "More than 200"] }),
          question("dropdown", "Budget", { options: ["Under 500", "500 to 2,000", "2,000 to 10,000", "More than 10,000"] }),
          newField("paragraph", { label: "What do you need?" }),
        ],
      }),
    ],
  },
  {
    name: "Book an appointment",
    category: "APPOINTMENT_BOOKING",
    description: "Service, day and time of day, with room for notes.",
    screens: () => [
      newScreen({
        title: "Book a visit",
        subtitle: "We confirm the time in this chat",
        button_label: "Request booking",
        fields: [
          question("dropdown", "Service", { options: ["Consultation", "Follow-up", "Other"] }),
          question("date", "Date"),
          question("single-choice", "Time of day", { options: ["Morning", "Afternoon", "Evening"] }),
          newField("paragraph", { label: "Notes" }),
        ],
      }),
    ],
  },
  {
    name: "Customer feedback",
    category: "SURVEY",
    description: "A star rating, a 0 to 10 score and a comment.",
    screens: () => [
      newScreen({
        title: "How did we do?",
        button_label: "Send feedback",
        fields: [
          question("rating", "Your rating"),
          question("dropdown", "Would you recommend us?", { options: Array.from({ length: 11 }, (_, i) => String(10 - i)) }),
          newField("paragraph", { label: "Anything to add?" }),
        ],
      }),
    ],
  },
  {
    name: "Support request",
    category: "CUSTOMER_SUPPORT",
    description: "What went wrong, how urgent it is and whose account it is.",
    screens: () => [
      newScreen({
        title: "Report a problem",
        button_label: "Send report",
        fields: [
          question("paragraph", "What went wrong?"),
          question("single-choice", "How urgent is it?", { options: ["I can't work", "It slows me down", "Not urgent"] }),
          newField("short-answer", { label: "Order or account number" }),
        ],
      }),
    ],
  },
]
