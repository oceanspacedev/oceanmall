# L5A verification

## Audit results

Run `composer audit --locked --format=json` and `npm audit --json` in the root. Run `npm --prefix mobile audit --json` for mobile.

| Tree | Before | After |
| --- | --- | --- |
| PHP | 166 advisories across 28 packages, 2 critical and 18 high | 2 moderate development advisories, 0 production advisories |
| Web npm | 27 package findings, 3 critical and 8 high | 14 moderate |
| Mobile npm | 25 package findings, 2 critical and 10 high | 17 findings, 6 high and 11 moderate |

See [advisory applicability and remaining findings](advisories.md) and [all major and minor version changes](version-changes.md). Composer counts individual advisories. npm counts affected packages, including packages affected through another dependency.

The PHP runtime audit used `composer audit --locked --no-dev --abandoned=report --format=json`. Composer still reports `dragon-code/contracts`, `dragon-code/support`, `laravel-lang/native-country-names`, `laravel-lang/native-currency-names`, and `laravel-lang/native-locale-names` as abandoned. They come through Laravel Lang's existing locale dependencies.

The checked-in workflow has no `COMPOSER_NO_AUDIT` setting and no explicit Composer audit step. Keep the full blocking audit change pending while the locked development tree still reports known findings. Once the full scan is clean, add an explicit `composer audit --locked --abandoned=report` step. It will fail on new advisories and still report abandoned packages. The same condition applies to the npm audit steps because both locks have residual findings.

## Run the checks

After installing each changed lock with `composer install` or `npm ci`, run ESLint, build the storefront, then run PHPUnit. `PAO_DISABLE=1` uses PHPUnit's normal progress printer.

```sh
npm run lint:check
npm run build
PAO_DISABLE=1 php -d memory_limit=1G vendor/bin/phpunit
PLAYWRIGHT_BASE_URL=http://127.0.0.1:8155 npm run test:e2e
npm --prefix mobile run check
npm --prefix mobile test
```

After the PHP upgrade, run `php artisan filament:assets` and `scripts/qa/services.sh restart`. Check `/`, `/shop/rapatech-power-ion-gan-45w-avs-charger`, `/cart`, and `/cpanel/login`. The committed Filament and plugin assets are the files published by the installed PHP dependencies.

The PHP-stage browser run used the repaired checkout spec later committed with the web lock in `50a1dc4`. The sandbox checkout passed with the Cirebon coordinates from `tests/Feature/E2E/VendorPackageTier/Support/StoreFixtureFactory.php:88` added to the lane's seeded warehouse. The initial checkout correctly refused to quote with Komerce Delivery enabled and the warehouse pin missing. The rerun used the sandbox configuration and a saved district.

## Whole-rupiah order

Use a verified QA customer with an empty cart, the seeded RAPAtech product, a manual delivery rate at Rp 15.000, and the manual COD payment method. In the lane only, restart with `SHIPPING_PROVIDER=none PAYMENT_PROVIDER=none` for this check.

```sh
QA_BASE_URL=http://127.0.0.1:8155 PLAYWRIGHT_EMAIL=l5a-idr@oceanmall.test \
    npx playwright test -c e2e/readiness/playwright.config.ts l5a
```

The browser verified Rp 349.100 on the product, in the cart, and on the order. The persisted order had a unit amount of 349100, quantity 1, and a total of 364100 IDR. No payment simulation or provider callback was needed for COD. The lane services returned to the sandbox provider configuration after the run. See [PHP verification output](evidence/php-verification.txt).

## Expo and React Native

The mobile lock keeps Expo 56.0.23, Expo Router 56.2.21, and React Native 0.85.3. The automatic installer proposed an Expo 52 downgrade for part of the audit and Expo Router 58.0.35 for URL decoding. These proposals change the supported Expo stack. The Expo 56.0.24 patch candidate also brought in xcode 4 through `@expo/config-plugins` and resolved nested Expo 58 packages during the automatic audit fix. The final lock holds that tooling upgrade and takes the same-major security fixes independently.

Expo's published native module lists pin these React Native versions.

| Expo package | React Native |
| --- | --- |
| 52.0.49, npm audit's downgrade suggestion | 0.76.9 |
| 56.0.23, the lane lock | 0.85.3 |
| 57.0.34 | 0.86.3 |
| 58.1.2, the line matching Router 58.0.35 | 0.88.2 |

The Expo npm tarballs include these values in `package/bundledNativeModules.json`.

## Results by lock

| Check | PHP update | Web update | Mobile update |
| --- | --- | --- | --- |
| PHP tests | 1438 passed | 1438 passed | 1438 passed |
| ESLint and Vite | Passed | Passed | Passed |
| Chromium storefront | 24 passed | 24 passed | 24 passed |
| Mobile check and helpers | Check passed, 31 tests passed | Check passed, 31 tests passed | Check passed, 31 tests passed |
