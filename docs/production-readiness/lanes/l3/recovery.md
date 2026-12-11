# L3 final handoff - ISSUES (2026-12-11)

32 scenarios: **21 PASS, 1 FAIL, 0 BLOCKED, 10 NOT TESTED**. PASS means the registered story, not the entire feature area. Initial 001-013 evidence is inherited, not a fresh replay. See the [recovered results](evidence/recovery-surface.txt) for the six reported passes, final 023 result, warehouse trace, guarded sandbox checkout and tax failure.

## Unfinished scenarios

| ID | What still needs evidence |
|---|---|
| 017 | UI move, stock, audit and staff identity passed. Direct HTTP surface, insufficient stock, labelled parcel, unauthorized manager and independent shipping-total/variance check not verified together. Not counted as a full pass. |
| 018, 019 | Cpanel percentage coupon through order/cancellation/release; fixed IDR amount including subtotal cap. |
| 025, 026 | Zone/manual carrier and payment toggles through checkout **and footer**. Shipping provider switching in 024 is not evidence for these. |
| 027 | FAIL against the existing pre-address expectation. Exclusive label changes but tax is not yet included. Verify addressed cart and checkout totals; operator to decide pre-address presentation, not the runner. No tax code changed. |
| 028, 029 | Public legal pages vs cpanel content (028 is noncritical); customer creation/search/anonymization and token revocation. |
| 030, 031, 032 | Review/report moderation lifecycle; dashboard reconciliation against PostgreSQL and finance gate; CSA unconfigured UI/CLI/event behavior. |

## Independent diff review

- `1c6d642` (D-L3-009): enabling alone no longer marks the dedicated passed-session flag. The regression covers rejected code, panel still closed, then valid current code and dashboard access. **Not signed off as proving possession of the new store authenticator in every case**: the enrollment controller uses the ordinary verifier, which also accepts recovery codes and a confirmed Fortify factor. Enrolment is session-scoped, and the store secret is already persisted. Interrupted enrollment/fresh-session recovery and factor replacement are not covered by that regression. Parent security review needed before claiming the stronger guarantee; preserve ordinary recovery semantics. The old browser artifact predates this commit.
- `619a032` alone did not close profile-origin slide-overs. `3419ece` checks component identity on the update request, not just the profile path. The [pre/post kernel evidence](evidence/two-factor-profile-slide-over.txt) distinguishes the earlier failure from the resulting refusal. No security settings were relaxed for this recovery.
- `1e4338e`/`99b09ed` corrected team and role gates; `8b32ac8` additionally enforces admin-only invites at mount and store. `a9524bd` aligns protected-role tests with Shopper 2.12. `068cae0` was insufficient for invoice detail; L5's `974a2f6` (merged via `16dbb4d`) requires read access, and `ddc915e` adds the browse-only regression. Order-list permission is not invoice permission.
- Other R1 notes: `6a802ef` staff login, `fd49f5c` Livewire listeners, `bfeed6e` unpublished cart updates. No new closure claimed for duplicate toasts, suspended-login messaging/localization, published-product positive test, null publication-date disagreement or the unlinked analytics route (D-L3-007). Deployment/session compatibility with Shopper 2.12 is not established by a local green suite.
- `bbf73ce` persists Grok's prefix fix and server regression. Parent settings save previously overwrote the normalized prefix. The rerun verified DB, reload and printed invoice. The parent still writes raw form state before the normalized tax settings; the two phases are not atomic. No concurrency guarantee is claimed. Earlier browser code did not back up legal name/default currency; original values from before that run are not known. The corrected spec backs them up for future runs.
- `7072d4b` preserves the incoming harness changes and adds warehouse synchronization, exact actor check and fixture assertions. No production warehouse, stock, authorization, provider or payment logic changed in recovery. Previous coupon results are evidence of eligibility, not of abuse protection or admin creation: the lane-only fixture clears the coupon limiter between bursts.

## Enrollment review follow-up (uncommitted, D-L3-009 still open)

The re-review accepted findings 3/4/5 and reopened 1/2/6. The follow-up on top of `d7c0680` is uncommitted, not independently signed off. A 15-minute grant identifies the exact pending ciphertext; the profile, challenge, promotion and cancel enforce it. Passing an existing factor admits both HTTP and Livewire while preserving the owner's confirmation link. A lost first-time setup can be restarted with the current password, not recovered from its old QR. A replacement still needs a confirmed factor. Evidence and diff boundary: [d-l3-009-enrollment-review-fixes.txt](evidence/d-l3-009-enrollment-review-fixes.txt).

Two independent PHP processes exercised 11 PostgreSQL 17.12 lock waits on an isolated scratch database. Confirmation promotes the recovery set from the locked row. Shopper login, the mobile API, Fortify web login and the panel now consume recovery codes under the same user-row lock. Legacy confirmed-column attempts and account-wide session/token revocation stay undecided in [questions.md](questions.md). No legacy rows were cleared. The ten unfinished scenarios in the table above were not rerun. Parent independent review is still required before D-L3-009 can close.

## Checks and provenance

From `qa/l3-admin-catalog`, initial HEAD `1c6d6427f268896d9fabd25d9794d5aeebb694be`:

```sh
php -d memory_limit=1G vendor/bin/phpunit --filter 'GeneralSettingsPrefixTest|StaffTwoFactorEnrolmentConfirmTest|StaffTwoFactorEnforcementTest|CpanelTwoFactorLivewireTest|CreateTeamMember|InvoicePermission'
php -d memory_limit=1G vendor/bin/phpunit --filter 'StaffTwoFactorSetupComponentsTest|CpanelTeamInviteAdminOnlyTest|StaffInvoicePermissionTest'
SHIPPING_COMBINE_ZONE_OPTIONS=false php -d memory_limit=1G vendor/bin/phpunit --do-not-cache-result
```

7 tests/48 assertions and 8 tests/29 assertions in the filters (overlapping); full PHPUnit 1478/1478, 10839 assertions, with the prefix change. Targeted ESLint and `php -l e2e/readiness/l3/fixtures.php` passed. No fresh repository-wide frontend check. Six tracked files were already edited and the prefix regression was untracked on arrival. Three generated Csa/Foundation/integrations JS directories remain untracked and untouched.

Original implementation: Gemini, with prior GPT/Claude and L5 integration work; previous recovery Grok 4.7. Independent audit and warehouse test correction: OpenAI GPT-6.2 Astra Medium. No delegate started; no parent approval inferred. No production request, push or hub-register change by recovery.
