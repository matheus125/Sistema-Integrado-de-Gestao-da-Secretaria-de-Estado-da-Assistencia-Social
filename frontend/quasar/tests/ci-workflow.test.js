import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const workflow = readFileSync('../../.github/workflows/ci.yml', 'utf8')

test('pipeline mantém todos os gates obrigatórios da FIX-030', () => {
  for (const job of ['backend', 'frontend', 'audit-composer', 'audit-npm', 'e2e']) {
    assert.match(workflow, new RegExp(`^  ${job}:`, 'm'))
  }

  for (const command of [
    'composer lint',
    'composer analyse',
    'php artisan migrate --force',
    'php artisan test',
    'npm --prefix frontend/quasar run lint',
    'npm --prefix frontend/quasar test',
    'npm --prefix frontend/quasar run build',
    'composer audit --locked',
    'npm audit --prefix frontend/quasar',
    'npm --prefix frontend/quasar run test:e2e',
  ]) {
    assert.ok(workflow.includes(command), `gate ausente: ${command}`)
  }
})

test('audits permanecem bloqueantes e pipeline não faz deploy externo', () => {
  assert.doesNotMatch(workflow, /continue-on-error:\s*true/)
  assert.doesNotMatch(workflow, /\b(?:ssh|scp|rsync)\b/)
  assert.match(workflow, /permissions:\n {2}contents: read/)
  assert.match(workflow, /uses: actions\/upload-artifact@v4/)
})
