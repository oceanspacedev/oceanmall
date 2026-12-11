# OceanMall production readiness: run plan

This folder is the durable state of the readiness run. A new session resumes from here:
read this file, then the last rows of `decisions.tsv`, then `scenarios.tsv` and `defects.tsv`.

- Branch: `qa/production-readiness`, cut from `origin/staging` at `de63c69` on 2026-12-11.
- Worktree: `/Users/apriansyahrs/Documents/Code/oceanmall-qa` (the operator's own checkout is never written to).
- Live report: [`REPORT.md`](REPORT.md). Setup steps: [`SETUP.md`](SETUP.md).
- Scenario matrix: [`scenarios.tsv`](scenarios.tsv). Defects: [`defects.tsv`](defects.tsv). Decision trail: [`decisions.tsv`](decisions.tsv).
- Who is running what: [`agents.tsv`](agents.tsv). Lane contract: [`LANE-GUIDE.md`](LANE-GUIDE.md). Lane worktrees: `/Users/apriansyahrs/Documents/Code/oceanmall-qa-lanes/<lane>`.
- An hourly audit is scheduled on the T3 thread that started the run. It re-reads this folder, replaces stuck lanes, integrates finished ones and starts the queued lanes.

## Goal

Prove that OceanMall can run as a real commerce business, from a customer's first visit through
fulfilment, finance and after-sales, on the existing Web and Android apps, before production launch.
No rebuild and no unneeded architecture change.

## Done means (all true at one commit of this branch)

| # | Criterion | Check that can fail |
|---|---|---|
| 1 | Local setup is reproducible | `scripts/qa/from-zero.sh` exits 0 in a fresh worktree and the storefront answers 200 |
| 2 | Web and Android build and run | `npm run build` exits 0; the Android build exits 0; the app signs in on an emulator against the local backend |
| 3 | Launch-critical flows verified | every `critical=yes` row in `scenarios.tsv` is PASS with an evidence path; no FAIL |
| 4 | Komerce sandbox validated | every Komerce row is PASS on the real sandbox, or labelled mocked / production-only / blocked with the cause |
| 5 | Data stays consistent | the reconcile check reports zero mismatches for orders, payments, stock and ledgers; Web and Android show the same orders |
| 6 | Money and stock are right | totals, discounts, shipping, refunds and stock movements match hand-computed expectations in the scenarios |
| 7 | No release blockers | no open `critical` or `high` row in `defects.tsv` |
| 8 | Security boundaries hold | every authorization scenario is PASS |
| 9 | Failure and recovery behave | every failure/recovery scenario is PASS |
| 10 | Nothing regressed | PHPUnit, ESLint, vue-tsc, mobile check + tests and the Playwright suite are green at that commit |
| 11 | Risks documented | `REPORT.md` has every section and ends with GO, CONDITIONAL GO or NO-GO |

A scenario is PASS only with evidence produced by driving the real surface (browser, emulator,
sandbox API, database). A green unit test alone is not a PASS.

## Rules of the run

- Sandbox only. Payment and Delivery calls go to `api-sandbox.collaborator.komerce.id`. No production transaction, no deploy.
- Keys live only in the gitignored `.env`. They never enter git, logs, reports or agent briefs.
- The operator's checkout at `/Users/apriansyahrs/Documents/Code/oceanmall` is read-only for this run. Its `.env`, database and uncommitted work stay as they are.
- Fixes land as commits on `fix/*` branches, each with a regression test and a review by a model from another vendor, then merge into this branch. Nothing is pushed to `staging` and no PR merges without the operator.
- No assertion is weakened and no validation bypassed to make a check pass.
- An unclear business rule is escalated in `REPORT.md`, not invented.
- The operator reads Bahasa Indonesia (asked on 2026-12-11). Every message to the operator, `REPORT.md` and `SETUP.md` are written in Indonesian. Files for agents (this plan, `LANE-GUIDE.md`, briefs, the TSV files, commit messages) stay in English.

## Rigor

High for money, stock, authorization and provider code: reproduction first, root cause named, regression test, cross-vendor review, affected scenarios rerun.
Normal for presentation defects: fix, check on the real screen, rerun the scenario.

## Phases

Riskiest unknown first. Each box closes only with a decision-trail row that carries evidence.

- [x] **P0 Frame.** Plan, trail, report skeleton.
- [x] **P1 Environment from zero.** Install, configure, migrate, seed, build, serve, queue, scheduler. Baseline every automated suite. Fix the red CI on `staging`. Done 2026-12-11: six environments, PHPUnit 1438/1438, see `SETUP.md`.
- [x] **P2 Komerce sandbox.** Probe each product with the real keys. Record which capabilities are entitled. Done 2026-12-11: Cost, Delivery, Payment entitled; QRISLY not configured.
- [ ] **P3 Android.** Emulator, build, launch, sign in against the local backend. Owned by lane L4 (running).
- [ ] **P4 Business map.** Each lane maps its own scope from the code into `lanes/<lane>/inventory.md` and writes its scenarios before running them. The hub merges them into `scenarios.tsv`.
- [ ] **P5 Scenario lanes.** Each lane owns complete cross-role lifecycles on its own app instance and database.
  - [ ] L1 Prepaid lifecycle: VA / QRIS, paid, fulfilment, tracking, received, review; expiry, cancel, refund.
  - [ ] L2 COD and manual transfer: COD rules and remittance, payment proof, returns, refunds, finance reconciliation.
  - [ ] L3 Catalog, inventory, promotions, admin operations, roles and permissions.
  - [ ] L4 Android customer journeys and Web/Android synchronisation.
  - [ ] L5A Dependency advisories and upgrades. L5B Authorization and access boundaries, API contract.
  - [ ] L6 Data integrity: money, stock, concurrency. Includes the formal check of the order/payment state machine.
  - [ ] L7 Production parity: PostgreSQL, Octane, config cache, scheduler, queue, production seed.
- [ ] **P6 Fix and retest.** One owner per defect, independent review, merge, rerun.
- [ ] **P7 Close.** Full regression at the final commit, report, trail audit, cross-model review of the trail, recommendation.

## Queue (work waiting for a provider)

Recovery dispatch on 2026-12-11 after the operator explicitly authorized alternative models:
Claude L4, L6, FIX-L2L3 and L7 round 3 are confirmed failed on quota and cancelled before replacement.
L1 completed; its report is available and must not be restarted as a failed task.
Four asynchronous replacements were accepted with status `starting` (execution and quota not yet verified):
L4 = acpRegistry_devin/swe-2-1-medium; L6 = acpRegistry_devin/gpt-6-2-astra-medium;
FIX-L2L3 = cursor/grok-4.7; L7 initially = cursor/gemini-4-neon. All request high reasoning.
Update: Cursor rejected Gemini as not included in weekly usage. Its delegate was cancelled and replaced by cursor/grok-4.7 (L7 round 5, accepted as starting). No credits purchased. L7 and FIX-L2L3 now share a model family, so they cannot independently review each other's sensitive fixes.
Each continues its exclusive existing lane worktree, preserves uncommitted work, and leaves hub integration to the parent.
No replacement may start subagents. Cross-family review is still required for sensitive fixes; a different provider running the same model family is not independent review.
Prior direct Codex and Antigravity quota failures are not assumed resolved. Completion wakes the parent; do not poll replacements.

| # | Work | Needs | Notes |
|---|---|---|---|
| Q1 | Review by another vendor of fixes written by Claude lanes: L6 payment races, L5B sign-in and access, then L1 and L4 | Gemini or Codex | Payment state and account access fixes may not merge without it |
| Q2 | L2 and L3 fix rounds from `reviews/l2-r1.md` and `reviews/l3-r1.md` | started 13:22 WIB as FIX-L2L3 on Claude Opus 5.5 (high) | Written by a Claude model on top of reviews by a Claude model, so its commits join Q1: review by another vendor before any merge |
| Q3 | L3 scenarios L3-014 to L3-032 | next free Claude slot, or Codex | Branch `qa/l3-admin-catalog`; unreviewed wip specs in `1f80add` |
| Q4 | L7 remaining work | started 13:28 WIB as L7 round 3 on Claude Opus 5.5 (xhigh) | Its own fixes join Q1 |

## Known limits found while grounding

| Limit | Effect | Handling |
|---|---|---|
| Komerce cannot call a laptop, and no tunnel tool is installed | Real webhook delivery cannot be observed locally | Webhook endpoints are exercised with locally signed replays and `komerce:simulate-payment`; real delivery is reported as NOT TESTED unless a tunnel URL is registered in Collaborator |
| QRISLY has never been set up | QRISLY stays off; QRIS goes through the Payment API, which needs nothing more | `qris_id` is not a Komerce-issued key: per docs/official-contracts/qrisly-v1.md it is returned when the store uploads its own static QRIS image once. Verify QRIS through the Payment API. QRISLY is out of scope unless the operator sends that image |
| The attached phone shows `unauthorized` in adb | It cannot be driven | An emulator is created from the installed Android 36 image |
| T3 device hub is off for this environment | T3 device tools are unavailable | adb and Maestro are used directly |
| Docker (OrbStack) was not running | No local PostgreSQL | Started on 2026-12-11; PostgreSQL 17 runs in the container `oceanmall-qa-pg` |
| The Codex provider refuses briefs that describe security testing | A Codex agent cannot run authorization tests | Authorization testing runs on Claude (lane L5B); Codex keeps dependency upgrades (lane L5A) |
