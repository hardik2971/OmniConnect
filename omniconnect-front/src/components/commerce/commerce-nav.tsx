"use client"

import { SubNav } from "@/components/shared/sub-nav"

const ITEMS = [
  { label: "Catalog", href: "/commerce/catalog" },
  { label: "All orders", href: "/commerce/all-orders" },
  { label: "Orders", href: "/commerce/orders" },
  { label: "Order automations", href: "/commerce/order-automations" },
  { label: "Checkout", href: "/commerce/checkout" },
  { label: "Payments", href: "/commerce/payments" },
  { label: "Discounts", href: "/commerce/discounts" },
  { label: "WooCommerce", href: "/commerce/woocommerce" },
  { label: "Shopify store", href: "/commerce/shopify" },
  { label: "Shopify orders", href: "/commerce/shopify-orders" },
  { label: "Abandoned carts", href: "/commerce/abandoned-carts" },
  { label: "Storefront", href: "/commerce/storefront" },
]

export function CommerceNav() {
  return <SubNav items={ITEMS} className="mb-6" />
}

export const PAYMENT_ITEMS = [
  { label: "Overview", href: "/commerce/payments" },
  { label: "Payment links", href: "/commerce/payments/links" },
  { label: "QR codes", href: "/commerce/payments/qr-codes" },
  { label: "Transactions", href: "/commerce/payments/transactions" },
]
