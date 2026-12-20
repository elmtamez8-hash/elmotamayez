import { userMessage, UNKNOWN_MESSAGE } from "./errors";
import {
  WORKSPACE_HEADER,
  expectedWorkspace,
  isWorkspaceChanged,
  reloadForWorkspaceChange,
} from "./workspace-guard";

import type {
  ParentRegistration,
  StudentRegistration,
  TeacherApplication,
  TeacherRegistration,
  User,
} from "@/lib/types";

const API_BASE = "/api/v1";

const TOKEN_KEY = "auth_token";
const SESSION_KEY = "auth_session";
const DEVICE_KEY = "device_id";

function getToken(): string | null {
  if (typeof window === "undefined") return null;
  return localStorage.getItem(TOKEN_KEY);
}

/**
 * A stable id for this browser, kept only here.
 *
 * The device limit counts devices, and the server derives one from this header
 * plus the user agent. Without it two people sharing an account from the same
 * phone model look like one machine — which is the one case the limit exists
 * for. It identifies a browser, not a person: it is random, per-origin, and
 * survives nothing but this profile.
 */
function deviceId(): string | null {
  if (typeof window === "undefined") return null;

  let id = localStorage.getItem(DEVICE_KEY);

  if (id === null) {
    // randomUUID needs a secure context; plain http on a LAN is a normal way to
    // test on a real phone, so fall back rather than throw there.
    id =
      typeof crypto.randomUUID === "function"
        ? crypto.randomUUID()
        : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;

    localStorage.setItem(DEVICE_KEY, id);
  }

  return id;
}

/** Whether a session exists at all. Public pages need this much and no more —
 * they are not wrapped in AuthProvider, and pulling it in for one form would put
 * an /auth/me request on every crawlable page. */
export function hasAuthToken(): boolean {
  return getToken() !== null;
}

export function setToken(token: string): void {
  localStorage.setItem(TOKEN_KEY, token);
}

export function clearToken(): void {
  localStorage.removeItem(TOKEN_KEY);
  localStorage.removeItem(SESSION_KEY);
}

/**
 * Remembered from sign-in so the client can ask *why* it was signed out.
 *
 * The question is only ever asked once the token is gone, so the uuid has to be
 * held from before that — there is nothing left afterwards to look it up with.
 */
export function setSessionUuid(uuid: string): void {
  localStorage.setItem(SESSION_KEY, uuid);
}

async function request<T>(
  path: string,
  options: RequestInit = {},
): Promise<T> {
  const token = getToken();
  const device = deviceId();
  const headers: Record<string, string> = {
    "Content-Type": "application/json",
    Accept: "application/json",
    ...options.headers as Record<string, string>,
  };

  if (token) {
    headers["Authorization"] = `Bearer ${token}`;
  }

  if (device) {
    headers["X-Device-Id"] = device;
  }

  // The workspace this page is drawing — see `workspace-guard.ts`.
  const workspace = expectedWorkspace();
  if (workspace !== null && token) {
    headers[WORKSPACE_HEADER] = workspace;
  }

  // Let the browser build the multipart Content-Type, boundary included.
  if (options.body instanceof FormData) {
    delete headers["Content-Type"];
  }

  const res = await fetch(`${API_BASE}${path}`, { ...options, headers });

  if (res.status === 204) return undefined as T;

  // Held a token and the server refuses it: this session was ended somewhere
  // else — another device signed in, a password changed, or the session was
  // ended from the devices list. Nothing the user did here caused it, so they
  // are told which of those it was rather than dropped on a blank login form.
  if (res.status === 401 && token !== null && !path.startsWith("/auth/login")) {
    await goToLoginWithReason();
  }

  if (!res.ok) {
    const body: unknown = await res.json().catch(() => null);

    // Another tab or device switched this account's workspace: what this page
    // shows is no longer what the server answers in. Reload — and keep the
    // caller waiting rather than flash an error the reload is about to replace.
    if (isWorkspaceChanged(res.status, body) && reloadForWorkspaceChange()) {
      return new Promise<T>(() => {});
    }

    throw new ApiError(bodyMessage(body) ?? `Request failed (${res.status})`, res.status, body);
  }

  const json = await res.json();

  // The API disables resource wrapping (JsonResource::withoutWrapping), so list
  // endpoints return a bare array while the pages expect { data: [...] }.
  return Array.isArray(json) ? ({ data: json } as T) : json;
}

