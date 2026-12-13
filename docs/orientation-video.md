# Mandatory Orientation Video (§3.7) — Architecture, Operations & PRD Addendum

## 1. Findings Report (Pre-Fix Bypasses & Evidence)
1. **Scalar high-water mark only:** `OnboardingOrientationService.php:138-186` stored only `last_position_seconds` / `watched_seconds` instead of merged `watched_segments`.
2. **Exact-end completion & flaky network rejection:** `OnboardingOrientationService.php:171-181` capped elapsed time to `max_heartbeat=30s` and threw `422` when a real viewer experienced a >30s network stall, while requiring `position === duration` (exact final second) with no wall-time floor.
3. **Single-session 409 lock:** `OnboardingOrientationService.php:157-159` blocked multi-tab/multi-device resume with `409 Conflict` instead of superseding the prior lease.
4. **Missing player controls & integrity checks:** `OnboardingWorkflow.tsx:672-726` lacked speed selection (`0.75x–1.5x`), WebVTT `<track>` captions, container fullscreen, `pagehide` `sendBeacon`, offline heartbeat queue, visibility pause, muted-playback check, and inactivity prompt.

## 2. Server-Authoritative Architecture
- **Pure Segment Validator (`app/Services/Employees/OrientationSegmentValidator.php`):**
  - Merges overlapping/adjacent `[start_s, end_s]` ranges.
  - Credits at most `clamp(mediaDelta, 0, wallDelta * min(rate, MAX_SPEED) * 1.15 + 2)`.
  - Flags `RATE_TAMPER`, `SEEK_JUMP_ATTEMPT`, `HEARTBEAT_GAP`, `HIDDEN_TAB`.
  - Evaluates completion against **coverage ≥ 98%**, **final 30s tail watched**, and **wall-time floor `duration / MAX_SPEED * 0.95`**.
- **Session Lease & Heartbeat API (`routes/api.php`):**
  - `POST /api/v1/onboarding/orientation/sessions` — issues single active session lease, supersedes prior active tabs/devices (`SESSION_SUPERSEDED`), returns `resume_at = max(0, verified_up_to - 5)`.
  - `POST /api/v1/onboarding/orientation/heartbeat` — monotonic `seq` (idempotent on replay), rejects client `completed` (`422`), records events, creates immutable `orientation_completion_records` with SHA-256 `evidence_hash`.
  - `GET /api/v1/onboarding/orientation/captions/{lang}` — WebVTT (`en`, `hi`).
  - `POST /api/v1/onboarding/orientation/employees/{employee}/override` — HR/Admin-only audited override (Manager/Employee receive `403`).
  - `GET /api/v1/onboarding/orientation/compliance` — HR/Admin status, coverage %, sessions, and flags report.

## 3. Configuration Keys (`config/onboarding.php`)
- `ONBOARDING_ORIENTATION_MIN_PLAYBACK_RATE` (default `0.75`)
- `ONBOARDING_ORIENTATION_MAX_PLAYBACK_RATE` (default `1.5`)
- `ONBOARDING_ORIENTATION_COMPLETION_COVERAGE_PCT` (default `98.0`)
- `ONBOARDING_ORIENTATION_END_TAIL_SECONDS` (default `30`)
- `ONBOARDING_ORIENTATION_RESUME_REWIND_SECONDS` (default `5`)
- `ONBOARDING_ORIENTATION_HEARTBEAT_SECONDS` (default `10`)
- `ONBOARDING_ORIENTATION_HIDDEN_PAUSE_SECONDS` (default `10`)
- `ONBOARDING_ORIENTATION_MUTED_CREDIT_LIMIT_SECONDS` (default `60`)
- `ONBOARDING_ORIENTATION_EVENTS_RETENTION_DAYS` (default `90`)

## 4. Runbook: Investigating Blocked Completion & HR Overrides
1. Check `GET /api/v1/onboarding/orientation/compliance` for the employee's `coverage_pct`, `remaining_ranges`, `total_wall_seconds`, and `flags`.
2. If `wall_floor_met` is false, the employee must play remaining uncredited time until `total_wall_seconds >= duration / MAX_SPEED * 0.95`.
3. For accessibility accommodations or verified technical failures, HR/Admin may issue an audited override via `POST /api/v1/onboarding/orientation/employees/{employee}/override` with a mandatory reason (≥ 10 characters).

## 5. PRD §3.7 Addendum (Acceptance Criteria)
- Duration: 60–90 minutes (recommended self-hosted MP4/HLS).
- Speed: `0.75×` to `1.5×` selectable; wall-time floor `duration / 1.5 × 0.95`.
- Completion: ≥ 98% timeline covered by server-verified segments + final 30s tail + wall-time floor.
- Captions: WebVTT (`en`/`hi`), CC toggle persisted, WCAG 2.1 AA keyboard/screen-reader accessible.

## 6. Open Decisions (with Recommended Defaults)
1. `MAX_SPEED`: `1.5×` (recommended).
2. Completion threshold: `98%` coverage + `30s` tail + `0.95` wall-floor tolerance.
3. Attention checks: 20-min inactivity prompt ON; random checkpoints OFF.
4. Working-time impact: Pre-joining onboarding excluded from attendance/payroll until DOJ.
5. Rewatch on new version: OFF by default unless HR sets `requires_rewatch = true`.
6. Hosting: Self-hosted private media/HLS strongly recommended over YouTube embeds for strict seek/rate enforcement.
7. Event log retention: `90` days for `orientation_playback_events`; completion records permanent.

## 7. Verification Scope & Manual Checklist
- Automated backend (`OrientationSegmentValidatorTest`, `OrientationVideoComplianceTest`) and frontend (`orientationPlayer.test.ts`, Vitest + `tsc` + `vite build`) suites are verified in CI.
- Live multi-browser (iOS Safari native fullscreen, Chrome Android, Safari macOS) and 500-viewer load testing require target devices/staging environment and should be verified using the QA checklist before production rollout of a 60–90 min HLS asset.
