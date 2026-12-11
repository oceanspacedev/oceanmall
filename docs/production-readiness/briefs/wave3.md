# Wave 3 briefs: integration and the open cross-vendor reviews

Written 2026-12-11 16:50 WIB. None of these five tasks is running: T3 refused `delegate_task` from
the resumed Claude session (`parent_not_active`). Dispatch them from a run that can delegate.
Each brief is: the two opening reads, the task section below, the shared rules, the report format.

## Opening lines of every brief

```
Read /Users/apriansyahrs/.claude/plugins/cache/t3-pstack/t3-pstack/2.11.0/skills/poteto-mode/worker.md before anything else. If that file is missing here, read skills/poteto-mode/worker.md in this host's t3-pstack plugin under ${CLAUDE_CONFIG_DIR:-~/.claude}/plugins/, ${CODEX_HOME:-~/.codex}/plugins/, ${T3CODE_HOME:-~/.t3}/userdata/providers/antigravity/*/config/plugins/, ${KIRO_HOME:-~/.kiro}/t3-pstack/, or ${XDG_CONFIG_HOME:-~/.config}/opencode/t3-pstack/.
```

Second line for the integrator: read `<plugin>/agents/poteto-agent.md` in full and act as it says,
with the poteto-mode skill path. Second line for a reviewer: read
`<plugin>/agents/thermo-nuclear-review-subagent.md` in full and act as it says, with the rubric
`<plugin>/skills/thermo-nuclear-review/SKILL.md`, and "no pull request exists: skip the PR
discussion step". `<plugin>` is `/Users/apriansyahrs/.claude/plugins/cache/t3-pstack/t3-pstack/2.11.0`.

## Shared rules

- Goal line: OceanMall, a Laravel 13 + Shopper store, is being proven ready for production launch.
  The owner asked for money and access boundaries to be verified and fixed on a local copy of
  their own application.
