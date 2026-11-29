import { fileURLToPath } from "node:url";

import inertia from "@inertiajs/vite";
import { wayfinder } from "@laravel/vite-plugin-wayfinder";
import tailwindcss from "@tailwindcss/vite";
import react from "@vitejs/plugin-react";
import laravel from "laravel-vite-plugin";
import { defineConfig, lazyPlugins } from "vite-plus";

export default defineConfig({
  // Loaded lazily so `vp check` never starts the Laravel and Wayfinder
  // plugins, which shell out to artisan. Since vitest 5.1 the test runner
  // resolves lazy plugins too, and laravel-vite-plugin refuses to start when
  // CI is set, so unit tests (which need none of them) get no plugins.
  plugins: lazyPlugins(() =>
    process.env.VITEST
      ? []
      : [
          laravel({
            input: ["resources/css/app.css", "resources/js/app.tsx"],
            ssr: "resources/js/ssr.tsx",
            refresh: true,
          }),
          inertia({
            ssr: false,
          }),
          react(),
          tailwindcss(),
          !process.env.CI &&
            !process.env.DOCKER &&
            wayfinder({
              path: "resources/js/wayfinder",
              formVariants: true,
              command: process.env.CI
                ? undefined
                : "herd php artisan typescript:all; herd php artisan wayfinder:generate",
            }),
        ],
  ),
  resolve: {
    alias: {
      "@": fileURLToPath(new URL("./resources/js", import.meta.url)),
    },
  },
  test: {
    include: ["resources/js/**/*.test.ts"],
    environment: "node",
  },
  lint: {
    ignorePatterns: [
      "vendor/**",
      "node_modules/**",
      "public/**",
      "bootstrap/ssr/**",
      "resources/js/actions/**",
      "resources/js/routes/**",
      "resources/js/wayfinder/**",
      "resources/js/generated.d.ts",
      "resources/js/enums.ts",
    ],
    plugins: ["typescript", "unicorn", "oxc", "react"],
    options: {
      denyWarnings: true,
      typeAware: true,
    },
    rules: {
      "react/react-in-jsx-scope": "off",
      "react/rules-of-hooks": "error",
      // The menu buttons merge Mantine `styles` props that may be functions,
      // and several pages default props the server can omit. Both were fine
      // under the previous ESLint setup; keep them out of scope here.
      "unicorn/no-useless-fallback-in-spread": "off",
      "typescript/no-misused-spread": "off",
      "typescript/no-useless-default-assignment": "off",
      // React Compiler rules the previous setup did not have. They flag
      // existing code in settings/webhooks, settings/environment-types,
      // app-fancy-layout and session-expiration-notification.
      "react/set-state-in-render": "off",
      "react/set-state-in-effect": "off",
      "react/void-use-memo": "off",
      "react/purity": "off",
    },
  },
  fmt: {
    printWidth: 80,
    tabWidth: 2,
    singleQuote: false,
    semi: true,
    singleAttributePerLine: false,
    htmlWhitespaceSensitivity: "css",
    // Formatting only ever covered the frontend sources; leave docs, agent
    // config, manifests and published mail views as they are.
    ignorePatterns: [
      ".github/**",
      "**/*.md",
      ".mcp.json",
      "boost.json",
      "composer.json",
      "package.json",
      "resources/views/mail/**",
      "resources/views/vendor/**",
    ],
    sortTailwindcss: {
      functions: ["clsx", "cn"],
      stylesheet: "resources/css/app.css",
    },
  },
});
