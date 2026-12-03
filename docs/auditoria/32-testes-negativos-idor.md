# 32 — Testes negativos de autorização e IDOR

Data da validação: 30/11/2026.

## Escopo

A FIX-028 ampliou a cobertura negativa dos recursos privados de anexos,
chamados, patrimônio, auditoria, relatórios e histórico. A análise incluiu as
rotas autenticadas, controllers, `ItTicketPolicy`, middleware de permissão,
escopo por setor, propriedade das exportações e autorização herdada do recurso
pai pelos anexos.

Os dados usados são sintéticos, criados por `RefreshDatabase` em SQLite de
teste. Arquivos usam `Storage::fake('local')`. Nenhum dado ou schema do MySQL
real foi acessado ou modificado.

## Vulnerabilidades confirmadas

### Artigo de conhecimento a partir de chamado externo

`POST /api/it/knowledge/from-ticket/{ticket}` verificava somente
`informatica.editar`. Um supervisor de um setor podia informar diretamente o
ID de um chamado de outro setor e criar um artigo com seu conteúdo, sem passar
pela regra de visualização do chamado.

Correção: `ItKnowledgeArticleController::fromTicket()` agora exige também
`$request->user()->can('view', $ticket)` antes de criar o artigo.

### Patrimônio externo vinculado a chamado

Na criação e atualização de chamados, `primary_asset_id` e `asset_ids` eram
validados apenas quanto à existência. Um usuário de TI sem acesso global podia
vincular diretamente um patrimônio de outro setor a um chamado acessível.

Correção: `ItTicketController` passou a validar todos os IDs de patrimônio
selecionados. Perfis sem acesso global só podem usar patrimônios do próprio
setor; patrimônio sem setor ou de setor diferente recebe `403`. Administrador
Geral e perfis com `informatica.aprovar` preservam o acesso global previsto.

## Cobertura funcional obtida

| Módulo | Cenários cobertos |
|---|---|
| Autenticação | visitante recebe `401` em recurso privado dos seis domínios, sem conteúdo sensível |
| Chamados | detalhe, recomendações, alteração, status, mensagem, tarefa e geração de conhecimento por ID externo recebem `403` |
| Histórico | timeline de chamado externo recebe `403`; visitante recebe `401` |
| Anexos | listagem, upload, download e exclusão em chamado externo recebem `403`; registro e arquivo permanecem |
| Patrimônio | leitura, alteração e exclusão direta de item externo recebem `403`; criação/alteração de chamado não aceita vínculo externo |
| Auditoria | logs e opções exigem `auditoria.visualizar`; perfil sem permissão não recebe marcador nem e-mail; administrador mantém acesso legítimo |
| Relatórios | status e download de exportação pertencente a outro usuário recebem `403`, inclusive entre administradores |
| Integridade | requisições rejeitadas não criam artigo, mensagem, tarefa, chamado, pivô ou arquivo e não alteram/excluem registros existentes |

A suíte específica executa 27 requisições negativas e 3 verificações positivas
de regressão, distribuídas em 7 testes e 59 asserções. Não foi coletada métrica
de cobertura por linha porque o ambiente não possui driver de code coverage; a
cobertura informada é funcional, por endpoint e operação sensível.

## Arquivos da FIX-028

- `tests/Feature/IdorProtectionTest.php` — nova suíte negativa;
- `app/Http/Controllers/Api/It/ItKnowledgeArticleController.php` — autorização
  do chamado antes de gerar conhecimento;
- `app/Http/Controllers/Api/It/ItTicketController.php` — escopo dos patrimônios
  vinculados;
- relatórios da auditoria atualizados com as evidências desta correção.

## Resultados

| Validação | Resultado |
|---|---|
| FIX-028 direcionada | 7 testes, 59 asserções, aprovados |
| Regressão dos módulos afetados | 58 testes, 471 asserções, aprovados |
| Laravel completa | 184 testes, 1.201 asserções, aprovados |
| Frontend Node | 40 testes aprovados |
| Frontend Vitest | 13 testes aprovados |
| Playwright E2E isolado | 5 testes aprovados |
| Audit npm | 0 vulnerabilidades |
| Pint | aprovado nos três arquivos PHP da FIX-028 |
| Build Quasar SPA | aprovado |

## Riscos residuais e pendências

- as regras de acesso permanecem distribuídas entre middleware, uma Policy e
  controllers; novos endpoints devem receber teste negativo antes de serem
  publicados;
- a auditoria é global para quem possui `auditoria.visualizar`, conforme o
  contrato atual; se houver futura segregação de auditoria por setor, será
  necessária uma regra de escopo adicional;
- a matriz cobre os recursos de maior risco previstos na FIX-028, mas não é uma
  enumeração automática de todas as 143 rotas da API;
- ZIP e documentos enviados continuam sem varredura antimalware, risco de
  upload já documentado e fora do escopo IDOR;
- Firefox e WebKit não integram a suíte E2E atual;
- a FIX-029 foi validada posteriormente e está documentada em
  `33-cobertura-webhook-assinado.md`.

## Conclusão

A FIX-028 está **VALIDADA**. As duas falhas IDOR encontradas foram corrigidas,
as operações rejeitadas não vazam os marcadores testados nem alteram dados, e
os fluxos legítimos e a regressão completa permanecem aprovados.
