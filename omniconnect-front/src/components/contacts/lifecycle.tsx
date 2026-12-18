import { Badge, type Tone } from "@/components/ui/badge"
import type { LifecycleStage } from "@/types/models"
import { T } from "@/lib/i18n"

export const LIFECYCLE: Record<LifecycleStage, { label: string; tone: Tone }> = {
  lead: { label: "Lead", tone: "info" },
  opportunity: { label: "Opportunity", tone: "warning" },
  customer: { label: "Customer", tone: "success" },
}

export function LifecycleBadge({ stage }: { stage?: LifecycleStage | null }) {
  const s = stage ? LIFECYCLE[stage] : null
  return s ? <Badge tone={s.tone}><T>{s.label}</T></Badge> : <span className="text-muted">—</span>
}
