# Kian Joo VisionAI — SenseTime / MyVisionAI Ingest API

A small, reusable **plain-PHP + MySQL** service that captures SenseTime
(SenseFoundry / SenseStudio) **HTTP-Push** events and stores them for reuse
across many use cases — body-attribute analytics, PPE/vest checks, smoking
detection, crowd counting, vehicle/plate capture, and more.

It replaces the current setup where MyVisionAI pushes each camera's event to a
Firebase RTDB feed (`…/tmlab1/camera1.json`). Point the camera policy at this
API instead and every event is validated, decoded, stored, and queryable — with
an **optional forward** that keeps the Firebase feed alive during migration.

Reference: *SenseStudio V2.13.0 API Documentation* — **§6.5 HTTP Push** (payload)
and **§5.2.4 Attribute Feature Definition** (the numeric attribute codes). Both
PDFs are in `sensetimedocumentation/`.

---

## How SenseTime pushes events

When a monitor policy has an HTTP action, SenseFoundry `POST`s a JSON body to
your endpoint and treats **any HTTP 200** as success (§6.5.1). The body's
`attributes` array is `{key, value, conf}` triples where `key`/`value` are the
numeric codes from §5.2.4. This service decodes them, e.g.:

| key | feature | value | meaning |
|----:|---------|------:|---------|
| 5  | Gender | 0 | Male |
| 63 | Smoking | 1 | NoSmoking |
| 62 | WithReflectiveVest | 1 | NoReflectiveVest |
| 22 | TopsType | 3 | T-Shirt |
| 73 | AgeLowerLimit | 1 | 18 |
| 72 | AgeUpperLimit | 1 | 59 |

The full dictionary lives in [`lib/Attributes.php`](lib/Attributes.php).

---

## Endpoints

Base URL: `https://tm-next-series.weststar-dev.com/api`

Auth token can be passed as `?token=…`, an `X-Ingest-Token` / `X-Read-Token`
header, or `Authorization: Bearer …`.

| Method | Path | Auth | Purpose |
|--------|------|------|---------|
| `GET`  | `/health` | — | Liveness check |
| `GET`  | `/` | — | Capability summary |
| `POST` | `/ingest/{stream}` | **ingest** | Receive one event (webhook) |
| `GET`  | `/events` | **read** | List events (filterable) |
| `GET`  | `/events/latest/{stream}` | **read** | Most recent event for a stream |
| `GET`  | `/events/{uuid}` | **read** | One event by uuid |
| `GET`  | `/stats` | **read** | Aggregate counts |
| `GET`  | `/provision` | **provision** | Create DB / run migrations (idempotent) |
| `GET`  | `/overview?plant=` | **read** | Overview page payload (30 s cache per plant) |
| `GET`  | `/forklift/summary` · `/forklift/export` | **read** | Forklift zone KPIs, incidents, CSV |
| `POST` | `/forklift/review` | session | Confirm / clear a forklift detection |
| `POST` | `/simulate` | session + settings | Generate (`action:run`) or remove (`action:reset`) simulated detections |

`{stream}` is any label you choose (`camera1`, `camera2`, `lobby`, …). If
omitted, it is derived from `deviceSerial`.

**`/events` filters** (query string): `stream`, `device_serial`,
`trigger_image_type`, `event_type`, `policy_name`, `uuid`, `from`, `to`
(server timestamps `YYYY-MM-DD HH:MM:SS`), `limit` (≤500), `offset`.

Every event response includes `decoded` — a compact `{FeatureName: ValueName}`
map — plus the full `raw` payload, `detect` bbox, and image URLs.

---

## Point SenseStudio at it

In SenseStudio → **Manage Policy** → edit the policy (e.g. `TMLab1`,
`TMLabEntrance`) → the notification block has a **Push** checkbox with a URL
field (currently the Firebase URL) and a content field (`tm-one`). Replace the
**URL** with:

```
https://tm-next-series.weststar-dev.com/api/ingest/tmlab1?token=<INGEST_TOKEN>
```

Pick a distinct stream label per policy (`tmlab1`, `entrance`, `camera1`, …).
That's the only change — the same JSON body that lands in Firebase now lands
here. The content field can stay `tm-one` (it arrives as `actionContent`).

If the URL field rejects the `?token=` query string, use the path form instead:

```
https://tm-next-series.weststar-dev.com/api/ingest/tmlab1/<INGEST_TOKEN>
```

Both `POST` and `PUT` are accepted; any HTTP 200 counts as success (§6.5.1).

