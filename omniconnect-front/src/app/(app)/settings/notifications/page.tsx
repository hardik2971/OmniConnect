import type { Metadata } from "next"
import { NotificationPrefsView } from "@/components/settings/notification-prefs-view"

export const metadata: Metadata = { title: "Notification settings" }

export default function Page() {
  return <NotificationPrefsView />
}
