"use client"

import { useMemo } from "react"
import { useQuery } from "@tanstack/react-query"
import { MapPin, Sparkles } from "lucide-react"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import type { FieldDef } from "@/components/shared/resource-form"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { ErrorState } from "@/components/shared/states"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { CURRENCY_OPTIONS } from "@/components/commerce/commerce-shared"
import { botApi } from "@/api/automations.api"
import { checkoutApi, type CheckoutSettings } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { useT } from "@/lib/i18n"

function AddressFlowCard() {
  const t = useT()
  const q = useQuery({ queryKey: ["checkout", "address-flow"], queryFn: checkoutApi.addressFlow })
  const m = useMutate(() => checkoutApi.provisionAddressFlow(), { success: "Address form created and published", invalidate: [["checkout", "address-flow"]] })
  const d = q.data
  const state = d?.published ? "published" : d?.exists ? "draft" : "missing"
  return (
    <Card>
      <CardHeader
        title="Address form"
        description="A WhatsApp Flow that collects the delivery address inside the chat, so customers never leave WhatsApp."
        action={d ? <StatusBadge status={state} /> : undefined}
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
              {d?.published ? (
                <>
                  <p className="font-medium">{t("{name} form is live", { name: d.name })}</p>
                  <p className="text-muted">{t("Flow ID")} {d.flow_id}</p>
                </>
              ) : d?.exists ? (
                <>
                  <p className="font-medium">{t("{name} form is waiting to be published", { name: d.name })}</p>
                  <p className="text-muted">{t("Publish it to use it at checkout. Until then customers type their address.")}</p>
                </>
              ) : (
                <>
                  <p className="font-medium">{t("No address form yet")}</p>
                  <p className="text-muted">{t("Create it once and checkout uses it for every order.")}</p>
                </>
              )}
            </div>
            {!d?.published && (
              <Button size="sm" loading={m.isPending} onClick={() => m.mutate()}>
                <Sparkles /> {d?.exists ? "Publish form" : "Create address form"}
              </Button>
            )}
          </div>
        )}
      </CardBody>
    </Card>
  )
}

/** Settings form values → `PUT /checkout/settings` body (numbers as numbers, empty as null). */
function toBody(v: Record<string, unknown>): Partial<CheckoutSettings> {
  const num = (x: unknown) => (x === "" || x === null || x === undefined ? null : Number(x))
  return {
    ...(v as Partial<CheckoutSettings>),
    cod_max_amount: num(v.cod_max_amount),
    payment_link_expiry_hours: num(v.payment_link_expiry_hours),
    address_bot_flow_id: (v.address_bot_flow_id as string) || null,
  }
}

export function CheckoutView() {
  const bots = useQuery({ queryKey: ["bot", "flows", "names"], queryFn: () => botApi.list({ per_page: 100 }) })
  const fields = useMemo<FieldDef[]>(
    () => [
      { name: "currency", label: "Store currency", type: "select", options: CURRENCY_OPTIONS, hint: "New products and orders use this currency.", full: true },
      { name: "online_enabled", label: "Accept online payments", type: "switch" },
      { name: "cod_enabled", label: "Accept cash on delivery", type: "switch" },
      {
        name: "online_payment_provider",
        label: "Collect online payments with",
        type: "select",
        options: [
          { value: "razorpay", label: "Razorpay" },
          { value: "creem", label: "Creem" },
        ],
        showWhen: (v) => !!v.online_enabled,
      },
      {
        name: "online_collection_method",
        label: "Send customers",
        type: "select",
        options: [
          { value: "payment_link", label: "A payment link" },
          { value: "qr_code", label: "A payment QR code" },
        ],
        showWhen: (v) => !!v.online_enabled,
      },
      { name: "auto_send_payment_link", label: "Send the payment request automatically after an order", type: "switch", full: true, showWhen: (v) => !!v.online_enabled },
      { name: "payment_link_expiry_hours", label: "Payment request expires after (hours)", type: "number", min: 0, max: 4320, hint: "Leave empty to use the provider's default.", showWhen: (v) => !!v.online_enabled },
      { name: "cod_confirmation_required", label: "Ask customers to confirm cash on delivery", type: "switch", showWhen: (v) => !!v.cod_enabled },
      { name: "cod_max_amount", label: "Cash on delivery limit", type: "number", min: 0, hint: "Orders above this must be paid online. Leave empty for no limit.", showWhen: (v) => !!v.cod_enabled },
      { name: "collect_address", label: "Ask for a delivery address", type: "switch", full: true },
      {
        name: "address_capture_method",
        label: "Collect the address with",
        type: "select",
        options: [
          { value: "whatsapp_flow", label: "The WhatsApp address form" },
          { value: "chatbot", label: "One of my chatbots" },
          { value: "text", label: "A text message reply" },
        ],
        showWhen: (v) => !!v.collect_address,
      },
      {
        name: "address_bot_flow_id",
        label: "Chatbot",
        type: "select",
        placeholder: bots.isLoading ? "Loading chatbots…" : "Choose a chatbot…",
        options: (bots.data?.items ?? []).filter((b) => b.trigger_type !== "phone_call").map((b) => ({ value: b.id, label: b.name })),
        showWhen: (v) => !!v.collect_address && v.address_capture_method === "chatbot",
      },
    ],
    [bots.isLoading, bots.data],
  )

  return (
    <>
      <PageHeader title="Checkout" description="How customers pay and share their address when they order in WhatsApp." />
      <CommerceNav />
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
        <SettingsFormCard
          title="Checkout settings"
          description="At least one payment method always stays on."
          queryKey={["checkout", "settings"]}
          load={() => checkoutApi.settings().then((s) => ({ ...s }) as Record<string, unknown>)}
          save={(v) => checkoutApi.updateSettings(toBody(v))}
          fields={fields}
          successMessage="Checkout settings saved"
        />
        <AddressFlowCard />
      </div>
    </>
  )
}
