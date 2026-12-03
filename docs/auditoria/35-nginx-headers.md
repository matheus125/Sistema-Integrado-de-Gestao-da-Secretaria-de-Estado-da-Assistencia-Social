# 35 — FIX-031: Nginx, TLS e headers de segurança

Data da validação local: 30/11/2026.

## Escopo e diagnóstico

O template anterior redirecionava HTTP para HTTPS e enviava `nosniff` e
`Referrer-Policy`, mas não declarava versões TLS, CSP, HSTS nem proteção contra
enquadramento. O limite de 55 MiB era global, embora somente anexos precisem de
corpos grandes. O `location` de `index.html` também declarava `add_header` e,
pelas regras de herança do Nginx, cancelaria os headers definidos no nível do
servidor caso eles fossem simplesmente adicionados ali.

O HTML do Quasar continha uma CSP por `<meta>` com origens locais de
desenvolvimento. Além de ser duplicada em produção, essa forma não suporta
`frame-ancestors` e poderia divergir da política emitida pelo proxy.

## Correção aplicada

O arquivo `deploy/nginx/siges.conf.example` passou a:

- redirecionar para o host canônico com 308, preservando método e corpo;
- ocultar a versão do Nginx tanto no HTTP de redirecionamento quanto no HTTPS;
- aceitar somente TLS 1.2 e 1.3, com cache de sessão e tickets desabilitados;
- usar a sintaxe HTTP/2 atual do Nginx 1.26+;
- emitir CSP, HSTS, `X-Frame-Options: DENY`, `nosniff`, Referrer Policy,
  Permissions Policy, COOP, CORP e política para conteúdo cross-domain;
- aplicar todos os headers com `always`, inclusive em erros;
- restringir `script-src` e `connect-src` à mesma origem, sem `unsafe-eval`,
  origens HTTP, localhost ou curingas;
- impedir `frame-src`, `frame-ancestors` e `object-src`;
- limitar corpos a 1 MiB por padrão e liberar 55 MiB somente para a rota de
  anexos, cujo arquivo continua limitado a 50 MiB pelo Laravel/PHP;
- preservar a herança dos headers no shell SPA usando `expires -1`, sem um
  `add_header` dentro do `location`.

A CSP duplicada foi removida de `frontend/quasar/index.html`; o header Nginx é
a fonte única da política de produção. `style-src 'unsafe-inline'` foi mantido
porque o Quasar usa estilos dinâmicos inline. Scripts inline continuam
proibidos.

## Testes

`frontend/quasar/tests/nginx-security.test.js` adiciona cinco cenários:

1. redirecionamento canônico e somente TLS 1.2/1.3;
2. presença de todos os headers com `always`;
3. CSP sem origens locais e sem fonte duplicada no HTML;
4. alinhamento dos limites Nginx, PHP-FPM e Laravel;
5. preservação dos headers no `index.html`.

Resultados locais:

| Verificação | Resultado |
|---|---|
| Testes direcionados | 5/5 aprovados |
| ESLint | aprovado, zero erros |
| Testes Node | 47/47 aprovados |
| Vitest | 13/13 aprovados |
| Laravel | 194 testes/1.241 asserções aprovados |
| Playwright | 5/5 E2E aprovados |
| Build Quasar SPA | aprovado, 39 arquivos JS e 669,74 KB |
| `nginx -t` | aprovado na imagem oficial `nginx:1.30.8-alpine` |
| Resposta HTTPS isolada | HTTP/2 200, CSP/HSTS/frame headers confirmados |
| Redirecionamento isolado | 308 com host e caminho canônicos confirmados |

O certificado utilizado no `nginx -t` foi autogerado, fictício e removido ao
fim do teste. Nenhum serviço foi instalado ou recarregado e nenhum tráfego real
foi enviado.

O ensaio de runtime detectou inicialmente a versão do Nginx no bloco HTTP. A
causa era o `server_tokens off` limitado ao bloco HTTPS; o redirecionamento foi
corrigido e o teste permanente agora exige a diretiva nos dois servidores.

## Riscos e validações pendentes

- DNS, cadeia do certificado, renovação, resposta HTTPS e protocolos aceitos
  precisam ser testados no host final.
- HSTS usa `includeSubDomains`; o administrador deve confirmar HTTPS permanente
  em todos os subdomínios antes da publicação. Preload não foi habilitado.
- A CSP pressupõe SPA e API na mesma origem. Uma API externa exige incluir sua
  origem HTTPS exata em `connect-src` e repetir a regressão.
- `style-src 'unsafe-inline'` permanece como concessão de compatibilidade do
  Quasar e deve ser reavaliado se o frontend migrar para nonces/hashes.
- Os limites de upload reduzem exposição, mas não substituem antimalware,
  quarentena ou política de retenção.
- O template não foi aplicado a um servidor real nesta etapa.

## Conclusão

SEC-007 está corrigida no artefato de implantação e possui regressão automática.
A FIX-031 está validada localmente; a comprovação operacional permanece ligada
ao domínio e ao servidor que serão definidos para produção.

Referências: [módulo SSL do Nginx](https://nginx.org/en/docs/http/ngx_http_ssl_module.html),
[headers do Nginx](https://nginx.org/en/docs/http/ngx_http_headers_module.html) e
[limite de corpo](https://nginx.org/en/docs/http/ngx_http_core_module.html#client_max_body_size).
