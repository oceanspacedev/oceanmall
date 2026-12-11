# L5A dependency inventory

- Composer owns the PHP tree and loads the three Shopper patches. `composer.json:92` lists the patch files, and `extra.composer-exit-on-patch-failure` makes a stale patch fail installation. `composer.json:27` places Boost and its MCP server in the development tree.
- The storefront uses the session guard at `config/auth.php:40`. API account routes use Sanctum at `routes/api.php:45`. The Predis configuration at `config/database.php:174` lists individual default and cache connections.
- The storefront displays the selected variant price at `resources/js/pages/shop/product.vue:294`. `routes/web.php:84` posts the cart mutation and `resources/js/pages/shop/cart.vue:213` displays the persisted unit price. `app/Actions/CreateOrder.php:649` refreshes that price from the product before order creation. `resources/js/pages/account/order-show.vue:1134` displays the resulting order item price.
- The root npm lock supplies the Vue storefront build, optional PWA service worker and local tools. See `package.json:5` and `vite.config.ts`. The mobile lock supplies Expo, React Native and their build tools. `mobile/package.json:33` declares the SDK line, and `mobile/package.json:49` pins React Native.
- CI runs the web and mobile checks in `.github/workflows/ci.yml`. It has no explicit Composer audit command in this checkout. Both npm installs pass `--no-audit`.
