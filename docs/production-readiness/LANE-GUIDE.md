# Lane guide

Read this whole file before you start. It is the contract for every lane of the OceanMall
production readiness run. Your brief names your lane, your environment and your scope.

## The goal

Prove that OceanMall can run as a real commerce business before launch: a customer's first visit,
checkout, payment, fulfilment, delivery, after-sales, and the staff work behind each step
(warehouse, finance, customer service, administration). The Web app and the Android app already
exist. Nothing is rebuilt and no architecture changes unless a defect leaves no smaller fix.

A feature is not working because its code exists, and not because a unit test passes. It works
when you drove it on the real surface and saw the right result in every place it should land.

## Your environment

You own one git worktree with its own database, port, queue worker and scheduler. It was built
from zero by `scripts/qa/from-zero.sh`. Your brief gives its path and URL.

- Start, stop, check: `scripts/qa/services.sh up|down|restart|status`. The queue worker is
  `queue:work`, so run `restart` after any PHP change, or your fix is not what the worker runs.
- Process output: `storage/logs/qa/*.out`. Application log and every outgoing mail
  (`MAIL_MAILER=log`): `storage/logs/laravel.log`.
- Seeded accounts: admin `admin@oceanmall.test` / `password123` at `/cpanel`, customer
  `customer@oceanmall.test` / `password123`. Create the other people your scenarios need
  (more customers, staff with the `manager` role, and any role the code defines).
- The `.env` holds real Komerce sandbox keys. Payment and Delivery go to
  `api-sandbox.collaborator.komerce.id`. Shipping Cost goes to `rajaongkir.komerce.id`, which has
  no sandbox and a daily request quota shared by every lane: never loop over destination or cost
  lookups, and reuse an address once it has a destination.
- A sandbox payment page cannot be completed and Komerce cannot call a laptop. Mark an order paid
  with `php artisan komerce:simulate-payment ORD-...`, which runs the real paid path. Exercise
  webhook endpoints by sending requests signed with your `.env` `KOMERCE_WEBHOOK_SECRET`.
  Say in your evidence which of the two you used. Neither is a real provider callback.
- The seeded warehouse has no map pin point, and Komerce Delivery quotes need one. Setting it in
  `/cpanel` is part of store setup and is itself a scenario.
- `php artisan komerce:capabilities`, `providers:status` and `komerce:uat` show what the sandbox
  account allows.
- Existing tools to reuse before writing new ones: `e2e/` (Playwright, `npm run test:e2e`),
  `scripts/live-*-uat.php`, `scripts/deploy-qa-storefront-e2e.php`, `mobile/TESTING.md`,
  `tests/Feature/E2E/`. Read `AGENTS.md` at the repository root first: it lists the business
  rules the team already wrote down.

## Known sandbox behaviour

Observed on this account in October 2026. Confirm before you rely on it, and report what changed.

- After Store Order and Request Pickup, a Delivery order reads `Dipacking` with an empty `awb`.
  After Cancel Order it reads `Batal`.
- The sandbox does not issue an AWB by itself, and Print Label answers HTTP 500 `awb not found`
  until one exists. Label printing and courier tracking may therefore only be reachable through a
  signed webhook replay. If so, mark the real-provider part `BLOCKED` and say what the replay covered.
- Pickup requests for JNE came back `failed` with no reason while J&T EZ succeeded on the same route.
- Payment API: a virtual account is created `PENDING`, cancels once, and a second cancel answers
  HTTP 400. A QRIS made through the Payment API also reads `PENDING`, but its cancel answered HTTP 404.
- Delivery `tariff/api/v1/calculate` rejects `item_value <= 0`.

## Owner decisions

These are the owner's calls. Never change them; record a `needs-operator` defect or a question.

- Sign-in and token policy. One device per account is intentional (`mobile/TESTING.md`).
- Legal text, prices, fees, refund and return policy, and which providers the store sells through.

## Fences

