# MedLink API Documentation

## 1. Purpose and Scope

This document describes the APIs currently defined for the MedLink mobile application. It first explains the complete application flows and identifies the API used in each state. It then documents every API separately, including its possible screens, use cases, request, response, and success or failure states.

The mobile application uses stateless JSON APIs. Patient authentication is based on a short-lived Laravel Sanctum `access_token` and a longer-lived `refresh_token`.

## 2. General Authentication Rules

The `access_token` is sent with protected requests:

```
Authorization: Bearer <access_token>
Accept: application/json
```

Both tokens must be stored in platform secure storage. The `refresh_token` is sent only to `POST /api/auth/refresh`; it is not used for ordinary API calls and must never be logged.

The server is the authority for authentication, patient data, booking data, queue values, availability, and expected times. The mobile application displays server results and must not recreate these business rules locally.

## 3. General Mobile Flows

### 3.1 First-Time Patient Login

This flow is used when the application has no valid tokens and the patient needs to start or complete authentication.

| Step | Mobile state or screen | API | Expected action |
| --- | --- | --- | --- |
| 1 | App Start | None | Read tokens from secure storage |
| 2 | No valid session | None | Open Patient Login |
| 3 | Patient Login | `POST /api/patient/auth/request-otp` | Submit phone and full name |
| 4 | OTP Verification | None | Display the OTP input screen |
| 5 | OTP Verification | `POST /api/patient/auth/verify-otp` | Submit phone and OTP code |
| 6 | Authenticated state | None | Save access and refresh tokens securely |
| 7 | Session initialization | `GET /api/patient/me` | Validate the new session and load patient data |
| 8 | Home | Feature APIs | Load doctors, appointment, and other Home data when their contracts are available |

The client must navigate to Home only after the verification response contains the required tokens and those tokens have been stored successfully.

### 3.2 Existing Patient Opening the App

This flow is used when tokens already exist locally.

| Step | App state | API | Result |
| --- | --- | --- | --- |
| 1 | App Start | None | Read `access_token` and `refresh_token` |
| 2 | Session check | `GET /api/patient/me` | Validate the access token |
| 3A | Valid session | None | Open Home and retain the authenticated state |
| 3B | Expired access token | `POST /api/auth/refresh` | Request a new token pair |
| 4A | Refresh succeeds | `GET /api/patient/me` | Retry session validation once with the new token |
| 4B | Refresh fails | None | Delete tokens and open Login |

The presence of tokens in local storage does not by itself prove that the session is valid. The backend must confirm the session.

### 3.3 Requesting or Resending an OTP

The Login screen uses `POST /api/patient/auth/request-otp` after the patient submits the phone number and name. The OTP screen uses the same API when the patient selects **Resend Code**.

A successful request keeps the patient on the authentication flow and displays the OTP screen. A validation or rate-limit failure keeps the user on the current screen. The client must not generate, reuse, or validate OTP codes locally.

### 3.4 Verifying a Correct OTP

The OTP screen sends `POST /api/patient/auth/verify-otp`. If the backend accepts the code, it returns the patient and token pair. The client stores both tokens, clears temporary OTP state, calls `GET /api/patient/me` if session initialization is required, and opens Home.

### 3.5 Verifying an Incorrect or Expired OTP

If verification returns `401`, the code is invalid, expired, already used, or does not match the phone verification flow. The client remains on the OTP screen, displays a clear error, and offers the resend action. Resend calls `POST /api/patient/auth/request-otp` again.

### 3.6 Loading Home Data

After authentication, the Home screen first uses `GET /api/patient/me` when the current patient has not been validated in the current session. It may then request the doctor list, upcoming appointment, and queue information through their approved feature APIs.

Those feature endpoints are not defined in the current API contract. Their routes must be approved before they are implemented in Flutter.

### 3.7 Normal Protected API Request

Any authenticated screen sends its request with the access token.

```
Screen action
   ↓
API client adds Authorization header
   ↓
Request reaches backend
   ↓
Success: return data to screen
Failure: return the appropriate error to screen
```

