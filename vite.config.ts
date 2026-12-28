import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import { sentryVitePlugin } from '@sentry/bundler-plugins/vite';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, loadEnv } from 'vite';
import { VitePWA } from 'vite-plugin-pwa';

export default defineConfig(({ mode }) => ({
  plugins: [
    laravel({
      input: ['resources/css/app.css', 'resources/css/cpanel.css', 'resources/js/app.ts'],
      refresh: true,
      fonts: [
        bunny('Plus Jakarta Sans', {
          weights: [400, 500, 600],
        }),
      ],
    }),
    inertia(),
    tailwindcss(),
    vue({
      template: {
        transformAssetUrls: {
          base: null,
          includeAbsolute: false,
        },
      },
    }),
    wayfinder({
      formVariants: true,
    }),
    VitePWA({
      registerType: 'autoUpdate',
      outDir: 'public/build',
      buildBase: '/build/',
      injectRegister: 'inline',
      manifest: {
        name: 'OceanMall',
        lang: 'id',
        short_name: 'OceanMall',
        id: '/',
        start_url: '/',
        scope: '/',
        display: 'standalone',
        background_color: '#ffffff',
        theme_color: '#ffffff',
        icons: [
          {
            src: '/images/logo-icon-transparent.png',
            sizes: '192x192',
            type: 'image/png',
            purpose: 'any'
          },
          {
            src: '/images/logo-icon-transparent.png',
            sizes: '512x512',
            type: 'image/png',
            purpose: 'any'
          },
          {
            src: '/images/logo-icon-transparent.png',
            sizes: '512x512',
            type: 'image/png',
            purpose: 'maskable'
          }
        ]
      },
      workbox: {
        navigateFallback: '/',
        globPatterns: ['**/*.{js,css,html,ico,png,svg}'],
        // The admin panel's stylesheet: no shopper needs it.
        globIgnores: ['**/cpanel-*.css'],
        // Would follow sourceMapsForSentry() and leave its own maps in public/build.
        sourcemap: false
      }
    }),
    sourceMapsForSentry(loadEnv(mode, process.cwd(), 'SENTRY_').SENTRY_AUTH_TOKEN),
  ],
  // @shopperlabs/shopper-types ships ESM with extensionless relative imports
  // (./address), which Node cannot resolve natively during Inertia SSR.
  ssr: {
    noExternal: ['@shopperlabs/shopper-types'],
  },
}));

/**
 * Lets Sentry show our own code for an error in the browser. Without a token the build is as before;
 * with one, the source maps go to Sentry and are never written to public/build, where anyone could
 * read them. Sentry being down only costs readable reports, not the deploy.
 */
function sourceMapsForSentry(authToken?: string) {
  return sentryVitePlugin({
    disable: !authToken,
    authToken,
    org: 'developer-hof',
    project: 'oceanmall-web',
    telemetry: false,
    // The release comes from the page (error-reports.ts): in a chunk it would rename it on every deploy.
    release: { create: false, inject: false },
    errorHandler: (error) => console.warn(`Source maps did not reach Sentry: ${error.message}`),
  });
}