- Write only inside your own worktree. Never write to `/Users/apriansyahrs/Documents/Code/oceanmall`
  (the operator's checkout), to the hub worktree, or to another lane's worktree.
- Never print, log, commit or paste a value from `.env`. Check a key by name or by length.
- Sandbox only. No production host, no deploy, no `git push`, no pull request.
- Commit with explicit paths. Never `git add -A` or `git add .`: every `npm run build` rewrites
  tracked files under `resources/js/actions` and `resources/js/routes`. Restore them with
  `git checkout -- resources/js/actions resources/js/routes` and never commit them.
- Never weaken an assertion, skip a test, bypass validation, hide an error or remove a feature to
  get a pass.
- Never invent a business rule. When the code and the documents do not settle what should happen,
  record the question (see "Open questions") and test what the code does today.
- Start no other agent.

## Work loop

1. **Map your scope from the code.** Routes, controllers, actions, Livewire components, policies,
   jobs, listeners, scheduled commands, config. Write what you find to
   `docs/production-readiness/lanes/<lane>/inventory.md`: features, roles, business rules with
   `file:line`, and how the pieces connect. Keep it short enough to read in ten minutes.
2. **Write scenarios before running them**, in `docs/production-readiness/lanes/<lane>/scenarios.tsv`.
   A scenario is one complete business story with an observable end, for example "customer pays by
   VA, warehouse ships, customer confirms receipt, finance sees the settled order". Cover the
   failure and recovery paths, not only the happy path. Mark `critical=yes` when the store cannot
   launch if the scenario fails.
3. **Run each scenario on the real surface.** Web flows in a real browser through Playwright
   specs named `e2e/readiness/<lane>/*.readiness.ts`, run with
   `QA_BASE_URL=<your URL> npx playwright test -c e2e/readiness/playwright.config.ts <lane>`.
   Keep them lint-clean (`npx eslint e2e/readiness`): CI lints the whole repository.
   Provider calls against the sandbox. Then check every downstream effect where it lands:
   database rows, stock, ledgers and exports, notifications and mail, the other role's screen.
4. **Record the result.** One status per scenario and an evidence path.
5. **For every defect, fix and retest** (see below).
6. **Commit as you go**, small commits, so a replacement agent can continue from your branch.

Run launch-critical scenarios first. If time runs short, an honest NOT TESTED beats a guessed PASS.

## Scenario file

Tab-separated, one header row, single-line cells:

`id  critical  title  roles  steps  expected  status  evidence  notes`

- `id`: `<LANE>-<number>`, for example `L1-007`.
- `status`: `PASS`, `FAIL`, `BLOCKED` or `NOT TESTED`. Nothing else.
  - `PASS` needs evidence produced by driving the real surface. A passing unit test, a code read
    or an HTTP-faked test is not a PASS.
  - `FAIL` links a defect id.
  - `BLOCKED` names the outside cause, such as a missing credential or a provider outage.
- `evidence`: a path that resolves, such as a spec file, a screenshot or a saved command output
  under `docs/production-readiness/lanes/<lane>/evidence/`. Use `.txt` for text: `*.log` is gitignored.
  Keep traces and videos out of git.
- In `notes`, say when a provider step was simulated (`simulate-payment`, signed replay) and when
  it was the real sandbox.

## Defects

Record each in `docs/production-readiness/lanes/<lane>/defects.tsv`:

`id  severity  status  area  title  evidence  root_cause  fix  regression_test  scenario`

- `id`: `D-<LANE>-<number>`. `severity`: `critical` (money lost, data corrupted, security breach,
  store cannot sell), `high` (a launch-critical flow breaks for some users, wrong money or stock in
  a reachable case), `medium`, `low`.
- `status`: `open`, `fixed` (fix committed, regression test passes, scenario rerun passes) or
  `needs-operator`.

For each defect:

1. Reproduce it and save the evidence.
2. Find the root cause: the first place the system does the wrong thing. A guard at the place where
   it surfaced is a fix only if the state it guards against is legitimate. Check for the same
   fault elsewhere and fix the pattern.
3. Write the failing regression test first, then the smallest safe fix. Follow the conventions in
   `AGENTS.md`: portable SQL because production is PostgreSQL, the provider module boundaries,
   `OperatorSwitch` selling versus servicing.
4. Run `php -d memory_limit=1G vendor/bin/phpunit` for the affected test folders, then the full
   suite before you report. `npm run lint:check` and `npm run types:check` for front-end changes.
5. **One commit per defect**, holding the fix and its test and nothing else:
   `fix(<area>): <what changed> (D-<LANE>-<n>)`. The hub cherry-picks these commits, and a model
   from another vendor reviews each one, so keep them self-contained.
6. Rerun the scenario and every scenario the fix could touch. Then set `status=fixed`.

A fix that needs a product decision, a schema redesign or a change to how a provider is integrated
is `needs-operator`: describe the options and stop there for that defect.

## Open questions

`docs/production-readiness/lanes/<lane>/questions.md`: one entry per unclear business rule, with
what the code does today, why it is unclear, and the options. Keep going with the rest.

## Your final report

End with a message that stands alone:

- `PASS`, `ISSUES` or `BLOCKED`.
- Counts per status, and the list of launch-critical scenarios that are not PASS.
- Each defect: id, severity, status, one line, the fix commit SHA.
- What you did not reach.
- The output of `git log --oneline qa/production-readiness..HEAD` and of `git status --short`.