Individual screens must not implement their own refresh logic. Refresh and retry behavior belongs to the shared API client.

### 3.8 Expired Access Token with Successful Refresh

When a protected request returns `401`, the shared API client sends `POST /api/auth/refresh` with the stored refresh token. If successful, the backend returns a new access token and a new refresh token. The client replaces both stored values and retries the original request once.

The old refresh token must be discarded immediately. If several requests fail at the same time, they must wait for one refresh operation rather than sending multiple refresh requests.

### 3.9 Failed Token Refresh

Refresh fails when the refresh token is invalid, expired, revoked, missing, malformed, unknown, or already used. The refresh API returns a generic authentication error. The client deletes both tokens, clears authenticated memory state, stops retrying, and returns the user to Login.

The client must not retry refresh indefinitely and must not expose token or database details to the user.

### 3.10 Logout

The authenticated screen sends `POST /api/auth/logout`. After the action, the client clears both tokens and all authenticated in-memory data and navigates to Login.

If the request returns `401` or the network is unavailable, the client still removes local credentials after the user explicitly confirms logout. Local logout must never leave a usable refresh token behind.

### 3.11 Web Patient Login

The Blade patient dashboard is separate from the Flutter application. It uses session/cookie authentication and does not use the mobile access-token or refresh-token flow. Flutter must not depend on Blade cookies, and Blade must not call the mobile refresh endpoint.

## 4. API Specifications

## 4.1 Request OTP

### Endpoint

```
POST /api/patient/auth/request-otp
```

### Possible screens

- Patient Login screen.

- OTP Verification screen when the patient selects **Resend Code**.

### Use cases

The API starts a patient verification flow or sends a new OTP for an existing flow. The patient provides a phone number and full name.

### Authentication

No authentication token is required.

### Request

```json
{
  "phone": "+966500000001",
  "full_name": "Test Patient"
}
```

### Success response

```json
{
  "message": "تم إرسال رمز التحقق.",
  "is_new_registration": true,
  "debug_otp": "123456"
}
```

`debug_otp` is available only in `local` and `testing` environments. Production clients must not depend on it.

### Patient identity resolution — the phone number is the identity

*(Documented explicitly as of Spec v5. This behaviour is not new, but it was never written down, and the staff booking flow now depends on it — see `STAFF_API_DOCS.md` §7.9.)*

**The phone number is the single identity key.** A live patient record exists at most once per phone number, enforced by a database uniqueness constraint. Submitting a phone number resolves to that one patient, or creates it.

Three branches, by the state of that phone number:

| State of the phone | `full_name` required? | What happens to the stored name |
|---|---|---|
| **Unknown** — no patient exists | **Yes** | A new, unverified patient is created with the submitted name |
| **Known but unverified** — never completed OTP | **Yes** | The stored name is **updated** to the submitted name |
| **Known and verified** — has completed OTP before | No — omit it | The submitted name, if any, is **ignored**. A verified patient's name is not changed by a login attempt |

`is_new_registration` in the response tells the client which side of this it landed on.

**Why this matters for clients.** A returning verified patient does not need to re-enter their name, and cannot change it here — profile updates go through `PATCH /api/v1/patient/me`. A patient who abandoned an earlier registration part-way can correct a typo in their name simply by registering again.

**Interaction with staff-created appointments.** When a clinic secretary registers a walk-in by phone (`STAFF_API_DOCS.md` §7.9), an unverified patient record is created for an unknown phone. When that person later logs in here, they land in the **known-but-unverified** branch: their name is updated to whatever they type, and — because identity is the phone number — **the appointment the secretary created is already attached to them and visible immediately** through `GET /api/v1/patient/visits`. No linking step is required, and none is offered.

**Name on the appointment versus name on the account.** These are deliberately separate. `visits.attendee_name` records who a particular appointment is for, and is never overwritten by a later login; the account's own `full_name` follows the rules above. A secretary entering a name while booking sets the appointment's name only — a clinic can never rename a patient's account.

### Success behavior

