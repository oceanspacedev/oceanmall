# L5 open questions

## Q1. Which staff second factor does production use?

Today: `shopper.auth.require_two_factor` is on in production, `shopper.auth.2fa_enabled`
(`SHOPPER_ENABLED_TWO_FACTOR`) is off by default. With that default the /cpanel profile hides the
Shopper 2FA setup, and `EnsureStaffHasTwoFactor` sends staff to that page with "Aktifkan 2FA" anyway,
so staff can only enrol through the storefront's `/settings/security` (Fortify). Since D-L5-1 either
secret works and is asked once per session on `/cpanel/two-factor-challenge`.

Unclear: whether staff should enrol in /cpanel (then set `SHOPPER_ENABLED_TWO_FACTOR=true`; staff who
log in at /cpanel/login are then asked twice, once by Shopper and once by the app) or on the storefront
(then the profile warning should link to `/settings/security`).

Options: (a) set `SHOPPER_ENABLED_TWO_FACTOR=true` in production and have the app's step accept
Shopper's challenge; (b) keep it off and point the warning at `/settings/security`.

## Q2. Should staff accounts get a mobile API token with a password only?

Today: `/api/v1/auth/login` asks for a code only when the account holds the Fortify secret. An
administrator who enrolled in /cpanel (store secret) gets a customer token with the password alone.
The token reaches only the customer API (own orders, cart, addresses), not /cpanel, so it was left as
sign-in policy.

Options: ask the store secret too, refuse staff on the mobile API, or keep it.

## Q3. HSTS and a Content-Security-Policy

Today: since D-L5-6 the app sends X-Frame-Options, nosniff and Referrer-Policy. The repository has no
proxy config (README points at Nginx). HSTS belongs on the TLS terminator; a CSP needs the list of
third-party origins (Komerce payment pages, image hosts, ui-avatars.com used by /cpanel).

Options: add both in the Nginx site, or add a CSP in the app once the origin list is agreed.
