"use client"

import Link from "next/link"
import { useRouter } from "next/navigation"
import { MoreHorizontal, Pencil, Plus, Trash2 } from "lucide-react"
import { emailTemplatesApi, type EmailTemplate } from "@/api/email.api"
import { Badge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Menu } from "@/components/ui/menu"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { CampaignsNav } from "@/components/campaigns/campaigns-nav"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"
import { timeAgo } from "@/lib/utils"

/** Emails built from blocks, for email chats (and later email campaigns). */
export function EmailTemplatesView() {
  const router = useRouter()
  const t = useT()
  const list = useList<EmailTemplate>(["email-templates"], (p) => emailTemplatesApi.list(p))
  const remove = useMutate((id: string) => emailTemplatesApi.remove(id), { success: "Email template deleted", invalidate: [["email-templates"]] })
  const edit = (r: EmailTemplate) => router.push(`/campaigns/templates/email/edit?id=${r.id}`)
  return (
    <>
      <PageHeader
        title="Email templates"
        description="Emails built from blocks, with merge tags filled in for each customer. Send them from an email chat."
        actions={
          <Link href="/campaigns/templates/email/edit" className={buttonClass("primary")}>
            <Plus /> <T>New email template</T>
          </Link>
        }
      >
        <CampaignsNav />
      </PageHeader>
      <DataTable<EmailTemplate>
        rows={list.items}
        rowKey={(r) => r.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search email templates"
        onRowClick={edit}
        empty={{
          title: "No email templates yet",
          description: "Add a title, text, a picture and a button. Merge tags such as {{first_name}} are filled in for each customer.",
          action: (
            <Link href="/campaigns/templates/email/edit" className={buttonClass("primary", "sm")}>
              <T>New email template</T>
            </Link>
          ),
        }}
        columns={[
          {
            key: "name",
            header: "Template",
            cell: (r) => (
              <span>
                <span className="block font-medium">{r.name}</span>
                <span className="block max-w-sm truncate text-xs text-muted">{r.subject}</span>
              </span>
            ),
          },
          { key: "category", header: "Category", hideOnMobile: true, cell: (r) => (r.category ? <Badge tone="accent">{r.category}</Badge> : <span className="text-muted">—</span>) },
          { key: "blocks", header: "Blocks", hideOnMobile: true, cell: (r) => <span className="text-muted tabular-nums">{r.block_count}</span> },
          { key: "updated_at", header: "Changed", hideOnMobile: true, cell: (r) => <span className="text-muted">{timeAgo(r.updated_at)}</span> },
          {
            key: "__a",
            header: <span className="sr-only">Actions</span>,
            className: "w-12",
            cell: (r) => (
              <div onClick={(e) => e.stopPropagation()}>
                <Menu
                  trigger={(p) => (
                    <Button variant="ghost" size="icon-sm" aria-label="Template actions" {...p}>
                      <MoreHorizontal />
                    </Button>
                  )}
                  items={[
                    { label: "Edit", icon: <Pencil />, onSelect: () => edit(r) },
                    {
                      label: "Delete",
                      icon: <Trash2 />,
                      danger: true,
                      onSelect: async () => {
                        if (await confirm({ title: t("Delete {name}?", { name: r.name }), description: "Emails already sent keep their content.", danger: true, confirmLabel: "Delete" })) remove.mutate(r.id)
                      },
                    },
                  ]}
                />
              </div>
            ),
          },
        ]}
      />
    </>
  )
}