The client stores the phone number temporarily for verification and opens the OTP screen. The value of `is_new_registration` may be used to identify whether this is a new registration flow.

### Failure behavior

| Status | Condition | Screen behavior |
| --- | --- | --- |
| `422` | Invalid phone or full name | Show validation errors on Login |
| `429` | Too many OTP requests, when rate limiting is enabled | Disable resend temporarily and show guidance |
| `5xx` | Backend or OTP delivery failure | Show a generic error and allow retry |
| Network error | No response received | Keep the input and allow retry |

## 4.2 Verify OTP

### Endpoint

```
POST /api/patient/auth/verify-otp
```

### Possible screen

- Patient Phone Verification / OTP screen.

### Use cases

The API verifies the code sent to the patient and starts an authenticated mobile session.

### Authentication

No authentication token is required.

### Request

```json
{
  "phone": "+966500000001",
  "code": "123456"
}
```

### Success response

```json
{
  "message": "تم التحقق بنجاح.",
  "token_type": "Bearer",
  "access_token": "...",
  "token": "...",
  "expires_in": 3600,
  "refresh_token": "...",
  "refresh_expires_in": 2592000,
  "patient": {}
}
```

The `token` property is retained for backward compatibility. New mobile code should use `access_token`.

### Success behavior

The client verifies that both tokens exist, stores them securely, clears temporary OTP data, and proceeds to session initialization or Home.

### Failure behavior

| Status | Condition | Screen behavior |
| --- | --- | --- |
| `422` | Invalid request format | Show input validation error |
| `401` | Invalid, expired, or already-used OTP | Stay on OTP and offer resend |
| `429` | Too many verification attempts, when enabled | Temporarily limit attempts |
| `5xx` | Backend failure | Show a generic error and allow retry |
| Network error | No confirmed response | Do not assume login succeeded |

## 4.3 Get Current Patient

### Endpoint

```
GET /api/patient/me
```

### Possible screens or states

- Application startup after a previous login.

- Session initialization after OTP verification.

- Home screen initialization.

- Session validation after a successful token refresh.

### Use cases

The API validates the access token and returns the authenticated patient. It is the backend confirmation that the mobile session is usable.

### Authentication

A valid Sanctum bearer access token is required.

### Request

```
GET /api/patient/me
Authorization: Bearer <access_token>
Accept: application/json
```

### Success response

The response contains the authenticated patient resource. The exact patient resource fields are defined by the backend response implementation.

### Success behavior

The client accepts the session, stores the patient in memory, and allows Home or the requesting screen to continue loading data.

### Failure behavior

| Status | Condition | App behavior |
| --- | --- | --- |
| `401` | Missing, expired, invalid, or revoked access token | Start refresh once through the shared API client |
| `403` | Authenticated identity is not allowed to access the resource | Clear session and show a generic message |
| `5xx` | Backend failure | Show retry or unavailable state |
| Network error | No response received | Preserve local state temporarily and offer retry |

## 4.4 Refresh Token Pair

### Endpoint

```
POST /api/auth/refresh
```

### Possible screens or states

This API is not called directly by a visible screen. It is used by the shared authentication client after a protected request returns `401`.

It can therefore be triggered while the user is on Home, Booking, Booking Success, Queue Tracking, or any other authenticated screen.

### Use cases

The API replaces an expired or invalid access token with a new access token and rotates the refresh token.

### Authentication

No access token is required. The refresh token is sent in the request body.

### Request

```json
{
  "refresh_token": "..."
}
```

### Success response

```json
{
  "token_type": "Bearer",
  "access_token": "...",
  "token": "...",
  "expires_in": 3600,
  "refresh_token": "...",
  "refresh_expires_in": 2592000
}
```

### Success behavior

The client replaces both stored tokens and retries the original protected request once. The previous refresh token must not be used again.

### Failure behavior

| Status | Condition | App behavior |
| --- | --- | --- |
| `401` | Invalid, expired, revoked, unknown, or reused refresh token | Delete tokens and return to Login |
| `422` | Missing or malformed refresh token | Delete tokens and return to Login |
| `5xx` | Temporary backend failure | Stop retrying and show retry/offline state |
| Network error | Refresh did not complete | Do not claim that the session was renewed |

