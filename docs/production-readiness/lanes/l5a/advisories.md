# Dependency advisories

Each row records the first fixed release on the applicable version line where available. The npm audit counts are package findings. Entries linked through another package are tracked with the underlying advisory.

## PHP baseline high and critical advisories

| Package and advisory | Fixed version | Application use |
| --- | --- | --- |
| laravel/framework [GHSA-c25c-x5r7-2v5m](https://github.com/laravel/framework/security/advisories/GHSA-c25c-x5r7-2v5m) | 13.44.1 | Yes. Checkout validates customer latitude and longitude with the numeric rule at `app/Http/Controllers/Api/V1/CheckoutController.php:195`. |
| laravel/framework [GHSA-8h64-cpq2-9h2g](https://github.com/laravel/framework/security/advisories/GHSA-8h64-cpq2-9h2g) | 13.38.0 | Yes. Checkout API routes accept JSON at `routes/api.php:62`. |
| laravel/framework [CVE-2026-114509](https://github.com/laravel/framework/security/advisories/GHSA-f9x3-7vq9-cph6) | 13.27.0 | The affected Laravel token guard is unused. `config/auth.php:40` defines the session guard, and `routes/api.php:45` uses Sanctum for API tokens. |
| league/commonmark [GHSA-3q6v-r5mr-hxv8](https://github.com/thephpleague/commonmark/security/advisories/GHSA-3q6v-r5mr-hxv8) | 2.10.2 | Laravel Markdown mail registers the table extension in `Illuminate/Mail/Markdown.php:199`. Mail uses fixed templates and data supplied by the app. See `app/Notifications/QueuedVerifyEmail.php:15` and `config/mail.php`. |
| league/commonmark [GHSA-8rr7-cvq3-gmfh](https://github.com/thephpleague/commonmark/security/advisories/GHSA-8rr7-cvq3-gmfh) | 2.10.0 | Attributes extension unused. The mail converter registers Core and Table in `Illuminate/Mail/Markdown.php:198`. |
| league/commonmark [GHSA-jjv6-8j6v-6j52](https://github.com/thephpleague/commonmark/security/advisories/GHSA-jjv6-8j6v-6j52) | 2.9.1 | SmartPunct and Attributes extensions unused. See `Illuminate/Mail/Markdown.php:198`. |
| league/commonmark [GHSA-f8fg-pg57-v4j8](https://github.com/thephpleague/commonmark/security/advisories/GHSA-f8fg-pg57-v4j8) | 2.9.1 | Attributes extension unused. See `Illuminate/Mail/Markdown.php:198`. |
| league/commonmark [GHSA-j8pm-gj4c-rq4x](https://github.com/thephpleague/commonmark/security/advisories/GHSA-j8pm-gj4c-rq4x) | 2.9.1 | The Markdown mail parser supports core syntax. `app/Notifications/QueuedVerifyEmail.php:15` uses the framework's verification template. There is no public Markdown conversion endpoint in `routes/web.php` or `routes/api.php`. |
| league/commonmark [GHSA-g2gp-3wwq-f4ph](https://github.com/thephpleague/commonmark/security/advisories/GHSA-g2gp-3wwq-f4ph) | 2.8.4 | Attributes extension unused. See `Illuminate/Mail/Markdown.php:198`. |
| league/commonmark [GHSA-mh25-x5hq-wrqp](https://github.com/thephpleague/commonmark/security/advisories/GHSA-mh25-x5hq-wrqp) | 2.8.4 | HeadingPermalink extension unused. See `Illuminate/Mail/Markdown.php:198`. |
| league/commonmark [GHSA-jfm3-95jq-q3rf](https://github.com/thephpleague/commonmark/security/advisories/GHSA-jfm3-95jq-q3rf) | 2.8.4 | Footnote extension unused. See `Illuminate/Mail/Markdown.php:198`. |
| league/commonmark [GHSA-2q4p-g7hv-5rgv](https://github.com/thephpleague/commonmark/security/advisories/GHSA-2q4p-g7hv-5rgv) | 2.8.4 | The core parser runs for mail. `app/Notifications/QueuedVerifyEmail.php:15` uses the verification template. Public routes do not offer Markdown conversion. |
| predis/predis [GHSA-v32q-pmmw-cf38](https://github.com/predis/predis/security/advisories/GHSA-v32q-pmmw-cf38) | 3.6.1 | The affected aggregate connection is unused. `config/database.php:184` and `:197` define single nodes. `database.redis.options.cluster` alone does not define a cluster or replication connection. |
| symfony/http-foundation [CVE-2026-108082](https://symfony.com/cve-2026-108082) | 8.1.7 | Yes. Symfony `Request::initialize` constructs a header bag for Laravel HTTP requests. `HeaderBag.php:151` parses incoming Cache-Control headers. |
| symfony/http-kernel [CVE-2026-133743](https://symfony.com/cve-2026-133743) | 8.1.12 | Inline Symfony fragments are unused. The app dispatches Laravel routes in `bootstrap/app.php`, `routes/web.php` and `routes/api.php`. |
| symfony/serializer [CVE-2026-133761](https://symfony.com/cve-2026-133761) | 8.1.12 | The Symfony CSV decoder is unused. Store CSV exports write rows. Request routing in `routes/web.php` and `routes/api.php` does not register CSV deserialization. |
| symfony/serializer [GHSA-pxj9-jh84-vhm5](https://github.com/symfony/symfony/security/advisories/GHSA-pxj9-jh84-vhm5) | 8.1.11 | The Symfony DataUriNormalizer is unused. Uploads use Laravel file validation. See `routes/api.php` and `app/Http/Controllers/Api/V1/OrderController.php`. |
| symfony/serializer [CVE-2026-118515](https://symfony.com/cve-2026-118515) | 8.1.11 | Uploaded files come from Laravel requests and validation. The app does not deserialize uploaded-file objects with Symfony Serializer. See `app/Http/Controllers/Api/V1/OrderController.php`. |
| symfony/yaml [GHSA-hwfg-qwvh-2wfx](https://github.com/symfony/symfony/security/advisories/GHSA-hwfg-qwvh-2wfx) | 8.1.11 | Shopper's starter-kit tooling parses YAML in `Shopper/StarterKit/Manifest.php:63`. Store routes do not accept YAML documents. |
| symfony/yaml [CVE-2026-109413](https://symfony.com/cve-2026-109413) | 8.1.6 | The YAML parser is used by the Shopper starter-kit tooling in `Shopper/StarterKit/Manifest.php:63`. Store routes do not accept YAML documents. |

## PHP remaining advisories

| Package and advisory | Fixed version | Reason retained |
| --- | --- | --- |
| laravel/boost [GHSA-wfwj-59cq-jf3f](https://github.com/laravel/boost/security/advisories/GHSA-wfwj-59cq-jf3f) | 2.6.0 | Boost is development-only at `composer.json:29`. Its fixed release requires Laravel Roster 1.x, up from 0.5.1. |
| laravel/mcp [GHSA-xm6v-m5jf-fqcc](https://github.com/laravel/mcp/security/advisories/GHSA-xm6v-m5jf-fqcc) | 1.2.1 | Boost pulls this development-only package. The fixed version crosses from 0.9.x to 1.x, and no app route uses the MCP client. |

## Web baseline high and critical advisories

| Package and advisory | Fixed version | Application use |
| --- | --- | --- |
| @vue/server-renderer [GHSA-g2v6-rqmx-r4w6](https://github.com/advisories/GHSA-g2v6-rqmx-r4w6) | 3.5.42 | Vite can build SSR via `package.json:7`. The storefront uses Inertia Vue components in `resources/js/app.ts`. |
| brace-expansion [GHSA-qhr7-859c-m2p7](https://github.com/advisories/GHSA-qhr7-859c-m2p7) | 1.1.20 | ESLint, import resolution and type checking expand local file globs. See `package.json:13` and `:14`. |
| brace-expansion [GHSA-qhr7-859c-m2p7](https://github.com/advisories/GHSA-qhr7-859c-m2p7) | 2.1.6 | ESLint, import resolution and type checking expand local file globs. See `package.json:13` and `:14`. |
| brace-expansion [GHSA-qhr7-859c-m2p7](https://github.com/advisories/GHSA-qhr7-859c-m2p7) | 5.0.11 | ESLint, import resolution and type checking expand local file globs. See `package.json:13` and `:14`. |
| brace-expansion [GHSA-6j4f-fj2g-mc7p](https://github.com/advisories/GHSA-6j4f-fj2g-mc7p) | 1.1.19 | ESLint, import resolution and type checking expand local file globs. See `package.json:13` and `:14`. |
| brace-expansion [GHSA-6j4f-fj2g-mc7p](https://github.com/advisories/GHSA-6j4f-fj2g-mc7p) | 2.1.5 | ESLint, import resolution and type checking expand local file globs. See `package.json:13` and `:14`. |
| brace-expansion [GHSA-6j4f-fj2g-mc7p](https://github.com/advisories/GHSA-6j4f-fj2g-mc7p) | 5.0.10 | ESLint, import resolution and type checking expand local file globs. See `package.json:13` and `:14`. |
| concurrently (dependent finding) | 9.2.5 | The local Composer development script invokes concurrently with literal commands. See `composer.json:61`. Related finding is shell-quote. |
| cross-spawn [GHSA-ghv9-86vm-4v8m](https://github.com/advisories/GHSA-ghv9-86vm-4v8m) | 7.1.0 | ESLint and Workbox build dependencies spawn developer tools. See `package.json:8` and `:13`. The advisories concern executable names or arguments on Windows. |
| cross-spawn [GHSA-m6qr-m48x-3xhh](https://github.com/advisories/GHSA-m6qr-m48x-3xhh) | 7.1.0 | ESLint and Workbox build dependencies spawn developer tools. See `package.json:8` and `:13`. The advisories concern executable names or arguments on Windows. |
| cross-spawn [GHSA-w3gc-668g-rf8f](https://github.com/advisories/GHSA-w3gc-668g-rf8f) | 7.1.1 | ESLint and Workbox build dependencies spawn developer tools. See `package.json:8` and `:13`. The advisories concern executable names or arguments on Windows. |
| fast-uri [GHSA-5jgf-p345-68v8](https://github.com/advisories/GHSA-5jgf-p345-68v8) | 3.1.6 | ESLint uses Ajv for local rule configuration validation. See `eslint.config.js`. Store requests do not use this Node URL parser. |
| fast-uri [GHSA-f65p-4m7j-42xc](https://github.com/advisories/GHSA-f65p-4m7j-42xc) | 3.1.6 | ESLint uses Ajv for local rule configuration validation. See `eslint.config.js`. Store requests do not use this Node URL parser. |
| fast-uri [GHSA-fph4-wmhf-6fwf](https://github.com/advisories/GHSA-fph4-wmhf-6fwf) | 3.1.6 | ESLint uses Ajv for local rule configuration validation. See `eslint.config.js`. Store requests do not use this Node URL parser. |
| fast-uri [GHSA-jqff-g426-hqxp](https://github.com/advisories/GHSA-jqff-g426-hqxp) | 3.1.6 | ESLint uses Ajv for local rule configuration validation. See `eslint.config.js`. Store requests do not use this Node URL parser. |
| fast-uri [GHSA-qw65-cvwx-89v3](https://github.com/advisories/GHSA-qw65-cvwx-89v3) | 3.1.7 | ESLint uses Ajv for local rule configuration validation. See `eslint.config.js`. Store requests do not use this Node URL parser. |
| js-yaml [GHSA-2883-xcg3-v3hh](https://github.com/advisories/GHSA-2883-xcg3-v3hh) | 4.3.2 | The ESLint compatibility package can read local YAML config. This project uses `eslint.config.js`. |
| nanoid [GHSA-2v37-7h3g-55p8](https://github.com/advisories/GHSA-2v37-7h3g-55p8) | 3.3.18 | PostCSS is part of the local asset build in `vite.config.ts`. Node is not the storefront request runtime. |
| shell-quote [GHSA-pqg4-j6r4-53mv](https://github.com/advisories/GHSA-pqg4-j6r4-53mv) | 1.11.0 | The `composer.json:61` dev script supplies literal commands to concurrently. The package does not handle storefront input. |
| source-map-js [GHSA-68fv-2mgg-jv7q](https://github.com/advisories/GHSA-68fv-2mgg-jv7q) | 1.2.2 | Vite, Vue and Tailwind use the build pipeline in `vite.config.ts`. Source maps come from build inputs. |
| vite [GHSA-587h-7wmj-h5pm](https://github.com/advisories/GHSA-587h-7wmj-h5pm) | 8.2.4 | The Vite development server is invoked by `package.json:9`. The Windows file check is a local editor integration. |
| vue (dependent finding) | 3.5.42 | The storefront uses Vue at `resources/js/app.ts`. Related finding is @vue/server-renderer. |

## Mobile baseline high and critical advisories

| Package and advisory | Fixed version | Application use |
| --- | --- | --- |
| @expo/cli (dependent finding) | 57.0.33 or 58.1.18 on the next SDK lines | The Expo development CLI is used by `mobile/package.json:6`. Audit attributes risk from its vulnerable dependencies. |
| brace-expansion [GHSA-qhr7-859c-m2p7](https://github.com/advisories/GHSA-qhr7-859c-m2p7) | 5.0.11 | Expo CLI and Metro use local project globs through `mobile/package.json:6`. |
| brace-expansion [GHSA-6j4f-fj2g-mc7p](https://github.com/advisories/GHSA-6j4f-fj2g-mc7p) | 5.0.10 | Expo CLI and Metro use local project globs through `mobile/package.json:6`. |
| cross-spawn [GHSA-ghv9-86vm-4v8m](https://github.com/advisories/GHSA-ghv9-86vm-4v8m) | 7.1.0 | Expo CLI and the React Native debugger spawn local tools during `mobile/package.json:6`. The advisories concern Windows executable names or arguments. |
| cross-spawn [GHSA-m6qr-m48x-3xhh](https://github.com/advisories/GHSA-m6qr-m48x-3xhh) | 7.1.0 | Expo CLI and the React Native debugger spawn local tools during `mobile/package.json:6`. The advisories concern Windows executable names or arguments. |
| cross-spawn [GHSA-w3gc-668g-rf8f](https://github.com/advisories/GHSA-w3gc-668g-rf8f) | 7.1.1 | Expo CLI and the React Native debugger spawn local tools during `mobile/package.json:6`. The advisories concern Windows executable names or arguments. |
| decode-uri-component [GHSA-qr28-fpjm-wq7f](https://github.com/advisories/GHSA-qr28-fpjm-wq7f) | 0.5.1 | Expo Router parses linking URLs through query-string. See `mobile/package.json:3`, `:39` and `mobile/app.json`. |
| expo (dependent finding) | See @expo/cli | Expo supplies the SDK at `mobile/package.json:33`. Audit attributes risk from the CLI and build dependency tree. |
| expo-router (dependent finding) | 58.0.13 or newer, by audit meta-range | Expo Router handles app links at `mobile/package.json:3` and `:39`. It currently pins query-string 7.x. |
| node-forge [GHSA-7wch-p9px-956x](https://github.com/advisories/GHSA-7wch-p9px-956x) | 1.4.1 | Expo CLI uses Forge for development TLS and Expo code-signing certificate handling. See `mobile/package.json:6` and `:33`. The app does not import Forge in its runtime. |
| node-forge [GHSA-jc66-7q78-782g](https://github.com/advisories/GHSA-jc66-7q78-782g) | 1.4.1 | Expo CLI uses Forge for development TLS and Expo code-signing certificate handling. See `mobile/package.json:6` and `:33`. The app does not import Forge in its runtime. |
| node-forge [GHSA-8hrf-8g6f-7xwp](https://github.com/advisories/GHSA-8hrf-8g6f-7xwp) | 1.4.1 | Expo CLI uses Forge for development TLS and Expo code-signing certificate handling. See `mobile/package.json:6` and `:33`. The app does not import Forge in its runtime. |
| node-forge [GHSA-hqq3-7jhf-c5jx](https://github.com/advisories/GHSA-hqq3-7jhf-c5jx) | 1.4.1 | Expo CLI uses Forge for development TLS and Expo code-signing certificate handling. See `mobile/package.json:6` and `:33`. The app does not import Forge in its runtime. |
| node-forge [GHSA-5x38-2vff-x55p](https://github.com/advisories/GHSA-5x38-2vff-x55p) | 1.4.1 | Expo CLI uses Forge for development TLS and Expo code-signing certificate handling. See `mobile/package.json:6` and `:33`. The app does not import Forge in its runtime. |
| node-forge [GHSA-6qrw-m8cv-hcxf](https://github.com/advisories/GHSA-6qrw-m8cv-hcxf) | 1.4.1 | Expo CLI uses Forge for development TLS and Expo code-signing certificate handling. See `mobile/package.json:6` and `:33`. The app does not import Forge in its runtime. |
| node-forge [GHSA-2g46-22mc-6gwp](https://github.com/advisories/GHSA-2g46-22mc-6gwp) | 1.4.1 | Expo CLI uses Forge for development TLS and Expo code-signing certificate handling. See `mobile/package.json:6` and `:33`. The app does not import Forge in its runtime. |
| node-forge [GHSA-rhr8-3pm8-cq29](https://github.com/advisories/GHSA-rhr8-3pm8-cq29) | 1.4.1 | Expo CLI uses Forge for development TLS and Expo code-signing certificate handling. See `mobile/package.json:6` and `:33`. The app does not import Forge in its runtime. |
| query-string (dependent finding) | 10.0.0 | Expo Router uses it for app-link query parsing. See `mobile/package.json:39`. |
| shell-quote [GHSA-pqg4-j6r4-53mv](https://github.com/advisories/GHSA-pqg4-j6r4-53mv) | 1.11.0 | React DevTools consumes it during local Metro development. See `mobile/package.json:6`. The app does not invoke a shell in its runtime. |
| source-map-js [GHSA-68fv-2mgg-jv7q](https://github.com/advisories/GHSA-68fv-2mgg-jv7q) | 1.2.2 | Metro and NativeWind use source maps for JavaScript and CSS build inputs. See `mobile/metro.config.js`. |
| ws [GHSA-37g9-w4hg-h9qr](https://github.com/advisories/GHSA-37g9-w4hg-h9qr) | 8.23.0 | Expo CLI and Metro use WebSockets for development transport. See `mobile/package.json:6`. The app uses HTTP requests for the store API. |
| ws [GHSA-37g9-w4hg-h9qr](https://github.com/advisories/GHSA-37g9-w4hg-h9qr) | 7.5.14 | Expo CLI and Metro use WebSockets for development transport. See `mobile/package.json:6`. The app uses HTTP requests for the store API. |
| zod [GHSA-mrhx-c7xc-m3w5](https://github.com/advisories/GHSA-mrhx-c7xc-m3w5) | 4.6.6 | Expo CLI validates development tooling inputs with Zod. See `mobile/package.json:6`. The application has no direct Zod import. |

## Web remaining audit findings

| Package | Fixed version or path | Reason retained and application use |
| --- | --- | --- |
| @tailwindcss/typography | Upstream typography must update its exact 6.0.10 pin. | This plugin is part of the CSS build in `vite.config.ts`. |
| @typescript-eslint/eslint-plugin | typescript-eslint 8.73+ changes to minimatch 11. | ESLint plugin dependencies are used by `eslint.config.js`. |
| @typescript-eslint/parser | typescript-eslint 8.73+ changes to minimatch 11. | ESLint uses the parser for source files only. |
| @typescript-eslint/type-utils | typescript-eslint 8.73+ changes to minimatch 11. | ESLint uses these utilities for source files only. |
| @typescript-eslint/typescript-estree | typescript-eslint 8.73+ changes to minimatch 11. | ESLint expands source globs locally. The existing range is minimatch 10. |
| @typescript-eslint/utils | typescript-eslint 8.73+ changes to minimatch 11. | ESLint uses these utilities for source files only. |
| @vue/language-core | vue-tsc 3.4.1 is the audit-suggested branch. | The installed vue-tsc 2.2.12 uses minimatch 9 during `package.json:14`. |
| glob [GHSA-3g3m-2fjr-6pw4](https://github.com/advisories/GHSA-3g3m-2fjr-6pw4) [GHSA-c6wh-w8c3-cv3g](https://github.com/advisories/GHSA-c6wh-w8c3-cv3g) | 13.0.7 fixes cancellation and 15.0.0 clears the remaining direct range. | Workbox requires glob 11. It expands local file patterns during `npm run build`. |
| minimatch [GHSA-g3hv-75wg-m249](https://github.com/advisories/GHSA-g3hv-75wg-m249) [GHSA-c859-jr93-m5j4](https://github.com/advisories/GHSA-c859-jr93-m5j4) | 11.0.1 and 11.0.8 are the first versions outside the two affected ranges. | Vue tooling and Workbox resolve 9.x or 10.x. Inputs are source and build globs. |
| postcss-selector-parser [GHSA-rj75-hqrm-r3gf](https://github.com/advisories/GHSA-rj75-hqrm-r3gf) | 6.1.5 | The stylesheet plugin pins 6.0.10 exactly. The ESLint copy is fixed. The plugin parses source CSS, not storefront request content. |
| typescript-eslint | 8.73+ with minimatch 11. | Local lint at `package.json:13`. Moving minimatch to 11 requires approval. |
| vite-plugin-pwa | Await a compatible Workbox fix. | 1.3.0 uses Workbox 7.4.1. PWA 2.0.0 still resolves Workbox 7.4.1. npm proposes a downgrade to 1.1.0 outside the manifest range. |
| vue-tsc | 3.4.1 is the audit-suggested branch. | The manifest requires 2.x and the change requires a TypeScript tooling compatibility check. |
| workbox-build | Await a compatible Workbox release that uses fixed glob. | 7.4.1 requires glob 11. Vite uses Workbox to generate the service worker from local build files. |

## Mobile remaining audit findings

| Package | Fixed version or path | Reason retained and application use |
| --- | --- | --- |
| @expo/cli | 57.0.33 or 58.1.18 on the next SDK lines | CLI 56.1.26 uses Zod 3 locally. See `mobile/package.json:6`. |
| @expo/config-plugins | 56.0.17 removes the affected xcode/uuid chain by upgrading xcode to 4. | SDK config plugins run before native builds. They are required by Expo 56.0.23. |
| @expo/fingerprint | Needs a compatible update to minimatch 11. | Expo fingerprints local native project files. Its 0.19 branch requires minimatch 10. |
| css-select | Latest 7.0.0 accepts css-what 8.1.0. | React Native SVG still requires css-select 5. CSS selectors in the QR generator come from app rendering, not an editable stylesheet. |
| css-what [GHSA-4x64-245j-54h4](https://github.com/advisories/GHSA-4x64-245j-54h4) [GHSA-2xp8-p559-r942](https://github.com/advisories/GHSA-2xp8-p559-r942) [GHSA-9j36-46c5-8qff](https://github.com/advisories/GHSA-9j36-46c5-8qff) | 8.1.0 for all three findings. | The installed css-select 5 requires css-what 6. React Native SVG can parse CSS in SVGs. The app renders bundled icons and generated QR codes. |
| decode-uri-component [GHSA-vcc3-ghjq-m6fr](https://github.com/advisories/GHSA-vcc3-ghjq-m6fr) [GHSA-qr28-fpjm-wq7f](https://github.com/advisories/GHSA-qr28-fpjm-wq7f) | 0.4.3 for the older finding, 0.5.1 for both. | query-string 7 requires ^0.2.2. Expo Router uses it for URLs and can receive deep links. See `mobile/app.json:8` and `mobile/app/reset-password.tsx:12`. |
| expo | Needs the relevant patched CLI and fingerprint dependencies. | Expo stays at 56.0.23. npm proposes a downgrade to 52.0.49, which changes the SDK. |
| expo-router | 58.0.13 is the first stable version outside the audit range. | Router 56 uses vulnerable query-string 7. Updating to Router 58 changes the SDK-aligned router stack. |
| glob [GHSA-qxr8-q827-836c](https://github.com/advisories/GHSA-qxr8-q827-836c) [GHSA-c6wh-w8c3-cv3g](https://github.com/advisories/GHSA-c6wh-w8c3-cv3g) | 15.0.0 for both remaining findings. | SDK 56 packages require glob 13. It expands local project filenames during Expo builds. |
| lucide-react-native | Await a React Native SVG release with a fixed CSS parser chain. | The app imports Lucide icon components at `mobile/components/product-image.tsx:4`. Audit attributes react-native-svg risk to the icon package. |
| minimatch [GHSA-g3hv-75wg-m249](https://github.com/advisories/GHSA-g3hv-75wg-m249) [GHSA-c859-jr93-m5j4](https://github.com/advisories/GHSA-c859-jr93-m5j4) | 11.0.1 and 11.0.8 are the first versions outside the two affected ranges. | Expo and glob require 10.x. App URLs do not become build globs. |
| query-string | 10.0.0 is the first published version above 9.4.1. | Expo Router 56 requires ^7.1.3 and uses it for app-link parameters. |
| react-native-qrcode-svg | Await a fixed React Native SVG release within the native stack. | The app generates QR codes at `mobile/components/payment-panel.tsx:22`. npm suggests 6.1.0, which is below the manifest minimum. |
| react-native-svg | Await a release that depends on a compatible css-select with css-what 8.1.0. | Expo pins 15.15.4 and even 15.16.2 requires css-select 5. The branch retains the Expo-managed native package. |
| uuid [GHSA-w5hq-g745-h8pq](https://github.com/advisories/GHSA-w5hq-g745-h8pq) | 11.1.1 | xcode 3 pins uuid 7. Only prebuild tooling uses it. Moving to xcode 4 removes the chain. |
| xcode | 4.0.0 removes uuid. | Expo config-plugins 56.0.16 requires xcode 3. It parses native project files as part of local prebuild. |
| zod [GHSA-mrhx-c7xc-m3w5](https://github.com/advisories/GHSA-mrhx-c7xc-m3w5) | 4.6.6 | Expo CLI uses Zod 3 for tooling validation. The app has no direct Zod import. |
