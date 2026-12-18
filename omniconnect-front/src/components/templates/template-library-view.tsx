"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { Download, PenLine, Plus, Search } from "lucide-react"
import { messageTemplatesApi, templateCatalogApi } from "@/api/templates.api"
import { Button, buttonClass } from "@/components/ui/button"
import { Badge } from "@/components/ui/badge"
import { Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { Dialog } from "@/components/ui/dialog"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { CampaignsNav } from "@/components/campaigns/campaigns-nav"
import { WhatsAppPreview, WaText } from "@/components/templates/whatsapp-preview"
import { useDebounce } from "@/hooks/use-debounce"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"
import { cn, humanize } from "@/lib/utils"
import type { CatalogTemplate } from "@/types/models"

export function TemplateLibraryView() {
  const router = useRouter()
  const t = useT()
  const [industry, setIndustry] = useState("")
  const [category, setCategory] = useState("")
  const [search, setSearch] = useState("")
  const [preview, setPreview] = useState<CatalogTemplate | null>(null)
  const s = useDebounce(search, 300)
  const industries = useQuery({ queryKey: ["template-catalog", "industries"], queryFn: templateCatalogApi.industries })
  const q = useQuery({
    queryKey: ["template-catalog", industry, category, s],
    queryFn: () => templateCatalogApi.list({ industry: industry || undefined, category: category || undefined, search: s || undefined, per_page: 60 }),
  })
  const use = useMutate((t: CatalogTemplate) => messageTemplatesApi.import({ catalog_template_id: t.id }), {
    success: "Template submitted to Meta for approval",
    invalidate: [["templates"]],
    onSuccess: () => router.push("/campaigns/templates/your"),
  })

  const industryList = (industries.data ?? []).map((i) => (typeof i === "string" ? { id: i, name: i } : i))

  return (
    <>
      <PageHeader
        title="Template library"
        description="Pre-written templates that follow WhatsApp's rules. Use one as-is or make it yours."
        actions={
          <Link href="/campaigns/templates/new" className={buttonClass("primary")}>
            <Plus /> <T>Write your own</T>
          </Link>
        }
      >
        <CampaignsNav />
      </PageHeader>
      <div className="mb-5 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
        <div className="w-full lg:max-w-xs">
          <Input icon={<Search />} placeholder="Search the library" value={search} onChange={(e) => setSearch(e.target.value)} />
        </div>
        <Tabs
          size="sm"
          value={category}
          onChange={setCategory}
          items={[
            { value: "", label: "All" },
            { value: "MARKETING", label: "Marketing" },
            { value: "UTILITY", label: "Utility" },
            { value: "AUTHENTICATION", label: "Authentication" },
          ]}
        />
      </div>
      {industryList.length > 0 && (
        <div className="scrollbar-thin mb-5 flex gap-2 overflow-x-auto pb-1">
          {[{ id: "", name: "All industries" }, ...industryList].map((i) => (
            <button
              key={i.id}
              onClick={() => setIndustry(i.id)}
              className={cn(
                "shrink-0 rounded-full border px-3 py-1 text-[13px] transition-colors",
                industry === i.id ? "border-lagoon bg-lagoon text-white" : "border-border text-muted hover:text-fg",
              )}
            >
              {i.id ? humanize(i.name) : t("All industries")}
            </button>
          ))}
        </div>
      )}
      {q.isLoading ? (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {Array.from({ length: 6 }).map((_, i) => (
            <Skeleton key={i} className="h-56 rounded-[var(--radius-lg)]" />
          ))}
        </div>
      ) : q.error ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : !q.data?.items.length ? (
        <EmptyState title="No templates match" description="Try another industry or clear the search." />
      ) : (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {q.data.items.map((tpl, i) => {
            const body = tpl.components.find((c) => c.type === "BODY")?.text ?? ""
            return (
              <motion.article
                key={tpl.id}
                initial={{ opacity: 0, y: 12 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ delay: Math.min(i * 0.04, 0.4) }}
                whileHover={{ y: -3 }}
                className="group flex flex-col rounded-[var(--radius-lg)] border border-border bg-surface p-4 shadow-soft hover:shadow-lift"
              >
                <div className="mb-3 flex items-center justify-between gap-2">
                  <h3 className="truncate font-sans text-sm font-semibold">{humanize(tpl.name)}</h3>
                  {tpl.category && <Badge tone="accent">{tpl.category.toLowerCase()}</Badge>}
                </div>
                <button onClick={() => setPreview(tpl)} className="chat-wall mb-4 flex-1 rounded-xl p-3 text-left">
                  <span className="block rounded-lg rounded-tl-sm bg-bubble-in p-2.5 text-[13px] leading-snug shadow-soft line-clamp-5">
                    <WaText text={body} />
                  </span>
                </button>
                <div className="flex gap-2">
                  <Button size="sm" className="flex-1" loading={use.isPending && use.variables?.id === tpl.id} onClick={() => use.mutate(tpl)}>
                    <Download /> Use template
                  </Button>
                  <Link href={`/campaigns/templates/new?from=${tpl.id}`} className={buttonClass("outline", "sm")} aria-label={t("Customise template")}>
                    <PenLine /> <T>Customise</T>
                  </Link>
                </div>
              </motion.article>
            )
          })}
        </div>
      )}
      <Dialog open={!!preview} onClose={() => setPreview(null)} title={humanize(preview?.name)} description={preview?.description} size="sm">
        {preview && <WhatsAppPreview components={preview.components} />}
      </Dialog>
    </>
  )
}
