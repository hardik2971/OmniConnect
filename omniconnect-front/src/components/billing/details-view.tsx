"use client"

import { useQuery } from "@tanstack/react-query"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { BillingNav } from "@/components/billing/billing-nav"
import { billingApi, type BillingInfo } from "@/api/billing.api"
import { T } from "@/lib/i18n"

const PROVIDER_NOTE: Record<string, string> = {
  razorpay: "You're billed in INR through Razorpay. GST is added to Indian invoices.",
  creem: "You're billed in USD or EUR through Creem.",
  shopify: "You're billed through your Shopify store.",
}

function ContactCard() {
  const q = useQuery({ queryKey: ["billing", "details"], queryFn: billingApi.details })
  const c = q.data?.contact
  return (
    <Card>
      <CardHeader title="Account owner" description="Invoices go here when no billing email is set." />
      <CardBody className="text-sm">
        {q.isLoading ? (
          <Skeleton className="h-12" />
        ) : (
          <div className="space-y-1">
            <p className="font-medium">{c?.name || "—"}</p>
            <p className="text-muted">{[c?.email, c?.phone_number].filter(Boolean).join(" · ") || "—"}</p>
            {q.data?.checkout_provider && <p className="pt-2 text-muted"><T>{PROVIDER_NOTE[q.data.checkout_provider]}</T></p>}
          </div>
        )}
      </CardBody>
    </Card>
  )
}

export function BillingDetailsView() {
  return (
    <>
      <PageHeader title="Billing" description="The company details printed on your invoices." />
      <BillingNav />
      <div className="space-y-5">
        <SettingsFormCard
          title="Billing details"
          description="Required before you choose a plan. Changes apply to future invoices."
          queryKey={["billing", "details"]}
          load={async () => (await billingApi.details()) as unknown as Record<string, unknown>}
          toForm={(v) => (v.billing_info ?? {}) as Record<string, unknown>}
          save={(v) => billingApi.updateDetails(v as unknown as BillingInfo)}
          toBody={(v) => {
            const out: Record<string, unknown> = {}
            for (const [k, val] of Object.entries(v)) out[k] = typeof val === "string" ? val.trim() || null : val
            return out
          }}
          successMessage="Billing details saved"
          fields={[
            { name: "company_name", label: "Company name", required: true, max: 255 },
            { name: "tax_id", label: "Tax ID (GSTIN, VAT…)", hint: "Required for businesses in India.", max: 100 },
            { name: "billing_email", label: "Billing email", type: "email", placeholder: "accounts@example.com", hint: "Invoices are sent here. Leave empty to use the account owner's email.", max: 255 },
            { name: "billing_phone", label: "Billing phone", type: "tel", placeholder: "+91 98765 43210", max: 32 },
            { name: "address_line1", label: "Address line 1", required: true, full: true, max: 500 },
            { name: "address_line2", label: "Address line 2", full: true, max: 500 },
            { name: "address_line3", label: "Address line 3", full: true, max: 500 },
            { name: "city", label: "City", required: true, max: 100 },
            { name: "state", label: "State or region", required: true, max: 100 },
            { name: "zip", label: "Postal code", required: true, max: 20 },
            { name: "country", label: "Country", required: true, placeholder: "India", max: 100 },
          ]}
        />
        <ContactCard />
      </div>
    </>
  )
}
