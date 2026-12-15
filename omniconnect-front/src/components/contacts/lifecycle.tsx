import { Badge, type Tone } from "@/components/ui/badge"
import type { LifecycleStage } from "@/types/models"

export const LIFECYCLE: Record<LifecycleStage, { label: string; tone: Tone }> = {
  lead: { label: "Lead", tone: "info" },
  opportunity: { label: "Opportunity", tone: "warning" },
  customer: { label: "Customer", tone: "success" },
}

export function LifecycleBadge({ stage }: { stage?: LifecycleStage | null }) {
  const s = stage ? LIFECYCLE[stage] : null
  return s ? <Badge tone={s.tone}>{s.label}</Badge> : <span className="text-muted">—</span>
}
