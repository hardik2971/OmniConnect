import { contactsApi, type ContactBody } from "@/api/contacts.api"
import { confirm } from "@/components/shared/confirm"
import { ApiError } from "@/lib/http"
import { translate } from "@/lib/i18n"

/**
 * Saves a contact edit. A new number for someone with WhatsApp or SMS chats needs a yes first: the API answers 422 on
 * `confirm_number_change` with what will happen, we show it and send again with the confirmation.
 */
export async function saveContact(id: string, body: Partial<ContactBody>) {
  try {
    return await contactsApi.update(id, body)
  } catch (e) {
    const why = e instanceof ApiError ? e.errors?.confirm_number_change?.[0] : undefined
    if (!why) throw e
    const ok = await confirm({ title: translate("Change this contact's number?"), description: why, confirmLabel: translate("Change number") })
    if (!ok) throw new Error(translate("The number was not changed."))
    return contactsApi.update(id, { ...body, confirm_number_change: true })
  }
}
