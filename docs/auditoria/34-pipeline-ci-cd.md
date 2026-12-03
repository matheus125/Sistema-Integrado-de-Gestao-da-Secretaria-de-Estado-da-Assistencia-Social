# 34 — Pipeline CI/CD e quality gates

Data da validação local: 30/11/2026.

## Escopo

A FIX-030 substituiu o workflow isolado de Playwright por uma pipeline única em
`.github/workflows/ci.yml`, disparada em pull requests, pushes para `main` e
execução manual. A pipeline usa permissões somente de leitura, cancela execuções
obsoletas da mesma referência e não contém credenciais ou deploy externo.

O termo CD nesta etapa representa a geração rastreável do artefato SPA. Não foi
adicionado envio para servidor porque domínio, ambiente GitHub, destino,
credenciais e política de aprovação ainda não foram definidos. O artefato fica
disponível por sete dias para uma publicação posteriormente aprovada.

## Jobs obrigatórios

| Job | Gates |
|---|---|
| `backend` | Composer válido, requisitos da plataforma, Pint, PHPStan/Larastan, 27 migrations em SQLite descartável e suíte Laravel |
| `frontend` | ESLint para JavaScript/Vue, testes Node/Vitest, build Quasar e upload do SPA |
| `audit-composer` | `composer audit --locked`, bloqueante e sem lista de exceções |
| `audit-npm` | `npm audit --audit-level=moderate`, bloqueante |
| `e2e` | Chromium, backend/frontend isolados, SQLite temporário e artefatos de diagnóstico em falha |

O E2E depende dos jobs `backend` e `frontend`. Os audits são independentes para
que ambos produzam resultado mesmo quando um ecossistema encontra problema. Não
há `continue-on-error` nos gates de segurança.

## Ferramentas incorporadas

- Larastan 3.15.0 e PHPStan 2.3.7;
- configuração `phpstan.neon.dist`, inicialmente no nível 1 sobre toda a pasta
  `app`;
- comandos Composer `lint`, `analyse` e `quality`;
- ESLint 10, `@eslint/js`, `eslint-plugin-vue` e `globals`;
- `eslint.config.js` com regras essenciais Vue e proibição de `v-html`;
- teste estrutural permanente que exige os cinco jobs, todos os comandos e
  ausência de deploy externo ou `continue-on-error`.

O nível 5 do PHPStan foi avaliado antes da definição do gate e encontrou 102
problemas, principalmente tipos dinâmicos de relações/casts Eloquent. Nenhum
erro foi suprimido com baseline ou comentários. O nível 1 foi adotado como
ponto inicial verificável sobre toda a aplicação; a elevação incremental fica
registrada como dívida técnica.

Para tornar o lint real e bloqueante, Pint formatou mecanicamente 47 arquivos
PHP que já estavam fora do padrão. A regressão completa comprovou que a
normalização de estilo não alterou o comportamento.

## Isolamento e segurança

- testes Laravel usam SQLite `:memory:` pelo `phpunit.xml`;
- migrations usam somente `database/ci.sqlite` no runner descartável;
- Playwright usa `/tmp/siges-playwright-8010.sqlite` e remove o arquivo ao fim;
- App Key e credenciais E2E são valores fictícios exclusivos do runner;
- nenhum seeder ou migration é executado contra o MySQL real;
- o workflow possui somente `contents: read`;
- nenhum segredo de produção foi criado, lido ou alterado.

## Validação local equivalente

| Gate | Resultado |
|---|---|
| Sintaxe do workflow YAML | válida; 5 jobs reconhecidos |
| `composer validate --strict` | aprovado |
| `composer check-platform-reqs` local | bloqueado: host usa PHP 8.5.4 e PhpSpreadsheet exige `<8.5`; CI fixa PHP 8.4 |
| Pint | aprovado |
| PHPStan/Larastan nível 1 | aprovado, zero erros |
| ESLint JavaScript/Vue | aprovado, zero erros |
| Migrations isoladas | 27 executadas e listadas como `Ran` |
| Laravel | 194 testes, 1.241 asserções, aprovados |
| Node | 42 testes aprovados, incluindo 2 da pipeline |
| Vitest | 13 testes aprovados |
| Build Quasar SPA | aprovado; 39 arquivos JS, 669,74 KB |
| Playwright | 5 testes aprovados |
| npm audit | 0 vulnerabilidades |
| Composer audit | bloqueado por 5 advisories em 3 pacotes Symfony |
| SQLite residual E2E | nenhum |

## Bloqueio de segurança ativo

O job `audit-composer` ficará vermelho até a atualização controlada dos pacotes
afetados por cinco advisories publicados em 25/11/2026:

- `symfony/http-kernel`;
- `symfony/mailer`;
- `symfony/routing`.

Esse resultado é o comportamento esperado do gate. Os advisories não foram
ignorados nem adicionados a uma allowlist, e as dependências de runtime não
foram atualizadas dentro da FIX-030.

## Ativação no GitHub

Depois do commit/push, configurar a proteção de `main` para exigir os checks:

- `Backend — lint, análise, migrations e testes`;
- `Frontend — lint, testes e build`;
- `Segurança — Composer audit`;
- `Segurança — npm audit`;
- `E2E — Playwright Chromium`.

Impedir merge com conversa pendente e exigir pull request. A primeira execução
remota ainda precisa confirmar disponibilidade dos runners e cache; não houve
push nesta etapa.

## Riscos residuais

- o Composer audit bloqueia atualmente a pipeline por vulnerabilidades reais;
- o host local em PHP 8.5 não satisfaz o limite atual do PhpSpreadsheet; runners
  e produção devem permanecer em PHP 8.4 até atualização homologada;
- PHPStan está no nível 1; o nível 5 possui 102 pendências não suprimidas;
- a pipeline usa apenas Chromium no E2E;
- não há cobertura de concorrência MySQL no runner padrão;
- o artifact SPA não contém backend, `.env`, anexos ou migrations;
- deploy com aprovação, rollback e ambiente protegido depende da definição da
  infraestrutura e não deve ser improvisado com credenciais no workflow.

## Conclusão

A FIX-030 está **VALIDADA COM GATE DE SEGURANÇA BLOQUEADO**. Análise estática,
lint, testes, migrations, audits, build e E2E estão incorporados de forma
permanente. Todos os gates funcionais passam localmente; o audit Composer impede
uma liberação verde até que os cinco advisories sejam corrigidos.
