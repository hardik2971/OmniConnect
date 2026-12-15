import { Suspense } from "react"
import type { Metadata } from "next"
import { FormBuilderView } from "@/components/form-builder/form-builder-view"

export const metadata: Metadata = { title: "Form builder" }

export default function Page() {
  return (
    <Suspense>
      <FormBuilderView />
    </Suspense>
  )
}
