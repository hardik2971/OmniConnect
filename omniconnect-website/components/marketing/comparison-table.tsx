import { Check } from "lucide-react";
import { included, plan } from "@/content/plans";

/** Everything the single OmniConnect plan includes, grouped by area. */
export function ComparisonTable() {
  return (
    <div tabIndex={0} role="region" aria-label={`What the ${plan.name} plan includes`} className="overflow-x-auto overscroll-x-contain rounded-[1.75rem] border border-line bg-white">
      <table className="w-full min-w-[480px] border-collapse text-left">
        <caption className="sr-only">Everything included in the OmniConnect {plan.name} plan</caption>
        <thead>
          <tr className="border-b border-line">
            <th scope="col" className="p-4 text-sm font-semibold text-muted sm:p-5 md:w-[60%]">
              Features
            </th>
            <th scope="col" className="bg-brand-50 p-4 text-center font-display text-base font-semibold sm:p-5 sm:text-lg">
              {plan.name}
            </th>
          </tr>
        </thead>
        {included.map((group) => (
          <tbody key={group.group}>
            <tr>
              <th colSpan={2} scope="colgroup" className="bg-paper px-4 py-3 text-sm font-semibold text-ink sm:px-5">
                {group.group}
              </th>
            </tr>
            {group.rows.map((row) => (
              <tr key={row.label} className="border-t border-line/70">
                <th scope="row" className="px-4 py-3.5 text-sm font-normal text-ink/85 sm:px-5 sm:text-[0.95rem]">
                  {row.label}
                </th>
                <td className="bg-brand-50/60 px-3 py-3.5 text-center sm:px-5">
                  {row.value === true ? (
                    <Check className="mx-auto size-5 text-brand-500" aria-label="Included" />
                  ) : (
                    <span className="text-sm font-medium">{row.value}</span>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        ))}
      </table>
    </div>
  );
}
