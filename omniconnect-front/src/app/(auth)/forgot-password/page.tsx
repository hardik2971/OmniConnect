import type { Metadata } from "next"
import { ForgotPasswordView } from "@/components/auth/forgot-view"

export const metadata: Metadata = { title: "Reset password" }

export default function Page() {
  return <ForgotPasswordView />
}
