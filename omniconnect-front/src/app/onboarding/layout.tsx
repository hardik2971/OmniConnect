import { OnboardingShell } from "@/components/onboarding/onboarding-shell"

export default function Layout({ children }: { children: React.ReactNode }) {
  return <OnboardingShell>{children}</OnboardingShell>
}
