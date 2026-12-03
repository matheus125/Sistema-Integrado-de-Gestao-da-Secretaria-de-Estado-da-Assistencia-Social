import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const nginx = readFileSync('../../deploy/nginx/siges.conf.example', 'utf8')
const phpFpm = readFileSync('../../deploy/php/siges-pool.conf.example', 'utf8')
const uploadRequest = readFileSync('../../app/Http/Requests/AttachmentUploadRequest.php', 'utf8')
const indexHtml = readFileSync('index.html', 'utf8')

test('Nginx força HTTPS e restringe TLS a versões modernas', () => {
  assert.match(nginx, /return 308 https:\/\/siges\.example\.org\$request_uri;/)
  assert.match(nginx, /ssl_protocols TLSv1\.2 TLSv1\.3;/)
  assert.doesNotMatch(nginx, /ssl_protocols[^;]*(?:TLSv1(?:\.0)?|TLSv1\.1)[ ;]/)
  assert.match(nginx, /ssl_session_cache shared:SIGES_TLS:10m;/)
  assert.match(nginx, /ssl_session_tickets off;/)
  assert.equal(nginx.match(/server_tokens off;/g)?.length, 2)
})

test('headers defensivos são enviados inclusive em respostas de erro', () => {
  for (const header of [
    'Content-Security-Policy',
    'Strict-Transport-Security',
    'X-Frame-Options',
    'X-Content-Type-Options',
    'Referrer-Policy',
    'Permissions-Policy',
    'Cross-Origin-Opener-Policy',
    'Cross-Origin-Resource-Policy',
    'X-Permitted-Cross-Domain-Policies',
  ]) {
    assert.match(nginx, new RegExp(`^ {4}add_header ${header} .+ always;$`, 'm'))
  }

  assert.match(nginx, /frame-ancestors 'none'/)
  assert.match(nginx, /object-src 'none'/)
  assert.match(nginx, /script-src 'self'/)
  assert.doesNotMatch(nginx, /script-src[^;]*'unsafe-(?:inline|eval)'/)
  assert.match(nginx, /Strict-Transport-Security "max-age=31536000; includeSubDomains" always;/)
  assert.match(nginx, /X-Frame-Options DENY always;/)
})

test('CSP de produção possui uma única fonte no cabeçalho HTTP', () => {
  assert.doesNotMatch(indexHtml, /http-equiv=["']Content-Security-Policy["']/i)
  assert.doesNotMatch(nginx, /connect-src[^;]*(?:localhost|127\.0\.0\.1|ws:|http:)/)
  assert.match(nginx, /connect-src 'self'/)
  assert.match(nginx, /upgrade-insecure-requests/)
})

test('upload grande fica limitado à rota de anexos e alinhado entre camadas', () => {
  assert.match(nginx, /^ {4}client_max_body_size 1m;$/m)
  assert.match(
    nginx,
    /location \^~ \/api\/attachments\/ \{[\s\S]*?client_max_body_size 55m;[\s\S]*?client_body_timeout 60s;[\s\S]*?\}/,
  )
  assert.match(phpFpm, /upload_max_filesize\] = 50M/)
  assert.match(phpFpm, /post_max_size\] = 55M/)
  assert.match(uploadRequest, /'max:51200'/)
})

test('cache do shell SPA não cancela a herança dos headers de segurança', () => {
  const indexLocation = nginx.match(/location = \/index\.html \{([\s\S]*?)\}/)?.[1] ?? ''

  assert.match(indexLocation, /expires -1;/)
  assert.doesNotMatch(indexLocation, /add_header/)
})
