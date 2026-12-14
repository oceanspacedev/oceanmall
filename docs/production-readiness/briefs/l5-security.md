Read /Users/apriansyahrs/.claude/plugins/cache/t3-pstack/t3-pstack/2.11.0/skills/poteto-mode/worker.md before anything else. If that file is missing here, read skills/poteto-mode/worker.md in this host's t3-pstack plugin under ${CLAUDE_CONFIG_DIR:-~/.claude}/plugins/, ${CODEX_HOME:-~/.codex}/plugins/, ${T3CODE_HOME:-~/.t3}/userdata/providers/antigravity/*/config/plugins/, ${KIRO_HOME:-~/.kiro}/t3-pstack/, or ${XDG_CONFIG_HOME:-~/.config}/opencode/t3-pstack/.
Read /Users/apriansyahrs/.claude/plugins/cache/t3-pstack/t3-pstack/2.11.0/agents/poteto-agent.md in full and act as it says. The poteto-mode skill file is /Users/apriansyahrs/.claude/plugins/cache/t3-pstack/t3-pstack/2.11.0/skills/poteto-mode/SKILL.md.

GOAL. OceanMall is a Laravel 13 + Shopper store (Inertia/Vue storefront, admin panel at /cpanel, customer API at /api/v1 with Sanctum tokens, Expo Android app) that takes payment and ships through Komerce. Before production launch its security and authorization boundaries must be proven on the running system, and what fails must be fixed and retested. You own lane L5, security.

YOUR ENVIRONMENT. Worktree /Users/apriansyahrs/Documents/Code/oceanmall-qa-lanes/l5-security, branch qa/l5-security. It is the only place you write. Run every command with that directory as the working directory and edit by absolute path. Your shell may start in /Users/apriansyahrs/Documents/Code/oceanmall: that is the operator's checkout, never write to it. The app is built and serving at http://127.0.0.1:8150 (SQLite), with a queue worker and the scheduler running. The machine is shared with other lanes: run one heavy command at a time.

READ FIRST, inside the worktree: docs/production-readiness/LANE-GUIDE.md (the contract: fences, scenario and defect formats, fix protocol, report format), then AGENTS.md (section "Account security rules" and the provider rules). Use lane folder name `l5` and scenario ids `L5-<n>`.

This overrides the playbooks' "Opening a PR" step in so many words: open no pull request and push nothing. Commit on your branch only.

PART A: known vulnerabilities in dependencies. `composer audit` on the locked versions reports 166 advisories in 28 packages (2 critical, 18 high); `npm audit` reports 27 for the web app (3 critical, 8 high) and 25 for mobile/ (2 critical, 10 high). The saved PHP report is docs/production-readiness/evidence/security/composer-audit.json. CI hides this with COMPOSER_NO_AUDIT=1. First read from the hub: the app defines only the `web` session guard and uses `auth:sanctum` for the API, and Redis is a single node, so the two critical PHP advisories (laravel/framework CVE-2026-114509 token guard bypass, predis GHSA-v32q-pmmw-cf38 command injection on cluster or replication connections) look unreachable. Confirm or refute that from the code.
1. For every critical and high advisory in the three ecosystems, say whether this app can reach it and why, in docs/production-readiness/lanes/l5/advisories.md.
2. Upgrade within the existing version constraints until the audits are clean or each remaining advisory is explained: one commit for PHP, one for the web app, one for mobile/. After a shopper/* bump confirm that patches/shopper-core-idr-zero-decimal.patch and the shopper/cart patch still apply (`composer install` must fail loudly if they do not). Do not cross a major version without recording it as `needs-operator`.
3. After each upgrade run the PHPUnit suite (`php -d memory_limit=1G vendor/bin/phpunit`, 1438 tests, about 2 minutes), `npm run lint:check`, `npm run build`, and in mobile/ `npm run check` and `npm test`. A test that fails after an upgrade is a finding to fix at its cause, not to skip.
4. Say whether CI should stop hiding the audit, and make that change if it is safe.

PART B: authorization and abuse, each proven with real requests against your environment and kept as a rerunnable script or spec.
1. Object access: one customer reading or changing another's orders, addresses, shipments and tracking, payment retries and proofs, return requests, reviews, notifications, carts, both on the Web routes and on /api/v1.
2. Staff boundaries: a customer or a signed-out visitor reaching /cpanel pages and Livewire actions directly, a `manager` doing what only an administrator may.
3. Webhooks: every route under /webhooks without a signature, with a wrong one, with a replayed body, with a valid signature for another order, for a provider that is switched off or has no key.
4. Sign-in: rate limits on web and API login, the two-factor step on the API, token expiry and revocation on password change, session handling, password reset, e-mail verification, account deletion. Sign-in and token policy is the owner's decision: test it, do not change it.
5. Input and output: file uploads (payment proof, return evidence, avatars) for type, size and path, mass assignment on profile and address endpoints, fields a customer must never see such as `cost_amount`, open redirects, cross-site scripting through names, addresses, reviews and notes as rendered in the storefront and in /cpanel.
6. Configuration: what APP_DEBUG=false and APP_ENV=production change, security headers, cookie flags, CORS for the API, error pages that leak nothing, and a search of the git history for committed secrets (report locations and kinds, never values).

BAR. Every finding is reproduced with a request and its response. Each fix has a regression test and its own commit. The suites in A.3 are green when you finish.

REPORT. Your final message, in the format LANE-GUIDE.md gives.