The server must return a generic authentication failure and must not expose token hashes or database information.

## 4.5 Logout

### Endpoint

```
POST /api/auth/logout
```

### Possible screens

- Home screen logout action.

- Account or Settings screen logout action, when available.

- Any authenticated screen that exposes logout.

### Use cases

The API revokes the current access token and the linked refresh token when present.

### Authentication

A valid Sanctum bearer access token is required.

### Request

```
POST /api/auth/logout
Authorization: Bearer <access_token>
Accept: application/json
```

### Success response

```json
{
  "message": "Logged out successfully."
}
```

### Success behavior

The client clears the access token, refresh token, patient data, and authenticated cache, then navigates to Login.

### Failure behavior

| Status | Condition | App behavior |
| --- | --- | --- |
| `401` | Token is already invalid or revoked | Complete local logout and clear tokens |
| `5xx` | Server could not complete revocation | Show warning and allow safe local logout |
| Network error | No response received | For confirmed logout, clear local tokens and show offline message |

## 5. Required APIs Not Yet Defined

The following screens require APIs whose final routes and response contracts are not included in the current documentation:

| Screen | Required API operations |
| --- | --- |
| Patient Home | List/search doctors; load upcoming appointment |
| Book Appointment | Load nearest availability; load selectable dates and times; create booking |
| Booking Success / Home | Cancel appointment |
| Queue Tracking | Load queue status and define automatic update mechanism |
| Secretary Login | Authenticate clinic staff |
| Secretary Home | Load daily queue; start or finish examination; cancel or postpone appointments |
| Appointment Schedule | Load, search, cancel, and postpone appointments |

These endpoints should be added only after their routes, request fields, response schemas, authorization rules, and error states are approved. The mobile application must not calculate booking order, availability, queue number, or expected time locally.
## 6. Authentication Boundary Update — 2026-08-21

Three changes to how these endpoints authenticate. **No request or response payload changed**; only which callers are admitted.

### 6.1 Tokens are now role-scoped

`GET /api/patient/me` accepts a **patient** access token only. A clinic-staff token now returns `401`.

Previously every protected route used the `auth:sanctum` guard, which Laravel Sanctum registers with a null provider. A null provider accepts a token belonging to *any* model, so a staff token was silently accepted here and a patient token on `GET /api/staff/me`. Each route now names the guard whose provider it requires.

| Endpoint | Accepts |
| --- | --- |
| `GET /api/patient/me` | Patient token |
| `GET /api/staff/me` | Clinic-staff token |
| `GET /api/user` | Either |
| `POST /api/auth/logout` | Either |
| `POST /api/auth/refresh` | No token — refresh token in the body |

No change for a correctly built client: a patient app only ever holds a patient token. If you see a new `401`, the client is sending the wrong token for the endpoint.

### 6.2 Cookie-based authentication is no longer accepted

These endpoints are bearer-token only. A browser session cookie — including a signed-in MedLink admin session — no longer authenticates against them.

Sanctum checked first-party session guards *before* the bearer token, and that path performed no provider check, so an admin browser session could read patient endpoints. Flutter clients are unaffected: they have always sent `Authorization: Bearer`. The Blade patient dashboard is also unaffected — it uses its own session guard and does not call these APIs.

### 6.3 Logout now fully ends the session

`POST /api/auth/logout` revokes **both** the access token and its refresh token.

Previously it revoked only the access token: it deleted that row before looking up the linked refresh token, and the database link is `ON DELETE SET NULL`, so the refresh token survived. A refresh token captured before logout could keep minting new access tokens indefinitely.

Client impact: after `POST /api/auth/logout`, the stored refresh token is dead. Calling `POST /api/auth/refresh` with it returns `401`. This is the intended behaviour — clear both tokens locally on logout, as §3.10 already requires. Logging out on one device does **not** end sessions on the user's other devices.