- Write only in the worktree named in the task. Never write to
  `/Users/apriansyahrs/Documents/Code/oceanmall` (the operator's checkout) or to another worktree.
- Open no pull request and push nothing (this overrides the playbooks' "Opening a PR" step).
- Never print a value from `.env`. Sandbox only. One heavy command at a time. Start no other agent.
- PHPUnit: `php -d memory_limit=1G vendor/bin/phpunit`. PostgreSQL 17 is the Docker container
  `oceanmall-qa-pg` on 127.0.0.1:54329 (user `oceanmall`, password `oceanmall_qa_local`, a
  throwaway local credential): put `DB_CONNECTION=pgsql` and the other `DB_*` variables in the
  process environment and use a database of your own.
- Reviewer: the lane agent has finished, so you may edit files in its worktree temporarily to
  prove a point, but end with `git rev-parse HEAD` and `git status --short` exactly as you found
  them. Commit nothing. For each commit: does it meet its criterion at the first place the system
  went wrong, which concrete inputs still break it (try them), does its regression test fail
  without the fix, was any assertion weakened, what else calls the changed code.
- Reviewer report: one section per commit with ACCEPT or CHANGES NEEDED, evidence with file:line,
  each failure case with the command or test that shows it, the smallest change that closes it,
  then `git status --short` and `git rev-parse --short HEAD`.

## Task 1: integrate the lanes into the candidate branch

Target: `claudeAgent/claude-opus-5-5 effort=xhigh` (sheet line bug-fix). Persona: poteto-agent.

- Worktree `/Users/apriansyahrs/Documents/Code/oceanmall-qa-lanes/candidate`, branch
  `qa/candidate`, app http://127.0.0.1:8180, PostgreSQL database `oceanmall_candidate`, Redis.
- It starts from the hub and already holds clean merges of `qa/l1-prepaid` and `qa/l6-integrity`.
- Merge next, in order, with `git merge --no-ff`: `qa/l2-cod-finance`, `qa/l3-admin-catalog`
  (contains `qa/l5-security`), `qa/l7-parity`. Not `qa/l4-android` (still running). Never
  `proposal/staff-2fa-enrolment`.
- Known conflict: `app/Integrations/Komerce/Services/KomerceDeliveryFulfillment.php`, lane L1's
  `1fd5414` (D-L1-003, Store Order `grand_total` is the order lines plus shipping) against lane
  L2's `dabca60` (D-L2-004, a COD parcel is booked at the checkout amount, `cod_value` equal to
  `grand_total`). Both were proven on the real sandbox. Keep both guarantees.
- Look for conflicts git does not report: `app/Actions/Orders/MarkOrderPaid.php` (L6 owns it,
  L2's `6ad6f7d` and `VerifyPaymentProof` rely on it), refund counting (L1 `a110abe`, L2
  `7aeddd9`), unpaid-order expiry (L6) against L1's cancel and pay-again paths, cart at sign-in
  (L1 `b0335c5`, and later L4 `351677c`).
- After the last merge: `composer install`, `npm ci`, `npm run build`,
  `git checkout -- resources/js/actions resources/js/routes`, `php artisan migrate --force`,
  `scripts/qa/services.sh restart`.
- Prove it: PHPUnit on SQLite and PostgreSQL; `npm run lint:check`; the storefront suite
  (`PLAYWRIGHT_BASE_URL=http://127.0.0.1:8180 npm run test:e2e`, after setting the warehouse map
  pin point); the three tests in `docs/production-readiness/reviews/l2-r1-probe-tests.php.txt`
  (keep them as real tests if they pass); on the sandbox one prepaid order and one COD order, each
  with coupon OCEAN10, each booked by Komerce for exactly the checkout total
  (`php artisan komerce:simulate-payment ORD-...` for the prepaid one);
  `php scripts/qa/reconcile.php` afterwards.
- A resolution that needs new code is its own commit `fix(integration): ...` with a test. Fix
  nothing else: record other failures.
- Deliverable: `docs/production-readiness/integration/candidate.md` with the merge log, each
  conflict (file, what each side wanted, what was kept, why), every check with command and result.

## Task 2: review the L2 and L3 fix rounds (written by Grok 4.7 and GPT-6.2 Astra)

Target: `claudeAgent/claude-opus-5-5 effort=high`.

- L2: worktree `.../oceanmall-qa-lanes/l2-cod-finance`, head `d0be5e3`, app :8120. Commits
  `7aeddd9` (D-L2-002), `68c2901` (server tests), `94b0a16` (D-L2-009), `dae5b61` (D-L2-010),
  `6ad6f7d` with test `fa30172` (D-L2-011).
- L3: worktree `.../oceanmall-qa-lanes/l3-admin-catalog`, head `fdb3c0c`, app :8130. Commits
  `16dbb4d` (merge of `qa/l5-security`, the two-factor reconciliation), `a9524bd`, `3419ece`
  (D-L3-004), `8b32ac8` (D-L3-001), `ddc915e` (D-L3-003), `1c6d642` (D-L3-009 first fix),
  `bbf73ce` (D-L3-010).
- Acceptance criteria: the first reviews, `docs/production-readiness/reviews/l2-r1.md` and
  `l3-r1.md` in the hub. Rerun each earlier failure case and say which are closed.
- Extra questions: does `6ad6f7d` agree with L6's `holdsCapture` in `MarkOrderPaid` (branch
  `qa/l6-integrity`, `c2643ad`), and what happens for a fully refunded order that is not
  cancelled. After `16dbb4d` and `3419ece`, do both guarantees hold: un-enrolled staff reach only
  their own account components, and enrolled staff must have entered a code this session whichever
  page they signed in on. What does `1c6d642` alone close and what stays open, in terms the owner
  can decide from. Do not review `proposal/staff-2fa-enrolment`.
- Run PHPUnit with `SHIPPING_COMBINE_ZONE_OPTIONS=false SHIPPING_FALLBACK_TO_ZONE_OPTIONS=false`.

## Task 3: review the L1 and L6 money fixes (written by a Claude model)

Target: `antigravity/gemini-4-neon thought_level=high`, or Grok 4.7 if Gemini has no quota.

- L1: worktree `.../oceanmall-qa-lanes/l1-prepaid`, head `7831ff7`, app :8110. Commits `e252089`
  (D-L1-002), `1fd5414` (D-L1-003), `a110abe` (D-L1-006), `b0335c5` (D-L1-001).
- L6: worktree `.../oceanmall-qa-lanes/l6-integrity`, head `000e26f`, app :8160. Commits
  `cb56d8e` (D-L6-01), `c2643ad` (D-L6-02), `8b0da3d` (D-L6-03), `80983cb` (D-L6-05).
- Criteria: D-L1-002 a coupon in the cart does not make courier choice re-quote for another item
  value, and the order gets booked. D-L1-003 Komerce receives `grand_total` equal to order lines
  plus shipping and to the checkout total; a stale quote is ignored. D-L1-006 a cancel with a
  refund ticket and then the recorded refund count once. D-L1-001 a signed-in customer sees the
  cart they left and no extra cart per sign-in; guest cart merge still works. D-L6-01 an order is
  never both cancelled and holding a new live charge. D-L6-02 a second paid charge on an order
  that holds a capture is recorded as a double payment, for Paid, PartiallyRefunded and for
  Refunded but not cancelled. D-L6-03 pay again is refused for an order paid or refunded while the
  request ran. D-L6-05 two checkouts with one coupon cannot deadlock and the usage limit holds.