/**
 * A signed URL the server minted arrives ABSOLUTE (`https://host/api/v1/…?signature=…`).
 * Only its path and query are kept, so the bearer token is never sent to whatever
 * host a payload names — and on this origin the path is the same request.
 */
function downloadTarget(path: string): string {
  if (/^https?:\/\//.test(path)) {
    const { pathname, search } = new URL(path);
    return pathname + search;
  }

  return `${API_BASE}${path}`;
}

/**
 * Fetch a file's bytes with the session's headers — the token, the device and the
 * workspace this page draws. The whiteboard reads every page image this way
 * (spec 039): an `<img src>` cannot carry the `Authorization` header either.
 *
 * Resolves `null` only when a workspace switch is already reloading the page.
 */
function fileHeaders(): Record<string, string> {
  const token = getToken();
  const device = deviceId();
  const headers: Record<string, string> = { Accept: "*/*" };

  if (token) headers["Authorization"] = `Bearer ${token}`;
  if (device) headers["X-Device-Id"] = device;

  const workspace = expectedWorkspace();
  if (workspace !== null && token) headers[WORKSPACE_HEADER] = workspace;

  return headers;
}

/**
 * Where a file lives and the headers to ask for it with — for a reader that
 * fetches the file itself in ranges (PDF.js, spec 041), which `blob()` cannot
 * serve without downloading the whole of it first.
 */
function fileSource(path: string): { url: string; httpHeaders: Record<string, string> } {
  return { url: downloadTarget(path), httpHeaders: fileHeaders() };
}

async function blob(path: string): Promise<Blob | null> {
  const res = await fetch(downloadTarget(path), { headers: fileHeaders() });

  if (!res.ok) {
    const body: unknown =
      res.status === 409 ? await res.json().catch(() => null) : null;

    if (isWorkspaceChanged(res.status, body) && reloadForWorkspaceChange()) return null;

    throw new ApiError(`Request failed (${res.status})`, res.status, null);
  }

  return res.blob();
}

/**
 * Fetch a file and hand it to the browser's downloader.
 *
 * A plain `<a href>` cannot be used for these: the token lives in localStorage
 * and goes out as an `Authorization` header, which an anchor never sends — the
 * link would simply 401. So the file is fetched like any other request and
 * turned into a blob URL, revoked immediately after the click it triggers.
 */
async function download(path: string, filename: string): Promise<void> {
  const file = await blob(path);
  if (file === null) return;

  const url = URL.createObjectURL(file);
  const link = document.createElement("a");

  link.href = url;
  link.download = filename;
  link.click();

  URL.revokeObjectURL(url);
}

/**
 * Clear the dead token and send the user to sign in, saying why.
 *
 * The reason comes from an unauthenticated endpoint on purpose: by the time it
 * is asked, there is no token left to authenticate with. It answers two fields
 * and nothing else, so this leaks no more than the uuid the client already had.
 */
async function goToLoginWithReason(): Promise<void> {
  const session = localStorage.getItem(SESSION_KEY);
  clearToken();

  let reason: string | null = null;

  if (session !== null) {
    reason = await fetch(`${API_BASE}/auth/sessions/${session}/end-reason`, {
      headers: { Accept: "application/json" },
    })
      .then((res) => (res.ok ? (res.json() as Promise<{ reason: string | null }>) : null))
      .then((body) => body?.reason ?? null)
      // A reason we could not fetch is not worth failing the sign-out over.
      .catch(() => null);
  }

  if (window.location.pathname === "/login") return;

  window.location.replace(reason === null ? "/login" : `/login?ended=${reason}`);
}

/**
 * A failed request. Always an Error subclass — throwing the raw JSON body made
 * React's overlay render "[object Object]" with no clue what broke.
 */
export class ApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly body: unknown,
  ) {
    super(message);
    this.name = "ApiError";
  }
}

function bodyMessage(body: unknown): string | null {
  if (typeof body === "object" && body !== null && "message" in body) {
    const message = (body as { message: unknown }).message;
    if (typeof message === "string" && message !== "") return message;
  }
  return null;
}

