"use client"

import { useQuery } from "@tanstack/react-query"
import { MapPin, Sparkles } from "lucide-react"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { ErrorState } from "@/components/shared/states"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { checkoutApi } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"

function AddressFlowCard() {
  const q = useQuery({ queryKey: ["checkout", "address-flow"], queryFn: checkoutApi.addressFlow })
  const m = useMutate(() => checkoutApi.provisionAddressFlow(), { success: "Address form created", invalidate: [["checkout", "address-flow"]] })
  return (
    <Card>
      <CardHeader
        title="Address form"
        description="A WhatsApp Flow that collects the delivery address inside the chat, so customers never leave WhatsApp."
        action={q.data ? <StatusBadge status={q.data.provisioned ? (q.data.status ?? "published") : "missing"} /> : undefined}
      />
      <CardBody>
        {q.isLoading ? (
          <Skeleton className="h-16" />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : (
          <div className="flex flex-col gap-4 rounded-xl bg-surface-2/60 p-4 sm:flex-row sm:items-center">
            <span className="flex size-10 items-center justify-center rounded-xl bg-primary-soft text-primary">
              <MapPin className="size-5" />
            </span>
            <div className="flex-1 text-sm">
              {q.data?.provisioned ? (
                <>
                  <p className="font-medium">Address form is ready</p>
                  <p className="text-muted">Flow ID {q.data.flow_id ?? "pending"}</p>
                </>
              ) : (
                <>
                  <p className="font-medium">No address form yet</p>
                  <p className="text-muted">Create it once and checkout will use it for every order.</p>
                </>
              )}
            </div>
            <Button size="sm" variant={q.data?.provisioned ? "outline" : "primary"} loading={m.isPending} onClick={() => m.mutate()}>
              <Sparkles /> {q.data?.provisioned ? "Recreate form" : "Create address form"}
            </Button>
          </div>
        )}
      </CardBody>
    </Card>
  )
}

export function CheckoutView() {
  return (
    <>
      <PageHeader title="Checkout" description="How customers pay and share their address when they order in WhatsApp." />
      <CommerceNav />
      <div className="grid gap-6 xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
        <SettingsFormCard
          title="Checkout settings"
          queryKey={["checkout", "settings"]}
          load={checkoutApi.settings}
          save={checkoutApi.updateSettings}
          fields={[
            { name: "enabled", label: "Accept orders in WhatsApp", type: "switch", full: true },
            {
              name: "payment_methods",
              label: "Payment methods",
              type: "multiselect",
              options: [
                { value: "razorpay", label: "Razorpay" },
                { value: "creem", label: "Creem" },
                { value: "cod", label: "Cash on delivery" },
              ],
            },
            { name: "collect_address", label: "Ask for a delivery address", type: "switch" },
            { name: "currency", label: "Currency", placeholder: "USD" },
            { name: "min_order_amount", label: "Minimum order amount", type: "number", min: 0 },
            { name: "shipping_fee", label: "Shipping fee", type: "number", min: 0 },
            { name: "free_shipping_above", label: "Free shipping above", type: "number", min: 0 },
            { name: "confirmation_message", label: "Order confirmation message", type: "textarea", placeholder: "Thanks {{name}}! Your order {{order_number}} is confirmed." },
          ]}
        />
        <AddressFlowCard />
      </div>
    </>
  )
}
