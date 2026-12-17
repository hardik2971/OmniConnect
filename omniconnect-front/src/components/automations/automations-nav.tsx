import { SubNav } from "@/components/shared/sub-nav"

export function AutomationsNav() {
  return (
    <SubNav
      items={[
        { label: "Rules", href: "/automations" },
        { label: "Chatbots", href: "/automations/chatbots" },
        { label: "AI agents", href: "/automations/ai-agents" },
        { label: "Comment to DM", href: "/automations/comments" },
        { label: "Drips", href: "/automations/drips" },
        { label: "Sequences", href: "/automations/sequences" },
        { label: "WhatsApp Flows", href: "/automations/whatsapp-flows" },
      ]}
    />
  )
}
