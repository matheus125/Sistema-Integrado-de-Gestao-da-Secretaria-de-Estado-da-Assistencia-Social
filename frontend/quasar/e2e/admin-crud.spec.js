import { expect, test } from '@playwright/test'
import { API_URL, loginByUi } from './support/auth'

test('CRUD principal de usuário cria, edita e exclui pela interface', async ({ page }) => {
  await loginByUi(page)
  const initialLoad = page.waitForResponse(response => (
    response.url().startsWith(`${API_URL}/admin/users?`) && response.request().method() === 'GET'
  ))
  await page.goto('/#/administracao')
  expect((await initialLoad).status()).toBe(200)

  const suffix = `${Date.now()}-${test.info().retry}`
  const email = `crud-${suffix}@example.test`
  const initialName = `Usuário CRUD ${suffix}`
  const editedName = `Usuário CRUD Editado ${suffix}`

  await page.getByRole('button', { name: 'Novo usuario', exact: true }).click()
  let dialog = page.locator('.q-dialog:visible').last()
  await dialog.getByLabel('Nome', { exact: true }).fill(initialName)
  await dialog.getByLabel('Email', { exact: true }).fill(email)
  await dialog.getByLabel('Senha', { exact: true }).fill('password-secure-e2e')

  const createResponse = page.waitForResponse(response => (
    response.url() === `${API_URL}/admin/users` && response.request().method() === 'POST'
  ))
  await dialog.getByRole('button', { name: 'Salvar', exact: true }).click()
  expect((await createResponse).status()).toBe(201)
  await expect(dialog).toBeHidden()

  let row = page.getByRole('row').filter({ hasText: email })
  await expect(row).toContainText(initialName)
  await row.getByRole('button', { name: 'Editar usuário' }).click()
  dialog = page.locator('.q-dialog:visible').last()
  await dialog.getByLabel('Nome', { exact: true }).fill(editedName)

  const updateResponse = page.waitForResponse(response => (
    response.url().startsWith(`${API_URL}/admin/users/`) && response.request().method() === 'PUT'
  ))
  await dialog.getByRole('button', { name: 'Salvar', exact: true }).click()
  expect((await updateResponse).status()).toBe(200)
  await expect(dialog).toBeHidden()

  row = page.getByRole('row').filter({ hasText: email })
  await expect(row).toContainText(editedName)
  await row.getByRole('button', { name: 'Excluir usuário' }).click()
  const confirmation = page.locator('.q-dialog:visible').last()
  await expect(confirmation).toContainText(editedName)

  const deleteResponse = page.waitForResponse(response => (
    response.url().startsWith(`${API_URL}/admin/users/`) && response.request().method() === 'DELETE'
  ))
  await confirmation.getByRole('button', { name: 'OK', exact: true }).click()
  expect((await deleteResponse).status()).toBe(200)
  await expect(page.getByRole('row').filter({ hasText: email })).toHaveCount(0)
})
