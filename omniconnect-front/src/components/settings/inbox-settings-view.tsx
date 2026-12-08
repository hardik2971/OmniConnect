"use client"

import { PageHeader } from "@/components/shared/page-header"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { teamInboxSettingsApi } from "@/api/inbox.api"
import { botApi } from "@/api/automations.api"

export function InboxSettingsView() {
  return (
    <>
      <PageHeader title="Inbox & chatbot" description="How new conversations are assigned, and how the chatbot behaves." />
      <div className="space-y-5">
        <SettingsFormCard
          title="Team inbox"
          description="Applies to every member of the workspace."
          queryKey={["team-inbox-settings"]}
          load={teamInboxSettingsApi.get}
          save={teamInboxSettingsApi.update}
          fields={[
            {
              name: "assignment_mode",
              label: "Assign new conversations",
              type: "select",
              options: [
                { value: "manual", label: "Manually" },
                { value: "round_robin", label: "Round robin across online members" },
                { value: "least_busy", label: "To the least busy member" },
              ],
            },
            { name: "max_open_per_agent", label: "Max open chats per member", type: "number", min: 0, hint: "0 means no limit." },
            { name: "auto_resolve_hours", label: "Auto-solve after (hours of silence)", type: "number", min: 0 },
            { name: "reopen_on_reply", label: "Reopen solved chats when the customer replies", type: "switch" },
            { name: "show_agent_name", label: "Sign replies with the member's name", type: "switch" },
            { name: "operators_see_all", label: "Operators can see unassigned chats", type: "switch" },
            { name: "welcome_message", label: "Welcome message for first-time contacts", type: "textarea" },
          ]}
        />
        <SettingsFormCard
          title="Chatbot"
          description="Defaults for every chatbot flow."
          queryKey={["chatbot-settings"]}
          load={botApi.settings}
          save={botApi.updateSettings}
          fields={[
            { name: "enabled", label: "Chatbots are on", type: "switch" },
            { name: "handoff_keyword", label: "Keyword to reach a human", placeholder: "agent" },
            { name: "session_timeout_minutes", label: "End a bot session after (minutes idle)", type: "number", min: 1 },
            { name: "fallback_message", label: "Reply when the bot doesn't understand", type: "textarea" },
            { name: "stop_on_agent_reply", label: "Pause the bot when a member replies", type: "switch" },
          ]}
        />
      </div>
    </>
  )
}
