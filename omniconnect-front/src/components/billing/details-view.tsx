"use client"

import { PageHeader } from "@/components/shared/page-header"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { BillingNav } from "@/components/billing/billing-nav"
import { billingApi } from "@/api/billing.api"

export function BillingDetailsView() {
  return (
    <>
      <PageHeader title="Billing" description="The company details printed on your invoices." />
      <BillingNav />
      <SettingsFormCard
        title="Billing details"
        description="Changes apply to future invoices."
        queryKey={["billing", "details"]}
        load={async () => (await billingApi.details()) as Record<string, unknown>}
        save={(v) => billingApi.updateDetails(v)}
        successMessage="Billing details saved"
        fields={[
          { name: "company_name", label: "Company name", required: true },
          { name: "email", label: "Billing email", type: "email", required: true, hint: "Invoices and receipts go here." },
          { name: "tax_id", label: "Tax ID (VAT, GST…)" },
          { name: "country", label: "Country", required: true },
          { name: "address_line1", label: "Address line 1", full: true },
          { name: "address_line2", label: "Address line 2", full: true },
          { name: "city", label: "City" },
          { name: "state", label: "State or region" },
          { name: "postal_code", label: "Postal code" },
        ]}
      />
    </>
  )
}