- Use PostgreSQL for the L6 commits. Do not call the Komerce sandbox and do not restart services.

## Task 4: review the L5B access fixes (written by a Claude model)

Target: `cursor/grok-4.7 reasoning_effort=high`.

- Worktree `.../oceanmall-qa-lanes/l5-security`, head `d510d02`, app :8150 (SQLite). Commits
  `8e186f9` (D-L5-2), `991e6a7` (D-L5-1), `974a2f6` (D-L5-3), `80912af` (D-L5-4), `fde47a1`
  (D-L5-5), `c2d2730` (D-L5-6), `32f3c99` (D-L5-7). Lane notes in
  `docs/production-readiness/lanes/l5/`, probes in `e2e/readiness/l5/`.
- Criteria: D-L5-1 staff with a second factor cannot open any /cpanel page or Livewire action
  with a password alone, whichever sign-in page was used. D-L5-2 a non-staff or demoted user
  cannot replay a /cpanel Livewire snapshot. D-L5-3 the staff invoice needs the order read
  permission. D-L5-4 customer order pages and API responses carry no unit cost and no settlement
  figures. D-L5-5 cookies are Secure on https and sign-in still works on local http. D-L5-6 the
  headers are on every response and break nothing (payment return, /cpanel, downloads). D-L5-7 the
  reset-link form answers alike for any e-mail and still mails a real account.
- Extra: Grok reconciled these into `qa/l3-admin-catalog` (`16dbb4d`, `3419ece`). Say for each
  guarantee whether the reconciled form still holds it.

## Task 5: review the L7 parity fixes (written by Gemini and Grok)

Target: `acpRegistry_devin/gpt-6-2-astra-medium`, or Claude Opus 5.5 high.

- Worktree `.../oceanmall-qa-lanes/l7-parity`, head `1222b42`, app :8170 (PostgreSQL, Redis).
  Commits `926be54` (D-L7-001), `fc6051e` (D-L7-002), `a32a416` (D-L7-003), `02da10f`
  (D-L7-005), `d04dd94` (D-L7-006). `3f0da7b` was already accepted by Astra.
- Criteria: `926be54` every changed assertion still checks what it checked before and the suite
  is green on both databases. `fc6051e` the CI job would fail on a PostgreSQL-only fault and needs
  no secret. `a32a416` fixed order on PostgreSQL, nothing changes on SQLite, test fails without
  the fix. `02da10f` `config:cache` keeps the values and no `env()` outside config/ remains on
  that path. `d04dd94` under Octane and in a long-lived worker a CSA settings change is seen by
  the next request and job, one request's settings never reach another's, and the module stays
  inert without a key.

## Task 6: review the L4 fixes (written by SWE-2.1)

Target: any family other than SWE, for example `cursor/grok-4.7 reasoning_effort=high`.

- Worktree `.../oceanmall-qa-lanes/l4-android`, head `9d8c09d`, app :8140 (SQLite). Commits
  `351677c` (D-L4-003, a web sign-in without a guest cart adopts the customer's mobile cart) and
  `c0ccaef` (D-L4-004, destination search results stay above the keyboard in the mobile checkout).
- Criteria: after `351677c` a customer who signs in on the Web sees the cart they built in the
  app, a guest cart is still merged as AGENTS.md describes, and the checkout state that a cart
  change must void is still voided. Compare with lane L1's fix of the same fault, `b0335c5` on
  `qa/l1-prepaid`, and say which mechanism should survive. `c0ccaef` changes layout only.

## Addition to task 1 (20:25 WIB)

The candidate already holds L1, L6, L3 with L5B, and L7. Merging `qa/l4-android` conflicts in
`app/Providers/AppServiceProvider.php` and `app/Support/CustomerCart.php` (L4 `351677c` against
L1 `b0335c5`). Resolve it after the L2 conflict, keeping one mechanism and both lanes' tests.

## Already reviewed

- L5A dependency upgrade: verified by the hub on both databases, merged.
- L2 round 1 and L3 round 1: Claude Opus 5.5, `reviews/l2-r1.md` and `reviews/l3-r1.md`.
- L6 commits by Astra, reviewed by Grok 4.7: `45abe78` ACCEPT, `3bda2f1` ACCEPT, `6036d37`
  ACCEPT, `000e26f` ACCEPT, `13546dc` CHANGES NEEDED (the Midtrans classifier records the order
  total instead of the verified `gross_amount`, currency and `order_id`; Midtrans has no key here).
- L7 `3f0da7b`: accepted by Astra.
- Not reviewed by another vendor yet: L6's `e5786c7` (reconcile script) and the skill commits,
  L4's `351677c`, L1's `de37c58` (labels only).
