import { NextResponse } from "next/server";
import { bookDemoSchema } from "@/lib/schemas";
import { handleLead } from "@/lib/leads";

const futureDemo = bookDemoSchema.refine(
  (d) => d.date >= new Date(Date.now() - 36 * 3600 * 1000).toISOString().slice(0, 10),
  { message: "Pick today or a future date", path: ["date"] },
);

export async function POST(req: Request) {
  return handleLead(req, futureDemo, "book-demo");
}

export function GET() {
  return NextResponse.json({ ok: false, message: "Use POST." }, { status: 405 });
}
