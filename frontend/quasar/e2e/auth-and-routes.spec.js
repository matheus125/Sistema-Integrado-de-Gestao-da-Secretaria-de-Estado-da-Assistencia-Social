import { expect, test } from '@playwright/test'
import { loginByUi } from './support/auth'

const routes = [
  { name: 'Dashboard', path: '' },
  { name: 'Administração', path: 'administracao' },
  { name: 'Transporte', path: 'transporte' },
  { name: 'Materiais', path: 'materiais' },
  { name: 'Informática', path: 'informatica' },
  { name: 'Manutenção preventiva', path: 'informatica/manutencao-preventiva' },
  { name: 'Auditoria', path: 'auditoria' },
  { name: 'Relatórios', path: 'relatorios' },
  { name: 'Configurações', path: 'configuracoes' }
]

test('login real cria sessão e abre o dashboard', async ({ page }) => {
  await loginByUi(page)

  await expect(page.locator('h1').first()).toBeVisible()
  const hasToken = await page.evaluate(() => Boolean(sessionStorage.getItem('siges_token')))
  expect(hasToken).toBe(true)
})

test('nove rotas autenticadas permanecem funcionais e responsivas', async ({ page }) => {
  const runtimeErrors = []
  page.on('pageerror', error => runtimeErrors.push(error.message))
  page.on('response', response => {
    if (response.status() >= 500) runtimeErrors.push(`${response.status()} ${response.url()}`)
  })
  await loginByUi(page)

  for (const viewport of [
    { name: 'desktop', width: 1440, height: 1000 },
    { name: 'mobile', width: 375, height: 667 }
  ]) {
    await page.setViewportSize(viewport)

    for (const route of routes) {
      await page.goto(`/#/${route.path}`)
      await page.waitForLoadState('networkidle')
      await expect(page, `${route.name} não deve redirecionar ao login`).not.toHaveURL(/#\/login$/)
      await expect(page.locator('h1').first(), `${route.name} deve renderizar o título`).toBeVisible()

      const overflow = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        viewportWidth: document.documentElement.clientWidth
      }))
      expect(
        overflow.scrollWidth,
        `${route.name} possui overflow horizontal em ${viewport.name}`
      ).toBeLessThanOrEqual(overflow.viewportWidth + 1)
    }
  }

  expect(runtimeErrors).toEqual([])
})
