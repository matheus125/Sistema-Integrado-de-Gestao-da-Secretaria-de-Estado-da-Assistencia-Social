import { expect } from '@playwright/test'

export const API_URL = process.env.SIGES_E2E_API_URL || 'http://127.0.0.1:8010/api'
export const ADMIN_EMAIL = 'e2e-admin@example.test'
export const LIMITED_EMAIL = 'e2e-limited@example.test'
export const E2E_PASSWORD = 'e2e-password-123'

export async function loginByUi(page, email = ADMIN_EMAIL) {
  await page.goto('/#/login')
  await page.locator('input[type=email]').fill(email)
  await page.locator('input[type=password]').fill(E2E_PASSWORD)

  const loginResponse = page.waitForResponse(response => (
    response.url() === `${API_URL}/auth/login` && response.request().method() === 'POST'
  ))
  await page.getByRole('button', { name: 'Entrar', exact: true }).click()
  expect((await loginResponse).status()).toBe(200)
  await expect(page).not.toHaveURL(/#\/login$/)
}

export async function apiToken(request, email = ADMIN_EMAIL) {
  const response = await request.post(`${API_URL}/auth/login`, {
    data: {
      email,
      password: E2E_PASSWORD,
      device_name: 'Playwright E2E'
    }
  })

  expect(response.status()).toBe(200)
  return (await response.json()).token
}

export function bearer(token) {
  return {
    Accept: 'application/json',
    Authorization: `Bearer ${token}`
  }
}