/**
 * Laravel's 422 body, flattened to one message per field.
 *
 * Only the first message per field is kept: a form shows one line under each
 * input, and stacking three there turns a fixable mistake into a wall of text.
 */
export function fieldErrors(err: unknown): Record<string, string> {
  if (!(err instanceof ApiError) || err.status !== 422) return {};

  const body = err.body;
  if (typeof body !== "object" || body === null || !("errors" in body)) return {};

  const errors = (body as { errors: unknown }).errors;
  if (typeof errors !== "object" || errors === null) return {};

  const flat: Record<string, string> = {};
  for (const [field, messages] of Object.entries(errors)) {
    if (Array.isArray(messages) && typeof messages[0] === "string") {
      flat[field] = messages[0];
    }
  }
  return flat;
}

/**
 * A user-facing message for a failed request.
 *
 * Only 422 bodies are echoed: those are validation messages, translated at their
 * source in `backend/lang/ar/`. Every other status goes through the Arabic table
 * in `errors.ts` — the framework's own strings ("Too Many Attempts.", "Server
 * Error") are English and reach the screen otherwise, which FR-017 forbids.
 *
 * `fallback` is used only when the status maps to nothing more specific.
 */
export function errorMessage(err: unknown, fallback: string): string {
  if (err instanceof ApiError && err.status === 422 && err.message !== "") {
    return err.message;
  }

  const mapped = userMessage(err);
  return mapped === UNKNOWN_MESSAGE ? fallback : mapped;
}

/**
 * Send OUR upload URLs through the Next rewrite; leave a provider's alone.
 *
 * ⚠️ THE LOCAL PROVIDER'S TICKET IS AN ABSOLUTE `http://localhost:8000/...`, and
 * fetching it from the browser answers **419**. The whole frontend reaches the
 * API through the same-origin rewrite; an absolute URL steps outside it, the
 * request stops matching what `statefulApi()` expects, and CSRF refuses it. It
 * cost a «حدث خطأ غير متوقّع» on a picture that had uploaded fine by `curl` —
 * because `curl` sends no cookies and no `Origin`, so the one client that proved
 * the endpoint was the one client that could not reproduce the fault.
 *
 * ⚠️ AND IT IS CONDITIONAL, NOT A BLANKET STRIP. A commercial provider signs a
 * genuinely remote URL — that is the entire point of `SC-001`, zero video
 * bandwidth through our own server — and rewriting it to a local path would send
 * the bytes to a route that does not exist. Only a URL whose path is already
 * ours is folded back onto this origin.
 */
export function sameOriginIfOurs(url: string): string {
  try {
    const parsed = new URL(url, window.location.origin);

    return parsed.pathname.startsWith("/api/") ? parsed.pathname + parsed.search : url;
  } catch {
    return url;
  }
}

/** PUT a file to the URL an upload ticket named — signed, so no session headers. */
export async function uploadToTicket(upload: { url: string; method: string; headers: Record<string, string> }, file: Blob): Promise<void> {
  const response = await fetch(sameOriginIfOurs(upload.url), {
    method: upload.method,
    headers: { ...upload.headers, "Content-Type": file.type || "application/octet-stream" },
    body: file,
  });

  if (!response.ok) throw new Error("upload-failed");
}

/** What a completed sign-in hands back, whichever door it came through. */
export type SignedIn = { user: User; token: string; session_uuid: string };

