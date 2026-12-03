# ESP32 Medicine-Counting API

A small, stateless, production-minded native PHP 8.1+ REST API (`/api/v1`) for an ESP32 + HX711 1 kg load-cell medicine-counting prototype, backed by **Turso** (libSQL) over its official Hrana v2 HTTP API (`/v2/pipeline`).

## Architecture & Hosting Verification

Before selecting packages and deployment configuration, current official Vercel and Turso documentation was checked:

1. **Vercel PHP Runtime Reality**:
   - Vercel does **not** provide a first-party native PHP serverless runtime.
   - The legacy community runtime `vercel-community/php` (`vercel-php`) was **archived on October 29, 2026** and is unsupported; this project does **not** depend on it.
   - **Verified Vercel Path (Beta)**: Vercel officially documents deploying PHP via the **Vercel Container Runtime** (`Dockerfile` + `Caddyfile` + `dunglas/frankenphp` + `{"framework": "container"}` in `vercel.json`), which is currently in **Beta** across Hobby, Pro, and Enterprise plans.
   - **Conventional PHP Host Alternative**: Because Vercel Container Runtime is in Beta and requires Docker containers rather than native serverless PHP, this repository also runs directly on any conventional PHP 8.1+ host (Apache + `public/.htaccess`, Nginx + PHP-FPM, or any Docker host such as Fly.io / Railway / Render / VPS using the included `Dockerfile`). Leave the hosting choice explicit based on your production SLA requirements.
2. **Turso Client Compatibility**:
   - Official `turso/libsql` (`tursodatabase/libsql-php`) requires `ext-ffi` and native compiled `libsql` shared libraries (`.so`/`.dll`).
   - This API communicates directly with Turso's official **Hrana v2 over HTTP pipeline** (`POST /v2/pipeline`) using PHP's built-in `ext-curl` and `ext-json`. It supports positional parameter binding, `PRAGMA foreign_keys = ON`, and **interactive ACID transactions via Hrana stream `baton`s** (`BEGIN IMMEDIATE` -> statements -> `COMMIT`/`ROLLBACK`) with zero native FFI binaries.

---

## Project Layout

```text
├── bin/
│   ├── migrate.php          # Apply versioned SQL migrations
│   ├── user-create.php      # Create a user (e.g., first pharmacist)
│   ├── device-create.php    # Provision an ESP32 device and print X-Device-Key once
│   └── device-disable.php   # Disable an active device
├── docs/
│   └── openapi.yaml         # OpenAPI 3.1 specification
├── migrations/
│   └── 001_initial_schema.sql
├── public/
│   ├── .htaccess
│   └── index.php            # Single API entry point
├── src/
│   ├── App.php              # Router and error boundary
│   ├── Clock.php            # UTC ISO-8601 clock
│   ├── Config.php           # Environment configuration
│   ├── Env.php              # Local .env loader
│   ├── Database/            # Turso Hrana HTTP client & Migrator
│   ├── Domain/              # Auth, Medicine, Calibration, Inventory, HX711 math
│   ├── Http/                # Request, Response, ApiException
│   ├── Security/            # Hashing, AuthContext, DB-backed RateLimiter
│   └── Validation/          # Input & field validation
└── tests/                   # PHPUnit test suite + opt-in Turso integration tests
```

---

## Local Setup

### Prerequisites
- PHP 8.1+ with extensions: `curl`, `json`, `mbstring` (plus `pdo_sqlite` for running the local isolated unit/logic test suite)
- Composer 2.x
- A Turso database (or local `turso dev` / `sqld` HTTP server on `http://127.0.0.1:8080`)

### Install Dependencies & Configure Environment

```bash
composer install
cp .env.example .env
```

Edit `.env` with your Turso URL, auth token, and generated `AUTH_PEPPER`:

```bash
php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

Never commit `.env` or embed database credentials in the ESP32 firmware or local ESP32 web UI.

---

## Environment Variables

| Variable | Required | Default | Description |
| --- | --- | --- | --- |
| `APP_ENV` | No | `production` | `production` or `local` |
| `APP_DEBUG` | No | `false` | Must stay `false` in production (never leaks internal details) |
| `TURSO_DATABASE_URL` | Yes | — | `libsql://...turso.io`, `https://...turso.io`, or `http://127.0.0.1:8080` |
| `TURSO_AUTH_TOKEN` | Yes (remote) | `""` | Turso database auth token (optional only for unauthenticated local `sqld`) |
| `TURSO_TIMEOUT_SECONDS` | No | `5` | HTTP timeout for Turso requests (keep <= 5s due to Turso interactive tx limit) |
| `AUTH_PEPPER` | Recommended | `""` | Secret HMAC pepper for hashing device keys and session tokens. Must match between API and CLI |
| `SESSION_TTL_SECONDS` | No | `43200` | Server-side session lifetime in seconds (minimum 60, default 12h) |
| `LOGIN_RATE_LIMIT_MAX_ATTEMPTS` | No | `5` | Failed login limit per `(device, username)` per window |
| `LOGIN_RATE_LIMIT_DEVICE_MAX_ATTEMPTS` | No | `20` | Failed login limit per `device` per window |
| `LOGIN_RATE_LIMIT_WINDOW_SECONDS` | No | `900` | Rate-limit window in seconds (default 15m) |
| `MAX_REQUEST_BODY_BYTES` | No | `65536` | Max JSON request payload size in bytes |

