const options = (o: Record<string, string>) => Object.entries(o).map(([value, label]) => ({ value, label }))

/** Same values as `WorkspaceController` in the API. */
export const WORKSPACE_CATEGORIES = options({
  technology: "Technology", marketing: "Marketing", ecommerce: "Online store", real_estate: "Real estate",
  healthcare: "Healthcare", finance: "Finance", education: "Education", other: "Something else",
})
export const TEAM_SIZES = options({ "1": "Just me", "2-10": "2 to 10", "11-50": "11 to 50", "51-200": "51 to 200", "201-500": "201 to 500", "500+": "More than 500" })
export const WORKSPACE_CURRENCIES = options({
  INR: "Indian rupee (INR)", USD: "US dollar (USD)", EUR: "Euro (EUR)", GBP: "British pound (GBP)", AED: "UAE dirham (AED)", AUD: "Australian dollar (AUD)",
  BRL: "Brazilian real (BRL)", CAD: "Canadian dollar (CAD)", SAR: "Saudi riyal (SAR)", SGD: "Singapore dollar (SGD)", ZAR: "South African rand (ZAR)",
})
