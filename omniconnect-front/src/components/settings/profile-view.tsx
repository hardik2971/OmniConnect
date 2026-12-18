"use client"

import { useRef, useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { useForm } from "react-hook-form"
import { zodResolver } from "@hookform/resolvers/zod"
import { z } from "zod"
import { Camera, KeyRound, Mail, Save, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input, Select } from "@/components/ui/input"
import { chooseLanguage } from "@/components/layout/language-menu"
import { Badge } from "@/components/ui/badge"
import { PageHeader } from "@/components/shared/page-header"
import { ChangeEmailDialog } from "@/components/settings/change-email-dialog"
import { authApi } from "@/api/auth.api"
import { usersApi } from "@/api/settings.api"
import { ApiError, errorMessage } from "@/lib/http"
import { LANGUAGES, useI18n, useT, type Language } from "@/lib/i18n"
import { ROLE_LABELS } from "@/lib/rbac"
import { useAuthStore } from "@/store/auth-store"

const profileSchema = z.object({
  name: z.string().min(2, "Enter your full name").max(100),
  phone: z
    .string()
    .max(20, "Use at most 20 characters")
    .regex(/^[0-9+\-\s()]*$/,"Use digits, spaces, +, - or brackets only")
    .optional(),
})

const passwordSchema = z
  .object({
    current_password: z.string().min(1, "Enter your current password"),
    password: z.string().min(8, "Use at least 8 characters"),
    password_confirmation: z.string(),
  })
  .refine((v) => v.password === v.password_confirmation, { path: ["password_confirmation"], message: "Passwords don't match" })

export function ProfileView() {
  const t = useT()
  const user = useAuthStore((s) => s.user)
  const roles = useAuthStore((s) => s.roles)
  const updateUser = useAuthStore((s) => s.updateUser)
  const language = useI18n((s) => s.language)
  const fileRef = useRef<HTMLInputElement>(null)
  const [uploading, setUploading] = useState(false)
  const [changingEmail, setChangingEmail] = useState(false)
  const qc = useQueryClient()
  // Own profile from the self-service endpoint (works for every role).
  const me = useQuery({ queryKey: ["users", "me"], queryFn: usersApi.me })

  const profile = useForm<z.infer<typeof profileSchema>>({
    resolver: zodResolver(profileSchema),
    values: { name: me.data?.name ?? user?.name ?? "", phone: me.data?.phone ?? user?.phone ?? "" },
  })
  const pw = useForm<z.infer<typeof passwordSchema>>({
    resolver: zodResolver(passwordSchema),
    defaultValues: { current_password: "", password: "", password_confirmation: "" },
  })

  const saveProfile = profile.handleSubmit(async (v) => {
    if (!user) return
    try {
      const updated = await usersApi.updateMe({ name: v.name.trim(), phone: v.phone?.trim() || null })
      updateUser({ name: updated?.name ?? v.name, phone: updated?.phone ?? (v.phone || null) })
      qc.setQueryData(["users", "me"], updated)
      toast.success(t("Profile saved"))
      profile.reset(v)
    } catch (e) {
      toast.error(errorMessage(e))
    }
  })

  const savePassword = pw.handleSubmit(async (v) => {
    try {
      await authApi.changePassword(v)
      toast.success(t("Password changed"))
      pw.reset()
    } catch (e) {
      if (e instanceof ApiError && e.errors) {
        for (const [k, msgs] of Object.entries(e.errors)) pw.setError(k as keyof z.infer<typeof passwordSchema>, { message: msgs[0] })
      } else toast.error(errorMessage(e))
    }
  })

  const upload = async (file?: File) => {
    if (!file) return
    if (!file.type.startsWith("image/")) return toast.error(t("Choose an image file"))
    setUploading(true)
    try {
      const res = await usersApi.uploadPicture(file)
      updateUser({ avatar_url: res.url })
      qc.invalidateQueries({ queryKey: ["users", "me"] })
      toast.success(t("Photo updated"))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setUploading(false)
      if (fileRef.current) fileRef.current.value = ""
    }
  }

  const removePhoto = async () => {
    try {
      await usersApi.removePicture()
      updateUser({ avatar_url: null, profile_picture: null })
      qc.invalidateQueries({ queryKey: ["users", "me"] })
      toast.success(t("Photo removed"))
    } catch (e) {
      toast.error(errorMessage(e))
    }
  }

  const photo = user?.avatar_url ?? user?.profile_picture

  return (
    <>
      <PageHeader title="Profile" description="How you appear to teammates and customers." />
      <div className="space-y-5">
        <Card>
          <CardBody className="flex flex-col gap-5 sm:flex-row sm:items-center">
            <div className="relative">
              <Avatar name={user?.name} src={photo} size={76} />
              <button
                onClick={() => fileRef.current?.click()}
                aria-label={t("Change photo")}
                className="absolute -bottom-1 -right-1 flex size-8 items-center justify-center rounded-full border-2 border-surface bg-primary text-primary-fg shadow-lift transition-transform hover:scale-105"
              >
                <Camera className="size-4" />
              </button>
              <input ref={fileRef} type="file" accept="image/png,image/jpeg,image/webp" hidden onChange={(e) => upload(e.target.files?.[0])} />
            </div>
            <div className="min-w-0 flex-1">
              <p className="font-display text-xl font-semibold">{user?.name ?? t("Your profile")}</p>
              <p className="text-sm text-muted">{user?.email}</p>
              <div className="mt-2 flex flex-wrap gap-1.5">
                {roles.map((r) => (
                  <Badge key={r} tone="primary">
                    {ROLE_LABELS[r] ? t(ROLE_LABELS[r]) : r}
                  </Badge>
                ))}
              </div>
            </div>
            <div className="flex gap-2">
              <Button variant="outline" size="sm" loading={uploading} onClick={() => fileRef.current?.click()}>
                Upload photo
              </Button>
              {photo && (
                <Button variant="ghost" size="sm" onClick={removePhoto}>
                  <Trash2 /> Remove
                </Button>
              )}
            </div>
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Personal details" />
          <CardBody>
            <form onSubmit={saveProfile} className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Full name" htmlFor="name" error={profile.formState.errors.name?.message}>
                <Input id="name" {...profile.register("name")} />
              </Field>
              <Field label="Email" hint="You sign in with this address.">
                <div className="flex gap-2">
                  <Input value={user?.email ?? ""} disabled className="min-w-0 flex-1" />
                  <Button type="button" variant="outline" onClick={() => setChangingEmail(true)}>
                    <Mail /> Change
                  </Button>
                </div>
              </Field>
              <Field label="Phone" htmlFor="phone" error={profile.formState.errors.phone?.message}>
                <Input id="phone" type="tel" {...profile.register("phone")} />
              </Field>
              <div className="flex items-end justify-end sm:col-span-2">
                <Button type="submit" loading={profile.formState.isSubmitting} disabled={!profile.formState.isDirty}>
                  <Save /> Save changes
                </Button>
              </div>
            </form>
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Language" description="Menus, buttons and headings. Some longer texts are still in English." />
          <CardBody>
            <Field label="Interface language" htmlFor="language" className="max-w-xs">
              <Select id="language" value={language} onChange={(e) => void chooseLanguage(e.target.value as Language)}>
                {Object.entries(LANGUAGES).map(([value, label]) => (
                  <option key={value} value={value} lang={value}>
                    {label}
                  </option>
                ))}
              </Select>
            </Field>
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Password" description="Use 8 or more characters you don't use elsewhere." />
          <CardBody>
            <form onSubmit={savePassword} className="grid grid-cols-1 gap-4 sm:grid-cols-3">
              <Field label="Current password" htmlFor="cur" error={pw.formState.errors.current_password?.message}>
                <Input id="cur" type="password" autoComplete="current-password" {...pw.register("current_password")} />
              </Field>
              <Field label="New password" htmlFor="new" error={pw.formState.errors.password?.message}>
                <Input id="new" type="password" autoComplete="new-password" {...pw.register("password")} />
              </Field>
              <Field label="Confirm new password" htmlFor="conf" error={pw.formState.errors.password_confirmation?.message}>
                <Input id="conf" type="password" autoComplete="new-password" {...pw.register("password_confirmation")} />
              </Field>
              <div className="flex justify-end sm:col-span-3">
                <Button type="submit" variant="outline" loading={pw.formState.isSubmitting}>
                  <KeyRound /> Change password
                </Button>
              </div>
            </form>
          </CardBody>
        </Card>
      </div>
      <ChangeEmailDialog open={changingEmail} onClose={() => setChangingEmail(false)} />
    </>
  )
}
