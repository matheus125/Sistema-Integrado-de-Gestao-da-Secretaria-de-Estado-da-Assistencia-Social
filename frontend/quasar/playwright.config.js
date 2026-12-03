import { existsSync } from 'node:fs'
import { defineConfig } from '@playwright/test'

const frontendUrl = process.env.SIGES_E2E_URL || 'http://127.0.0.1:9010'
const apiUrl = process.env.SIGES_E2E_API_URL || 'http://127.0.0.1:8010/api'
const systemChrome = '/usr/bin/google-chrome'
const executablePath = process.env.SIGES_CHROMIUM
  || (!process.env.CI && existsSync(systemChrome) ? systemChrome : undefined)

export default defineConfig({
  testDir: './e2e',
  fullyParallel: false,
  workers: 1,
  forbidOnly: Boolean(process.env.CI),
  retries: process.env.CI ? 2 : 0,
  timeout: 45_000,
  expect: { timeout: 10_000 },
  outputDir: 'test-results',
  reporter: process.env.CI
    ? [['line'], ['html', { outputFolder: 'playwright-report', open: 'never' }]]
    : [['list'], ['html', { outputFolder: 'playwright-report', open: 'never' }]],
  use: {
    baseURL: frontendUrl,
    locale: 'pt-BR',
    timezoneId: 'America/Manaus',
    viewport: { width: 1440, height: 1000 },
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
    launchOptions: executablePath ? { executablePath } : {}
  },
  metadata: {
    apiUrl,
    database: 'SQLite temporário'
  },
  webServer: [
    {
      command: 'bash ../../scripts/run-e2e-backend.sh',
      url: 'http://127.0.0.1:8010/up',
      timeout: 120_000,
      reuseExistingServer: false
    },
    {
      command: 'QCLI_API_URL=http://127.0.0.1:8010/api npm run dev -- -H 127.0.0.1 -p 9010',
      url: frontendUrl,
      timeout: 120_000,
      reuseExistingServer: false
    }
  ]
})
