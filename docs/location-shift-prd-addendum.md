# PRD Addendum — Shift, Location and Work-Time Decisions

**Paste target:** replace/extend PRD section 5.2 after HR, IT, privacy and management approve the open policy decisions. The text below describes the intended contract; it does not claim every criterion is implemented today.

## 5.2 Location, shift, WFH and overtime policy

The server is authoritative for sign-in eligibility and work-time countability. It resolves the employee's effective shift instance, work timezone, office assignment, holiday/leave, approved WFH or official-duty approval, and current policy version. Client clocks and client-supplied policy values never decide whether work counts.

Shift windows are half-open: `PRE_SHIFT` is before the assigned start, `IN_SHIFT` is `[start, end)`, and `POST_SHIFT` starts exactly at the assigned end and ends at the configured overtime cutoff. Overnight shifts use their assigned start/end instants and do not change policy at midnight.

During pre-shift and in-shift windows, the employee must have verified presence in the effective assigned office, an active approved WFH authorization, or an approved official-duty authorization. Outside access without an applicable approval is denied and creates no attendance session. Unknown, stale, inaccurate or conflicting location is never countable. The employee must receive a clear reason and a safe next action.

After shift end, remote sign-in may be allowed until the next-shift cutoff. Overtime does not become credited merely because a session is allowed: the configured countable base-shift threshold must first be met or a specifically configured approved leave/half-day exception must apply. Overtime outside standing approval caps remains pending for authorized manager review. Weekend/holiday overtime remains pending until the approved policy defines paid time or comp-off.

Location collection is limited to attendance verification. On desktop, location is requested only for an active office System Work session after the employee enables sharing. Remote/WFH work must not request or transmit GPS. The server verifies the sample against the effective office geofence and records the policy decision separately from immutable raw activity evidence. Unknown or non-countable time is retained with its reason but excluded from work totals and costing exports.

WFH and official-duty eligibility is effective-dated and revocable. Once a revocation is effective, following intervals use the no-approval rules. Retroactive corrections, policy edits and manual overrides create new audited decisions/adjustments; they never rewrite raw activity evidence.

## Measurable acceptance criteria

1. A request at exactly shift start is `IN_SHIFT`; one millisecond before is `PRE_SHIFT`. A request at exactly shift end is `POST_SHIFT`; one millisecond before is `IN_SHIFT`.
2. Outside login in pre-shift/in-shift with no effective approval is denied, creates no session, and exposes a user-facing next action.
3. Verified office, active WFH and approved official-duty cases are countable only for instants covered by the relevant effective assignment/approval.
4. Submitted, expired, revoked, wrong-date and out-of-window approvals do not authorize work.
5. Unknown/stale/inaccurate evidence never contributes to work, TCR, productivity or costing totals.
6. A work interval spanning shift, approval, break or cutoff boundaries is split or separately evaluated at each boundary; half-open boundary semantics are consistent.
7. Three consecutive recent outside samples change a confirmed office state to outside; one outside sample between inside samples does not. A confirmed outside interval is non-countable until inside is verified again.
8. Location sharing off, denied permission, stale samples, invalid accuracy and missing office configuration fail closed for office verification without collecting remote GPS.
9. The desktop app never restores authorization after restart from a saved token alone; it requires a new validated browser handoff and server lease.
10. The base-shift threshold is calculated from countable in-shift time only. Overtime before that threshold is not credited and carries `BASE_SHIFT_INCOMPLETE`.
11. Approved standing overtime caps are calculated per employee/day and ISO week; excess is pending and visible to the authorized reviewer. Weekend/holiday overtime is pending until policy says otherwise.
12. MFA completion re-evaluates current shift, office/WFH/field-duty eligibility before session creation.
13. Raw activity intervals are immutable. Re-evaluation appends policy decisions and an audit record containing actor/reason/version for any manual override.
14. Duplicate activity events do not create duplicate raw intervals or policy decisions. Distinct heartbeat evaluations remain separately timestamped.
15. Employee-facing errors contain no sensitive coordinates or credentials. Raw coordinates are accessible only to explicitly authorized roles and are audit logged.
16. Integration tests cover login, MFA, heartbeat, activity upload, WFH grant/revoke, breaks, overnight shifts, multiple devices, approvals, TCR and costing. Regression runs use isolated TLS-protected MySQL and never production/Aiven.
17. All policy matrix rows pass automatically, including live office/WFH boundary checks, before release approval. Live hardware results and the approved location retention report are attached to the release review.

## Release gate

Do not enable this policy for production payroll/costing until management approves the open policy decisions, the versioned admin configuration and retention controls exist, the missing integrations are implemented, all automated acceptance and regression tests pass on the isolated approved MySQL environment, and the real office/home tests are documented. Current implementation is partial; the engineering status is in `docs/location-shift-policy.md`.