**Image host.** Event image URLs are relative (`/images/...`). Set
`SENSE_IMAGE_BASE=https://sensestudio.ngrok.io/intersense` in `.env` and every
event response gains an `images` object with absolute, viewable URLs, e.g.
`https://sensestudio.ngrok.io/intersense/images/cognitivesvc/roiIntrusion/…jpg`.
(Verified live — that base serves the actual trigger frames.)

### Live video (RTSP)

Browsers cannot play RTSP, so live tiles go through a **go2rtc** bridge; the
ready-to-run package (docker compose: go2rtc 1.9.9 + Caddy) is in
**[`live-bridge/`](live-bridge/README.md)**. How it flows:

1. Camera RTSP (`rtsp://user:pass@192.168.1.10:554/Streaming/Channels/102`) →
2. go2rtc on a host that can reach the cameras (plant LAN VM, or a VPS with a
   VPN into the camera network) →
3. Caddy in front: HTTPS + shared token (`?token=` or the `lt` cookie it sets) →
4. the dashboard's `<video>` plays `{base}/api/stream.mp4?src={stream}&token=…`
   (fragmented MP4, needs H.264). `{stream}` is the SenseStudio device serial
   lower-cased to `a-z0-9`, or a manual source's label.

Without a bridge, tiles show the latest detection frame instead.

**Settings › Live Video** (overrides the `LIVE_*` keys in `.env`): public base
URL (`LIVE_STREAM_BASE`), token (`LIVE_STREAM_TOKEN`), optional internal API
URL for server calls (`LIVE_BRIDGE_API`, e.g. `http://127.0.0.1:1984`),
optional go2rtc basic-auth user / password (`LIVE_BRIDGE_USER` / `_PASS`),
auto-register On/Off (`LIVE_AUTO_SYNC`), *Test bridge*, *Register all RTSP
sources*, and the RTSP sources table (state Registered / Missing / Mismatch /
Orphan, *Probe* with a snapshot thumbnail, manual sources).

The server registers sources on the bridge itself (`PUT /api/streams?name=&src=`,
persisted by go2rtc into its `go2rtc.yaml`) — no manual go2rtc work:

- automatically on the fleet refresh, at most every 5 minutes (missing and
  changed URLs; never deletes);
- when a camera is added or edited in the dashboard with an RTSP URL;
- on *Register all RTSP sources*;
- manual sources for cameras outside SenseStudio (*Add manual RTSP source*,
  or `RTSP_STREAMS={"label":"rtsp://…"}`), which override a fleet camera with
  the same label.

| Method | Path | Auth | Purpose |
|--------|------|------|---------|
| `GET`  | `/live/status[?net=0]` | **read** | Bridge reachability, version, per-stream state and counts (`net=0`: cached, no network) |
| `POST` | `/live/sync` | **read** + session + settings | Register missing / changed sources; returns the result + status |
| `POST` | `/live/probe` `{stream}` | **read** | Grab one frame (`/api/frame.jpeg`) → `ready`, `ms`, snapshot URL |
| `GET`  | `/live/snapshot?stream=` | **read** | The probed JPEG (cached 15 s) |
| `POST` | `/live/source` `{stream, rtsp}` / `{stream, remove:true}` | **read** + session + settings | Save / remove a manual source and push it to the bridge |

RTSP credentials never leave the server unmasked (`rtsp://user:••••@…`).

**Keep the Firebase feed working too (optional):** set `FORWARD_FIREBASE_BASE`
in `.env` to `https://weststar-c5290-default-rtdb.asia-southeast1.firebasedatabase.app/tmlab1`.
Each event is then also `PUT` to `{base}/{stream}.json`, mirroring the old feed.

---

## Reuse for multiple use cases

Two storage shapes back every use case:

1. **`events`** — one row per push (headers + decoded map + full raw JSON).
2. **`event_attributes`** — one row per decoded attribute
   (`feature_name`, `value_name`, `conf`), indexed for cross-event queries.

So a new use case is just a query (MySQL syntax), e.g.:

```sql
-- PPE: people with no reflective vest, last 24h
SELECT e.stream, e.trigger_time, a.conf
FROM event_attributes a JOIN events e ON e.id = a.event_id
WHERE a.feature_name = 'WithReflectiveVest' AND a.value_name = 'NoReflectiveVest'
  AND e.received_at >= NOW() - INTERVAL 1 DAY;

-- Smoking alarms
SELECT * FROM event_attributes
WHERE feature_name = 'Smoking' AND value_name = 'IsSmoking';
```

