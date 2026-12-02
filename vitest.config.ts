import { defineConfig } from "vitest/config";
import react from "@vitejs/plugin-react";
import path from "node:path";

export default defineConfig({
  plugins: [react()],
  resolve: {
    alias: {
      "@": path.resolve(__dirname, "resources/js"),
    },
  },
  test: {
    environment: "jsdom",
    include: ["resources/js/**/*.test.{ts,tsx}"],
    maxWorkers: 4,
    setupFiles: ["resources/js/test/setup.ts"],
    // Form/table tests drive real user-event interactions through Radix
    // portals (date pickers navigate months, one click at a time); a single
    // test takes 6-14s on a loaded machine, well past the 5s default. A real
    // hang still fails, just later.
    testTimeout: 20_000,
  },
});
