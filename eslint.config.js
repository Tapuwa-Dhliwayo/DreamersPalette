import js from '@eslint/js'
import globals from 'globals'
import reactHooks from 'eslint-plugin-react-hooks'
import reactRefresh from 'eslint-plugin-react-refresh'
import { defineConfig, globalIgnores } from 'eslint/config'

export default defineConfig([
  globalIgnores(['dist', 'vendor', 'public/build', 'storage', 'bootstrap/cache', '.agents', '.codex', '.impeccable']),
  {
    files: ['**/*.{js,jsx}'],
    extends: [
      js.configs.recommended,
      reactHooks.configs.flat.recommended,
      reactRefresh.configs.vite,
    ],
    languageOptions: {
      ecmaVersion: 2020,
      globals: globals.browser,
      parserOptions: {
        ecmaVersion: 'latest',
        ecmaFeatures: { jsx: true },
        sourceType: 'module',
      },
    },
    rules: {
      'no-unused-vars': ['error', { varsIgnorePattern: '^[A-Z_]' }],
    },
  },
  {
    // The atlas engine predates the React UI: classic namespace modules whose callbacks keep
    // positional parameters, linted for errors only.
    files: ['resources/js/atlas/engine/**/*.js'],
    rules: { 'no-unused-vars': 'off', 'no-empty': 'off', 'no-cond-assign': 'off' },
  },
  {
    // This module exports route configuration, not a component for Fast Refresh.
    files: ['resources/js/app/router.jsx'],
    rules: { 'react-refresh/only-export-components': 'off' },
  },
])
