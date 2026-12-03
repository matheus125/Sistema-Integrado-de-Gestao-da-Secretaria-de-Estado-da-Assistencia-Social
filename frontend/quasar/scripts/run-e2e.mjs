import { spawn } from 'node:child_process'
import { rm } from 'node:fs/promises'
import { basename, dirname, resolve } from 'node:path'

const databaseFile = process.env.SIGES_E2E_DB || '/tmp/siges-playwright-8010.sqlite'
const filename = basename(databaseFile)

if (dirname(databaseFile) !== '/tmp' || !filename.startsWith('siges-playwright-') || !filename.endsWith('.sqlite')) {
  throw new Error(`Caminho de banco E2E recusado para limpeza: ${databaseFile}`)
}

const playwrightCli = resolve('node_modules/@playwright/test/cli.js')
const child = spawn(process.execPath, [playwrightCli, 'test', ...process.argv.slice(2)], {
  env: { ...process.env, SIGES_E2E_DB: databaseFile },
  stdio: 'inherit'
})

for (const signal of ['SIGINT', 'SIGTERM']) {
  process.on(signal, () => child.kill(signal))
}

let exitCode

try {
  exitCode = await new Promise((resolveExit, reject) => {
    child.once('error', reject)
    child.once('exit', code => resolveExit(code ?? 1))
  })
} finally {
  await new Promise(resolveWait => setTimeout(resolveWait, 250))
  await rm(databaseFile, { force: true })
}

process.exitCode = exitCode