export const api = {
  get: <T>(path: string) => request<T>(path, { method: "GET" }),
  upload: <T>(path: string, form: FormData) =>
    request<T>(path, { method: "POST", body: form }),
  post: <T>(path: string, data?: unknown) =>
    request<T>(path, { method: "POST", body: data ? JSON.stringify(data) : undefined }),
  /**
   * A POST the server may safely see twice.
   *
   * `Idempotent` middleware returns early when the header is absent, so a route
   * carrying `idempotent` is only protected by the CALLER sending this — the
   * middleware alone reads as a guard and is not one.
   */
  postIdempotent: <T>(path: string, data: unknown, idempotencyKey: string) =>
    request<T>(path, {
      method: "POST",
      body: JSON.stringify(data),
      headers: { "Idempotency-Key": idempotencyKey },
    }),
  put: <T>(path: string, data?: unknown) =>
    request<T>(path, { method: "PUT", body: data ? JSON.stringify(data) : undefined }),
  patch: <T>(path: string, data?: unknown) =>
    request<T>(path, { method: "PATCH", body: data ? JSON.stringify(data) : undefined }),
  // A body on DELETE is unusual but not wrong, and turning off a second factor
  // has to carry the password and code that authorise it.
  delete: <T>(path: string, data?: unknown) =>
    request<T>(path, { method: "DELETE", body: data ? JSON.stringify(data) : undefined }),
  /**
   * A DELETE that must outlive the page — the whiteboard releasing its edit lock
   * as the tab closes. `keepalive` keeps the request alive after unload (bodies
   * up to 64 KB), and unlike `navigator.sendBeacon` it carries the bearer header.
   */
  deleteKeepalive: <T>(path: string, data?: unknown) =>
    request<T>(path, { method: "DELETE", keepalive: true, body: data ? JSON.stringify(data) : undefined }),
  /** The same, for the whiteboard's last save as the tab closes. The caller keeps the body under 64 KB. */
  putKeepalive: <T>(path: string, data: unknown) =>
    request<T>(path, { method: "PUT", keepalive: true, body: JSON.stringify(data) }),
  /** And for the last minute of a lesson watched before the tab closed (spec 042). */
  postKeepalive: <T>(path: string, data: unknown) =>
    request<T>(path, { method: "POST", keepalive: true, body: JSON.stringify(data) }),
  blob,
  fileSource,
  download,
};

export const auth = {
  // A correct password on a two-factor account returns a challenge and no
  // token — so the caller must narrow before reaching for one.
  login: (email: string, password: string) =>
    api.post<SignedIn | { two_factor: true; challenge: string }>("/auth/login", {
      email,
      password,
    }),
  register: (data: { first_name: string; last_name?: string; email: string; password: string; password_confirmation: string; invitation?: string; terms_accepted: boolean }) =>
    api.post<User>("/auth/register", data),
  registerStudent: (data: StudentRegistration, idempotencyKey: string) =>
    request<{ user: User; token: string; session_uuid: string }>("/auth/register/student", {
      method: "POST",
      body: JSON.stringify(data),
      headers: { "Idempotency-Key": idempotencyKey },
    }),
  registerParent: (data: ParentRegistration, idempotencyKey: string) =>
    request<{ user: User; token: string; session_uuid: string }>("/auth/register/parent", {
      method: "POST",
      body: JSON.stringify(data),
      headers: { "Idempotency-Key": idempotencyKey },
    }),
  registerTeacher: (data: TeacherRegistration, idempotencyKey: string) =>
    request<{
      application: TeacherApplication;
      token: string | null;
      // The sign-in session behind the token — kept so a later eviction can
      // be explained (`/login?ended=…`), exactly as for a student's signup.
      session_uuid: string | null;
    }>(
      "/auth/register/teacher/step-1",
      {
        method: "POST",
        body: JSON.stringify(data),
        headers: { "Idempotency-Key": idempotencyKey },
      },
    ),
  logout: () => api.post("/auth/logout"),
  /** Accepts only a one-time code minted by a real `/admin` sign-out for this account. */
  panelSignOut: (code: string) => api.post("/auth/panel-signout", { code }),
  me: () => api.get<User>("/auth/me"),
  /**
   * The clock this account reads — every time the server prints (a reminder, a
   * cancellation, a private-session answer) is formatted on it. `onlyIfUnset`
   * is the sign-in stamp: it fills an empty column and never overwrites a zone
   * the person chose.
   */
  setTimezone: (timezone: string, source: "manual" | "browser" = "manual") =>
    api.put<User>("/me/timezone", { timezone, source }),
  // The same answer whether or not the address has an account — see
  // `AuthController::forgotPassword()`.
  forgotPassword: (email: string) =>
    api.post<{ message: string }>("/auth/forgot-password", { email }),
  resetPassword: (data: { email: string; token: string; password: string; password_confirmation: string }) =>
    api.post<{ message: string }>("/auth/reset-password", data),
};