Or over HTTP: `GET /api/events?trigger_image_type=roiIntrusion&stream=camera1`.

A durable append-only backup of every raw payload is also written to
`storage/events.jsonl` (newline-delimited JSON) in case you want to stream or
reprocess later.

---

## Monitoring dashboard (Kian Joo VisionAI — AI Factory Monitoring Dashboard)

Visiting `/` serves the **Kian Joo VisionAI** dashboard (a dc-runtime
single-file app: `Kian Joo VisionAI.dc.html` + `app.js` + `app.css`). It is a
light-theme factory-monitoring console (navy sidebar, white cards, Inter) with
Employee Attendance as the main module; the dark theme is still available from
the topbar toggle. The sidebar lists the plants (cameras online per plant) and
the topbar has a global plant filter that applies to the Overview and every
use-case page.

Pages (sidebar order):

- **Overview** — `/api/overview`: six KPI cards (employees, present today with
  attendance ring, PPE violations, restricted-area alerts, cleaning compliance,
  forklift alerts), 7-day attendance stacked bars, today's attendance donut,
  multi-plant summary, recent recognised employees, PPE violations by item,
  restricted-area and forklift alerts, cleaning schedule, live camera tiles and
  the recent-events table. Refreshes every 30 s (server caches 30 s per plant).
- **Attendance** — official daily register under shift rules, live sightings
  and CSV reports (`/api/attendance/*`).
- **Employees** — employee directory and registration, SenseStudio sync.
- **Face Registration** — enrolment flow (check-in kiosk, profile form), the
  roster of tracked people (registered / unidentified) and attribute search.
- **PPE Compliance**, **Restricted Area**, **Cleaning Monitoring** — the
  use-case pages backed by `/api/ppe/*`, `/api/restricted/*`, `/api/cleaning/*`.
- **Forklift Monitoring** — `/api/forklift/*`: vehicle / forklift detections on
  cameras configured as forklift zones (Settings → Forklift Zones; rule
  *prohibited* or *restricted hours*), zone violations, review (confirm / clear
  as false alarm) and CSV exports. SenseStudio V2.13 has no forklift class, so
  detections come from its vehicle / non-motor-vehicle attributes or a policy
  named "forklift" — see `lib/Forklift.php`.
