import { defineConfig } from "vite";
import laravel from "laravel-vite-plugin";
import react from "@vitejs/plugin-react";
import { fileURLToPath } from "node:url";

export default defineConfig({
  plugins: [
    laravel({ input: ["resources/js/main.jsx", "resources/css/studio.css", "resources/js/studio.js", "resources/js/account-security.jsx", "resources/js/atlas-editor.jsx"], refresh: true }),
    react(),
  ],
  resolve: {
    alias: { "@": fileURLToPath(new URL("./resources/js", import.meta.url)) },
  },
});