---

## Turso Setup & Migrations

1. Create a database using the Turso CLI:
   ```bash
   turso db create medcount-prod
   turso db show medcount-prod --url
   turso db tokens create medcount-prod
   ```
2. Set `TURSO_DATABASE_URL` and `TURSO_AUTH_TOKEN` in `.env` (or deployment environment variables).
3. Run versioned migrations:
   ```bash
   php bin/migrate.php
   ```

---

## Provisioning Commands

No default users or device keys are inserted by migrations. Provision credentials explicitly via CLI:

1. **Create the first user:**
   ```bash
   php bin/user-create.php --name="Head Pharmacist" --username="pharmacist"
   ```
   (Omit `--password` to enter it interactively; minimum 12 characters.)

2. **Provision an ESP32 device (displays plaintext `X-Device-Key` once):**
   ```bash
   php bin/device-create.php --name="Counter-ESP32-01"
   ```
   Store the printed `dk_...` key in the ESP32's NVS/flash. Only its hash is stored in Turso.

3. **Disable a compromised or retired device:**
   ```bash
   php bin/device-disable.php --id=1
   # or: php bin/device-disable.php --name="Counter-ESP32-01"
   ```

---

## Local Development Server

Using PHP's built-in development server (with `TURSO_DATABASE_URL` pointing to a Turso dev database or `turso dev` at `http://127.0.0.1:8080`):

```bash
php -S 127.0.0.1:8000 -t public public/index.php
```

---

## Deployment Instructions

### Option A: Vercel Container Runtime (Beta)

Vercel runs this project using the included `Dockerfile`, `Caddyfile`, and `vercel.json` (`"framework": "container"`):

1. Install and authenticate the Vercel CLI (`vercel login`).
2. Link the project and configure environment variables (`APP_ENV=production`, `APP_DEBUG=false`, `TURSO_DATABASE_URL`, `TURSO_AUTH_TOKEN`, `AUTH_PEPPER`, `SESSION_TTL_SECONDS`).
3. Run migrations and provision initial user/device against your production Turso database from your operator workstation (`php bin/migrate.php`, `php bin/user-create.php`, `php bin/device-create.php`).
4. Deploy:
   ```bash
   vercel --prod
   ```

### Option B: Conventional PHP Host (Recommended if avoiding Beta container runtimes)

- **Docker host (Fly.io, Railway, Render, VPS):** Build and run the included `Dockerfile` (listens on `$PORT`, default `8080`) with the environment variables above.
- **Nginx + PHP-FPM:** Point `root` to `public/`, pass all non-file requests via `try_files $uri /index.php?$query_string;` to PHP-FPM (PHP 8.1+ with `ext-curl`, `ext-json`, `ext-mbstring`), and set the environment variables in PHP-FPM pool config or `.env`.
- **Apache:** Point `DocumentRoot` to `public/` with `AllowOverride All` (uses `public/.htaccess`).

---

## Authentication & Expiration Behavior

- **Two Credentials:**
  1. `X-Device-Key`: Required on **every** endpoint, including `/auth/login`. Disabled or unknown keys receive `401 DEVICE_UNAUTHORIZED`. Caller-supplied `device_id` fields are rejected.
  2. `Authorization: Bearer <token>`: Required on all endpoints except `/auth/login`. Opaque 64-hex random token stored hashed in `user_sessions` and bound to `device_id`.
- **Expiration & Revocation:**
  - Expired tokens return `401 SESSION_EXPIRED`.
  - Revoked tokens (`POST /auth/logout` -> `204`), disabled users, or tokens presented with a different device's `X-Device-Key` return `401 SESSION_UNAUTHORIZED`.
- **Rate Limiting:**
  - Login failures are counted in `login_rate_limits` in Turso (stateless across serverless instances). Exceeding limits returns `429 RATE_LIMITED` with a `Retry-After` header.
- **Caching:** Authenticated responses return `Cache-Control: no-store`.

---

## Idempotency & Inventory Conflict Handling

- **Idempotent Writes (`POST /medicines/{id}/calibrations` and `POST /inventory/counts`):**
  - Scoped to `(device_id, request_id)` where `request_id` is a client-generated UUID.
  - Same `request_id` + identical normalized payload + same authenticated user returns `200` with the original saved result without mutating state.
  - Same `request_id` + different payload returns `409 IDEMPOTENCY_CONFLICT`.
  - Same `request_id` replayed by a different user returns `403 FORBIDDEN`.
  - Idempotency is checked **before** `expected_inventory_version` so retries of an already-saved count succeed with `200` even after newer counts advance the version.
  - Concurrent duplicate requests are serialized by `UNIQUE (device_id, request_id)` inside the ACID transaction.