- **Cameras** — Camera Dashboard, Live Feeds (one tile per stream with
  detection boxes and the go2rtc live video, with a connecting / buffering /
  error chip) and the Camera Fleet; each camera's detail page shows its live
  bridge readiness (Registered · *Test source*, or *Register now*). See
  [Live video (RTSP)](#live-video-rtsp).
- **Reports** — Incidents (tickets, SLA), Analytics, Forecast, Fire & Smoke and
  Face & Body reports.
- **Settings → Detection simulator** — one click generates a week of realistic
  detections (demo employees, PPE, restricted zone, forklift, cleaning window,
  smoking, strangers) via `POST /api/simulate`, on `DEMO-*` cameras that
  "Remove demo data" deletes again. Simulated events never e-mail or forward.
- **Settings** — SenseTime API, Live Video (go2rtc bridge), endpoints & tokens, POC camera points,
  attendance rules, PPE area rules, restricted zones, forklift zones,
  notifications, AI source, auto reports; plus Alert Rules and Users & Roles.

Data flow: `index.php` serves the dashboard and injects the feed URL + read
token → the app polls **`/feed.php`** every 5s (events, camera tiles, fleet,
plant camera counts, KPI meta) and the page-specific `/api/*` endpoints →
`feed.php` reads the DB via `EventStore`, maps events with `DashboardMapper`,
and enriches with the Weststar AI analytics summary (file-cached ~2 min).

### Dashboard relay

The Foundry relay is the main source of the dashboard's recent detections.
Enter its URL, user and password in Settings → Cameras & RTSP → *Detection
source · Foundry relay* (or `DASHBOARD_RELAY_*` in the server's `.env`) and
press *Test relay*. The default host is `https://175.140.166.217:8444`; its
self-signed certificate ships in `config/certs/foundry-relay.pem`
(`DASHBOARD_RELAY_CA_FILE` overrides it). Pulls are cached for 10 s, and a
failed pull is skipped for 30 s so a down relay never slows the pages. The dashboard requests the latest 50 detections
with `GET /api/v1/events?limit=50` and falls back to stored detections if the
relay is unavailable. A matching UUID keeps its local triage and ticket state.
Detections that exist only on the relay are read-only in the dashboard.
The relay adapter expects an `events` array with the same field names as
the local `/api/events` response.

The server requests images on demand with `POST /external/UTILITY/files/downloadImage`.
It sends the event's image reference in a JSON field named `imageUrl` by
default. Set `DASHBOARD_RELAY_IMAGE_FIELD` if the relay expects a different key.

### Weststar AI integration

Each captured event is also forwarded to the Weststar AI SenseTime middleware
(`WESTAR_AI_BASE`, default `https://api.weststar-ai.com/sensetime`) so it can run
LLM review and power the dashboard's **AI Shift Review**. Set `FORWARD_WESTAR_AI=false`
to disable. The middleware exposes `POST /sensetime/events`, `GET /sensetime/events[/{uuid}]`,
`GET /sensetime/analytics?window=24h`, `GET /sensetime/stats|health` (no auth).

## Layout

```
index.php               Serves the dashboard (injects feed config)
status.php              Plain status/health page (former landing)
Kian Joo VisionAI.dc.html  Dashboard app (dc-runtime; not directly web-accessible)
support.js              dc-runtime
uploads/Kian-Joo-Logo.png Kian Joo Group brand logo (uploads/TM-One-Logo.png kept as the old TM ONE logo)
feed.php                Dashboard data feed (incidents/cameras/trend/AI)
api/index.php           Ingest + read API front controller / router
api/.htaccess           Routes /api/* → index.php
config/config.php       Loads .env, returns config
lib/Env.php             Tiny .env loader
lib/Response.php        JSON + CORS helpers
lib/Attributes.php      SenseTime §5.2.4 attribute dictionary + decoder
lib/Database.php        MySQL/SQLite connection + migrations
lib/EventStore.php      Normalize, store, resolve images, forward, query
lib/DashboardMapper.php SenseTime event → dashboard incident / camera tile
lib/Forklift.php        Forklift zones: detection rule, verdicts, review, summary / CSV
lib/Overview.php        Overview page aggregate (attendance, PPE, restricted, cleaning, forklift, plants)
lib/Simulator.php       Detection simulator: a week of SenseStudio-shaped pushes through the real ingest path
storage/                raw JSONL backup + AI cache (+ SQLite if used) — deny-all
tests/                  sample_payload.json + local dev router
live-bridge/            go2rtc + Caddy package for live RTSP video (see live-bridge/README.md)
deploy.sh               Local, FTP-based deploy tool (LFTP) for the FTP-hosted site
deploy.php              Auto-deploy webhook receiver (GitHub push → cPanel) — see docs/deploy.md
git-deploy.sh           Server-side `git fetch && reset --hard`, invoked by deploy.php
.env                    Secrets (NOT web-accessible, NOT committed)
```

---

## Deploy

Two independent deploy paths exist, for two different hosting setups:

- **FTP-hosted site** (no server-side git): `deploy.sh` mirrors files from
  a dev machine over LFTP. See below.
- **cPanel Git Version Control site**: push to `main` on GitHub and it
  deploys itself. See **[docs/deploy.md](docs/deploy.md)** for the full
  runbook — registering the webhook, rotating the token, the manual curl
  trigger, and the (bold, load-bearing) rule that database migrations are
  always run by hand, never from the deploy script.

### FTP path

1. In **cPanel → MySQL Databases**, create the database `weststar_tm_new_series`
   and user `weststar_admin`, and grant ALL privileges. (Tables are created
   automatically on provision.)
2. Upload and provision:

```bash
./deploy.sh --all     # first time: upload app files + .env
./deploy.sh           # subsequent: app files only (server .env untouched)

# then provision (creates the tables; idempotent):
curl "https://tm-next-series.weststar-dev.com/api/provision?token=<PROVISION_TOKEN>"
```

Requirements on the host: PHP 8.x with `pdo_mysql` (standard on cPanel EA-PHP).
`.env`, `storage/`, `config/`, `lib/`, and `tests/` are blocked from web access
via `.htaccess`. For local dev without MySQL, set `DB_CONNECTION=sqlite`.

## Local testing

```bash
php -S 127.0.0.1:8799 tests/router.php
curl "http://127.0.0.1:8799/api/provision?token=<PROVISION_TOKEN>"
curl -X POST "http://127.0.0.1:8799/api/ingest/camera1?token=<INGEST_TOKEN>" \
     -H 'Content-Type: application/json' --data @tests/sample_payload.json
curl "http://127.0.0.1:8799/api/events/latest/camera1?token=<READ_TOKEN>"
```
