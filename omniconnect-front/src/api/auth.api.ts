import { http } from "@/lib/http"
import type { AuthPayload, Business, Me } from "@/types/models"

export interface LoginBody { email: string; password: string }
export interface RegisterBody { name: string; email: string; password: string; business_name: string; phone?: string }

export const authApi = {
  login: (body: LoginBody) => http.post<AuthPayload>("/auth/login", body),
  register: (body: RegisterBody) => http.post<AuthPayload>("/auth/register", body),
  me: () => http.get<Me>("/auth/me"),
  logout: () => http.post("/auth/logout"),
  verify2fa: (body: { code: string; challenge_token?: string; email?: string; method?: string }) =>
    http.post<AuthPayload>("/auth/verify-2fa", body),
  resend2faEmail: (body: { challenge_token?: string; email?: string }) => http.post("/auth/resend-2fa-email", body),
  loginOtpRequest: (body: { email?: string; phone?: string }) => http.post("/auth/login-otp-request", body),
  verifyOtpLogin: (body: { email?: string; phone?: string; otp: string }) => http.post<AuthPayload>("/auth/verify-otp-login", body),
  google: (body: { credential?: string; code?: string }) => http.post<AuthPayload>("/auth/google", body),
  facebook: (body: { access_token: string }) => http.post<AuthPayload>("/auth/facebook", body),
  apple: (body: { id_token: string; code?: string }) => http.post<AuthPayload>("/auth/apple", body),
  selectAccount: (body: { business_id: string; challenge_token?: string }) =>
    http.post<AuthPayload & { business: Business }>("/auth/select-account", body),
  resetPassword: (body: { email: string; otp?: string; password?: string; password_confirmation?: string }) =>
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
}

export const otpApi = {
  isEmailVerified: (email?: string) => http.get<{ verified: boolean }>("/otp/is-email-verified", { email }),
  send: (body: { email?: string; phone?: string; purpose?: string }) => http.post("/otp/send", body),
  verify: (body: { email?: string; phone?: string; otp: string; purpose?: string }) => http.post<{ verified: boolean }>("/otp/verify", body),
}

export const twoFactorApi = {
  status: () => http.get<{ enabled: boolean; method?: "email" | "totp" | null }>("/2fa/status"),
  sendEmailOtp: () => http.post("/2fa/send-email-otp"),
  preverifyEmail: (body: { code: string }) => http.post("/2fa/preverify-email", body),
  setupTotp: () => http.post<{ secret: string; otpauth_url: string; qr_code?: string }>("/2fa/setup-totp"),
  verifyTotp: (body: { code: string }) => http.post<{ recovery_codes?: string[] }>("/2fa/verify-totp", body),
  verifyEmailOtp: (body: { code: string }) => http.post("/2fa/verify-email-otp", body),
  disable: (body: { password?: string; code?: string }) => http.post("/2fa/disable", body),
}
