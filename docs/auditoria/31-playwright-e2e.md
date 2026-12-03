# 31 — Playwright E2E permanente

Data da validação: 23/11/2026.

## Escopo

A FIX-027 incorporou Playwright ao frontend com execução local e em GitHub
Actions. A suíte cobre autenticação, as nove rotas funcionais, um CRUD principal,
respostas 403/422 e responsividade. A pipeline completa de qualidade e deploy
permanece reservada à FIX-030.

## Ambiente isolado

O comando `npm run test:e2e` controla todo o ciclo:

1. cria `/tmp/siges-playwright-8010.sqlite` com permissão restrita;
2. força `APP_ENV=testing`, SQLite, fila síncrona e cache/sessão em memória;
3. aplica migrations e o `E2ETestSeeder`, protegido contra outros ambientes;
4. inicia Laravel em `127.0.0.1:8010` e Quasar em `127.0.0.1:9010`;
5. executa Chromium headless com um worker;
6. encerra os servidores e remove o SQLite por um wrapper externo.

As contas `@example.test`, senhas, App Secret e verify token utilizados são
fictícios e existem apenas no banco temporário. O MySQL configurado no projeto
não é acessado.

## Cobertura

### Login e navegação

- login real pela interface e persistência do token em `sessionStorage`;
- Dashboard, Administração, Transporte, Materiais, Informática, Manutenção
  preventiva, Auditoria, Relatórios e Configurações;
- cada rota verificada em 1440 × 1000 e 375 × 667 px;
- presença do título, ausência de redirecionamento indevido, zero resposta 500,
  zero erro de runtime e zero overflow horizontal.

### CRUD principal

O CRUD de usuários é exercitado integralmente pela interface:

- abertura do formulário e criação com resposta 201;
- localização na tabela, edição e resposta 200;
- confirmação de exclusão, resposta 200 e remoção da linha.

### Cenários negativos

- usuário autenticado sem permissão recebe 403 ao consultar Administração;
- formulário administrativo inválido recebe 422 com erros estruturados para
  nome, email, senha e status.

## Integração contínua

O workflow originalmente entregue era limitado ao Playwright. Em 30/11/2026, a
FIX-030 o consolidou em `.github/workflows/ci.yml`, preservando o E2E e
adicionando análise estática, lint, migrations, testes Laravel/Node/Vitest,
audits e build. Relatório HTML, traces, screenshots e vídeos de falhas continuam
publicados como artefato por sete dias.

## Resultados

| Verificação | Resultado |
|---|---:|
| Playwright | 5 testes aprovados |
| Matriz de rotas responsivas | 9 rotas × 2 viewports = 18 verificações |
| CRUD principal | criar, editar e excluir aprovados |
| Respostas negativas | 403 e 422 aprovadas |
| Erros HTTP 500/runtime | 0 |
| SQLite residual | 0 arquivos |
| Audit npm | 0 vulnerabilidades |
| Testes Node/Vitest | 40 + 13 aprovados |
| Regressão Laravel | 177 testes, 1.142 asserções |
| Build Quasar SPA | aprovado; 39 arquivos JS, 669,74 KB |

## Riscos residuais

- a matriz permanente usa Chromium; Firefox e WebKit ainda não são executados;
- apenas o CRUD de usuários percorre criação, edição e exclusão completas;
- 403 e 422 são confirmados por requisições reais com Playwright; a FIX-028
  acrescentou a matriz backend negativa dos recursos de maior risco, embora
  novos endpoints ainda exijam testes equivalentes;
- a avaliação visual humana e leitores de tela continuam recomendados;
- a pipeline completa existe, mas o Composer audit impede resultado verde até
  a correção dos advisories atuais.

## Conclusão

A FIX-027 está **VALIDADA**. Playwright passou a ser dependência permanente,
possui servidores e dados isolados, cobre os critérios funcionais e pode ser
executado automaticamente em CI. A FIX-028 foi validada posteriormente em
30/11/2026 e está detalhada em `32-testes-negativos-idor.md`.
