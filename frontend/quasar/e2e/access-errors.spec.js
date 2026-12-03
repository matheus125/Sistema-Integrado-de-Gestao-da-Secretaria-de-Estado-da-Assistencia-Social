import { expect, test } from '@playwright/test'
import { ADMIN_EMAIL, API_URL, LIMITED_EMAIL, apiToken, bearer } from './support/auth'

test('API bloqueia com 403 um usuário sem permissão administrativa', async ({ request }) => {
  const token = await apiToken(request, LIMITED_EMAIL)
  const response = await request.get(`${API_URL}/admin/users`, { headers: bearer(token) })

  expect(response.status()).toBe(403)
})

test('API devolve 422 estruturado para formulário inválido', async ({ request }) => {
  const token = await apiToken(request, ADMIN_EMAIL)
  const response = await request.post(`${API_URL}/admin/users`, {
    headers: bearer(token),
    data: { name: '', email: 'inválido', password: 'curta', status: 'desconhecido' }
  })

  expect(response.status()).toBe(422)
  const payload = await response.json()
  expect(payload.errors).toEqual(expect.objectContaining({
    name: expect.any(Array),
    email: expect.any(Array),
    password: expect.any(Array),
    status: expect.any(Array)
  }))
})
