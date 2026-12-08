import { Check, Minus } from "lucide-react";
import { comparison, plans, type ComparisonValue } from "@/content/plans";

function Cell({ v }: { v: ComparisonValue }) {
  if (v === true) return <Check className="mx-auto size-5 text-brand-500" aria-label="Included" />;
  if (v === false) return <Minus className="mx-auto size-5 text-ink/25" aria-label="Not included" />;
  return <span className="text-sm font-medium">{v}</span>;
}

export function ComparisonTable() {
  return (
    <>
    <p className="mb-3 text-sm text-muted md:hidden">Swipe the table sideways to see every plan.</p>
    <div tabIndex={0} role="region" aria-label="Plan comparison table" className="overflow-x-auto overscroll-x-contain rounded-[1.75rem] border border-line bg-white">
      <table className="w-full min-w-[640px] border-collapse text-left md:min-w-[720px]">
        <caption className="sr-only">Compare OmniConnect plans</caption>
        <thead className="sticky top-0">
          <tr className="border-b border-line">
            <th scope="col" className="sticky left-0 z-10 w-[9.5rem] bg-white p-4 text-sm font-semibold text-muted shadow-[1px_0_0_var(--color-line)] sm:p-5 md:static md:w-[34%] md:shadow-none">
              Features
            </th>
            {plans.map((p) => (
              <th key={p.id} scope="col" className={`p-4 text-center font-display text-base sm:p-5 sm:text-lg font-semibold ${p.highlight ? "bg-brand-50" : ""}`}>
                {p.name}
              </th>
            ))}
          </tr>
        </thead>
        {comparison.map((group) => (
          <tbody key={group.group}>
            <tr>
              <th colSpan={5} scope="colgroup" className="bg-paper p-0 text-sm font-semibold text-ink">
                <span className="sticky left-0 inline-block px-4 py-3 sm:px-5">{group.group}</span>
              </th>
            </tr>
            {group.rows.map((row) => (
              <tr key={row.label} className="border-t border-line/70">
                <th scope="row" className="sticky left-0 z-10 bg-white px-4 py-3.5 text-sm font-normal text-ink/85 shadow-[1px_0_0_var(--color-line)] sm:px-5 sm:text-[0.95rem] md:static md:shadow-none">
                  {row.label}
                </th>
                {row.values.map((v, i) => (
                  <td key={i} className={`px-3 py-3.5 text-center sm:px-5 ${plans[i].highlight ? "bg-brand-50/60" : ""}`}>
                    <Cell v={v} />
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        ))}
      </table>
    </div>
    </>
  );
}
