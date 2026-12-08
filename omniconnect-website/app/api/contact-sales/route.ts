import { contactSalesSchema } from "@/lib/schemas";
import { handleLead } from "@/lib/leads";

export async function POST(req: Request) {
  return handleLead(req, contactSalesSchema, "contact-sales");
}