- **Optimistic Concurrency (`POST /inventory/counts`):**
  - The caller supplies `expected_inventory_version` (from `GET /medicines/{id}`).
  - Inside an interactive `BEGIN IMMEDIATE` Turso transaction, the API verifies the version, inserts into `inventory_counts`, and performs a conditional `UPDATE inventory_balances ... WHERE medicine_id = ? AND version = ?`.
  - If the version changed, the transaction rolls back with no partial history or stock change and returns `409 INVENTORY_VERSION_CONFLICT` with `error.details.current_quantity` and `error.details.current_version`.

---

## Example `curl` Requests

Replace `https://api.example.com`, `<DEVICE_KEY>`, and `<SESSION_TOKEN>` with your own values.

### 1. Login
```bash
curl -sS -X POST https://api.example.com/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -H "X-Device-Key: <DEVICE_KEY>" \
  -d '{"username":"pharmacist","password":"your-strong-password"}'
```

### 2. Create Medicine
```bash
curl -sS -X POST https://api.example.com/api/v1/medicines \
  -H "Content-Type: application/json" \
  -H "X-Device-Key: <DEVICE_KEY>" \
  -H "Authorization: Bearer <SESSION_TOKEN>" \
  -d '{"code":"MED-001","name":"Paracetamol","strength":"500 mg","form":"Tablet","low_stock_threshold":20}'
```

### 3. Save Calibration (10 pieces, negative load-cell polarity supported)
```bash
curl -sS -X POST https://api.example.com/api/v1/medicines/1/calibrations \
  -H "Content-Type: application/json" \
  -H "X-Device-Key: <DEVICE_KEY>" \
  -H "Authorization: Bearer <SESSION_TOKEN>" \
  -d '{
    "request_id":"11111111-1111-4111-8111-111111111111",
    "tare_raw":-402000,
    "one_piece_raw":-403200,
    "ten_pieces_raw":-414000,
    "sample_quantity":10
  }'
```

### 4. Save Inventory Count (replaces total recorded stock)
```bash
curl -sS -X POST https://api.example.com/api/v1/inventory/counts \
  -H "Content-Type: application/json" \
  -H "X-Device-Key: <DEVICE_KEY>" \
  -H "Authorization: Bearer <SESSION_TOKEN>" \
  -d '{
    "request_id":"22222222-2222-4222-8222-222222222222",
    "medicine_id":1,
    "calibration_id":1,
    "tare_raw":-402500,
    "reading_raw":-522500,
    "expected_inventory_version":0
  }'
```

### 5. Logout
```bash
curl -sS -X POST https://api.example.com/api/v1/auth/logout \
  -H "X-Device-Key: <DEVICE_KEY>" \
  -H "Authorization: Bearer <SESSION_TOKEN>"
```

---

## ESP32 Integration Notes

- **TLS / HTTPS Certificate Validation:** Configure the ESP32 `WiFiClientSecure` with the root CA certificate bundle (or pinned root CA for your API host's TLS issuer). Never use `setInsecure()` in production, as `X-Device-Key` and `Authorization: Bearer` tokens are sent on every request.
- **Local UI Boundary:** The ESP32's local AP UI (`http://192.168.4.1`) communicates only with the ESP32 firmware. The ESP32 forwards requests over HTTPS to this API. Never expose Turso credentials or `X-Device-Key` in HTML/JS served to the browser.
- **Fresh Tare per Counting Session:** Always capture a fresh `tare_raw` on the ESP32 before counting and send it in `POST /inventory/counts`; historical calibration `tare_raw` is stored strictly for auditing.
- **UUID `request_id` & Retries:** Generate a fresh UUID per user-confirmed calibration or count action on the ESP32. On network timeout or `503 DATABASE_UNAVAILABLE`, retry with the **exact same `request_id` and payload**.
- **UI Confirmation Rule:** Display **"Saved online"** on the OLED/local UI **only** after receiving HTTP `200` or `201`. Any failed save (timeout, `401`, `409`, `422`, `503`) must remain visibly unsaved.
- **Rounding Rule:** Nonnegative unrounded counts `(reading_raw - tare_raw) / units_per_piece` are rounded using half-up rounding (`PHP_ROUND_HALF_UP`, e.g., `2.5 -> 3`). Negative unrounded counts are rejected (`422 NEGATIVE_COUNT_READING`).

---

## Known Limitations

- **Physical Weighing Integrity:** The API validates HX711 24-bit bounds, non-saturation, signal direction/magnitude, and non-negative counts, but cannot verify physical sample placement, scale stability, or temperature drift. Do not treat calculated counts as guaranteed accurate without operator verification.
- **No Grams Calibration / 1 kg Enforcement:** Calibrations are raw-ADC-per-piece (`units_per_piece`), not grams; the API cannot enforce the 1 kg hardware load-cell capacity from raw counts alone.
- **Interactive Transaction Window:** Turso HTTP interactive transactions have a server-side 5-second timeout; keep `TURSO_TIMEOUT_SECONDS` <= 5.
- **Prototype Scope:** Single pharmacy location, uniform user permissions, no offline background sync queue or silent conflict resolution.
