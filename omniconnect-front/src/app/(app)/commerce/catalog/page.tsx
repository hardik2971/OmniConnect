import type { Metadata } from "next"
import { CatalogView } from "@/components/commerce/catalog-view"

export const metadata: Metadata = { title: "Catalog" }

export default function Page() {
  return <CatalogView />
}
