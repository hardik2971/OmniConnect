import { http } from "@/lib/http"
import type { AuthPayload, Business, Me, ServerFeatures } from "@/types/models"

export interface LoginBody { email: string; password: string }
export interface RegisterBody {
  name: string
  email: string
  password: string
  business_name: string
  phone_number?: string
  timezone?: string
  /** The 6-digit e-mail code; required when `AuthConfig.signup_email_otp` is on. */
  otp?: string
}

/** Public server capabilities (`GET /auth/config`; also `features` on every auth payload). */
export type AuthConfig = ServerFeatures

/** Shared by social sign-in: a new account gets this business name. */
interface SocialBody { business_name?: string; business_id?: string }

export const authApi = {
  config: () => http.get<AuthConfig>("/auth/config"),
  login: (body: LoginBody) => http.post<AuthPayload>("/auth/login", body),
  register: (body: RegisterBody) => http.post<AuthPayload>("/auth/register", body),
  /** Emails a password-reset code (always succeeds, so it never reveals whether the account exists). */
  requestPasswordReset: (body: { email: string }) => http.post("/otp/send", { ...body, purpose: "password_reset" }),
  /** Emails the sign-up verification code (409 when the e-mail already has an account). */
  sendSignupCode: (body: { email: string }) => http.post("/otp/send", { ...body, purpose: "email_verification" }),
  me: () => http.get<Me>("/auth/me"),
  logout: () => http.post("/auth/logout"),
  verify2fa: (body: { code?: string; recovery_code?: string; challenge_token?: string; email?: string; method?: string }) =>
    http.post<AuthPayload>("/auth/verify-2fa", body),
  resend2faEmail: (body: { challenge_token?: string; email?: string }) => http.post("/auth/resend-2fa-email", body),
  loginOtpRequest: (body: { email?: string; phone?: string }) => http.post("/auth/login-otp-request", body),
  verifyOtpLogin: (body: { email?: string; phone?: string; otp: string }) => http.post<AuthPayload>("/auth/verify-otp-login", body),
  google: (body: SocialBody & ({ credential: string } | { access_token: string })) => http.post<AuthPayload>("/auth/google", body),
  facebook: (body: SocialBody & { access_token: string }) => http.post<AuthPayload>("/auth/facebook", body),
  /** `id_token` from the Apple JS popup, or `ticket` from the `/auth/apple/callback` redirect. */
  apple: (body: SocialBody & ({ id_token: string } | { ticket: string }) & { name?: string }) => http.post<AuthPayload>("/auth/apple", body),
  /** Switches the signed-in user to another of their workspaces; the old token stops working. */
  selectAccount: (body: { business_id: string }) =>
    http.post<AuthPayload & { business: Business }>("/auth/select-account", body),
  /** Another workspace, owned by you; signs you in to it like `selectAccount`. */
  createAccount: (body: { name: string; business_category?: string | null; team_size?: string | null; timezone?: string }) =>
    http.post<AuthPayload & { business: Business }>("/auth/accounts", body),
  resetPassword: (body: { email: string; otp: string; password: string; password_confirmation: string }) =>
    http.post("/auth/reset-password", body),
  invitation: (token: string) =>
    http.get<{ email: string; business_name: string; inviter_name?: string; roles?: string[]; user_exists?: boolean }>(
      "/auth/invitation",
      { token },
    ),
  acceptInvitation: (body: { token: string; name?: string; password?: string }) =>
    http.post<AuthPayload>("/auth/invitation/accept", body),
  changePassword: (body: { current_password: string; password: string; password_confirmation: string }) =>
    http.put("/auth/change-password", body),
  /** Step 1 of changing the sign-in email: a code goes to the new address. */
  requestEmailChange: (body: { email: string; current_password: string }) => http.post<{ email: string }>("/auth/change-email", body),
  /** Step 2: the code from the new address; the email changes and the old address gets a notice. */
  confirmEmailChange: (body: { otp: string }) => http.post<{ email: string }>("/auth/change-email/confirm", body),
}

/** A device this person is signed in on (`GET /auth/sessions`). */
export interface DeviceSession {
  id: number
  is_current: boolean
  browser: string | null
  os: string | null
  ip_address: string | null
  business_name: string | null
  last_used_at: string | null
  created_at: string | null
}

export const sessionsApi = {
  list: () => http.get<DeviceSession[]>("/auth/sessions"),
  revoke: (id: number) => http.delete(`/auth/sessions/${id}`),
  revokeOthers: () => http.post<{ revoked: number }>("/auth/sessions/revoke-others"),
}

export interface OnboardingState {
  onboarding_completed: boolean
  onboarding_completed_at: string | null
}

/** First-run onboarding of the active business (owner/administrator). */
export const onboardingApi = {
  get: () => http.get<OnboardingState>("/onboarding"),
  complete: () => http.post<OnboardingState>("/onboarding/complete"),
}

export const otpApi = {
  isEmailVerified: (email?: string) => http.get<{ verified: boolean }>("/otp/is-email-verified", { email }),
  send: (body: { email?: string; phone?: string; purpose?: string }) => http.post("/otp/send", body),
  verify: (body: { email?: string; phone?: string; otp: string; purpose?: string }) => http.post<{ verified: boolean }>("/otp/verify", body),
}

export const twoFactorApi = {
  status: () =>
    http.get<{ enabled: boolean; method?: "email" | "totp" | null; recovery_codes_remaining?: number }>("/2fa/status"),
  sendEmailOtp: () => http.post("/2fa/send-email-otp"),
  preverifyEmail: (body: { code: string }) => http.post("/2fa/preverify-email", body),
  setupTotp: () => http.post<{ secret: string; otpauth_url: string; qr_code?: string }>("/2fa/setup-totp"),
  verifyTotp: (body: { code: string }) => http.post<{ recovery_codes?: string[] }>("/2fa/verify-totp", body),
  verifyEmailOtp: (body: { code: string }) => http.post<{ recovery_codes?: string[] }>("/2fa/verify-email-otp", body),
  /** `code`: a current 6-digit code (email OTP from sendEmailOtp, or authenticator) or a recovery code. */
  disable: (body: { code: string }) => http.post("/2fa/disable", body),
  regenerateRecoveryCodes: (body: { code: string }) => http.post<{ recovery_codes: string[] }>("/2fa/recovery-codes", body),
}
