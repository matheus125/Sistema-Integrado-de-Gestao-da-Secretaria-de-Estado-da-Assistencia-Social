# 08 — Resumo executivo

## Diagnóstico geral do SIGES

O SIGES está em estágio avançado de desenvolvimento/homologação. A arquitetura funcional cobre os oito módulos planejados e cinco domínios transversais. Transporte e Help Desk possuem regras operacionais maduras e boa cobertura backend; Administração e Materiais têm lacunas relevantes de testes; segurança e operação impedem produção.

| Indicador | Total |
|---|---:|
| Módulos RBAC | 8 |
| Domínios transversais | 5 |
| Funcionalidades inventariadas | 83 |
| Com alguma execução/evidência dinâmica | 66 |
| Funcionando integralmente | 50 |
| Parciais | 11 |
| Com erro | 5 |
| Não implementadas | 5 |
| Não testadas | 10 |
| Bloqueadas | 2 |
| Cobertura de execução | 79,5% |
| Aprovação integral entre itens executados | 75,8% |

Cobertura de execução e aprovação são métricas distintas: uma falha reproduzida conta como executada, mas não aprovada.

## Resumo por domínio

| Domínio | Total | Funcionando | Parcial | Erro | Não impl. | Não testada | Bloq. | Execução |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Autenticação | 6 | 3 | 0 | 0 | 3 | 0 | 0 | 50,0% |
| Core/Dashboard | 5 | 5 | 0 | 0 | 0 | 0 | 0 | 100% |
| Administração | 4 | 1 | 0 | 0 | 0 | 3 | 0 | 25,0% |
| Transporte | 8 | 6 | 1 | 0 | 0 | 1 | 0 | 87,5% |
| Materiais/Patrimônio | 5 | 0 | 1 | 0 | 0 | 4 | 0 | 20,0% |
| Informática/Help Desk | 29 | 23 | 4 | 1 | 0 | 1 | 0 | 96,6% |
| Relatórios | 3 | 2 | 1 | 0 | 0 | 0 | 0 | 100% |
| Auditoria | 2 | 1 | 0 | 0 | 0 | 1 | 0 | 50,0% |
| Configurações | 3 | 2 | 0 | 1 | 0 | 0 | 0 | 100% |
| Banco | 4 | 3 | 1 | 0 | 0 | 0 | 0 | 100% |
| Frontend/UX | 7 | 2 | 2 | 2 | 1 | 0 | 0 | 85,7% |
| Operação | 6 | 2 | 1 | 0 | 1 | 0 | 2 | 50,0% |
| Segurança/dependências | 1 | 0 | 0 | 1 | 0 | 0 | 0 | 100% |

## Segurança

### Confirmadas

- críticas: 0 classificadas como exploração confirmada;
- altas: 3 — webhook sem assinatura, login sem rate limit, segredos sem criptografia;
- médias: 2 — token sem expiração e verify token padrão;
- baixas: headers incompletos como defesa em profundidade, corrigidos no
  template de produção pela FIX-031 e pendentes de comprovação no host final.

### Riscos potenciais

- 42 advisories PHP, incluindo 1 crítico e 15 altos;
- 13 pacotes JS afetados, incluindo 1 crítico e 9 altos;
- token em `localStorage` amplia impacto de XSS;
- exportações sem limite podem causar exaustão de recursos;
- a FIX-028 passou a cobrir negativamente os recursos mais sensíveis de
  anexos, chamados, patrimônio, auditoria, relatórios e histórico; novos
  endpoints ainda exigem manutenção contínua dessa matriz.

Bloqueadores: webhook, dependências, rate limit, segredos e ambiente de produção inseguro.

Atualização de 30/11/2026: webhook, dependências, rate limit, segredos e ciclo
de tokens receberam correções incrementais. A FIX-029 consolidou 21 cenários
permanentes para assinatura e replay do webhook. A prontidão continua negativa
pelas etapas de produção ainda pendentes. Um novo audit Composer encontrou
cinco advisories publicados em 25/11/2026; eles exigem nova avaliação de
dependências, fora do escopo da FIX-029.

## Frontend

- telas testadas: login + 9 rotas autenticadas;
- formulários inventariados: 24; testes interativos concentrados em login/usuário e APIs;
- máscaras: zero implementadas na auditoria original, quando telefone e placa
  também falharam na validação. As FIX-009/FIX-010 corrigiram a validação
  backend e as FIX-014/FIX-015/FIX-016 adicionaram os componentes visuais de
  telefone, placa e moeda BRL; a FIX-017 padronizou datas e horas exibidas sem
  alterar os payloads ISO;
- responsividade: 375/768/1366 sem overflow global nas rotas testadas;
- modais: a FIX-020 aprovou os 27 diálogos em 375/768/1440 px (81/81), sem
  corte/overflow e com foco preso/restaurado;
- bugs visuais confirmados: nenhum bloqueador;
- acessibilidade: a auditoria original encontrou vários botões sem nome; a
  FIX-018 corrigiu 96 casos e confirmou 166/166 controles com nome explícito;
- axe/teclado: a FIX-021 aprovou 19 varreduras e 171 paradas de foco sem
  violações ou falhas automatizadas;
- validação: a FIX-019 associou respostas 422 aos respectivos campos em 24
  formulários, incluindo mensagens múltiplas e chaves aninhadas;
- integração: smoke aprovado sem erro de console/rede após correção da URL do roteiro;
- testes JS próprios: ausentes na auditoria original; após as correções
  incrementais, 47 testes Node e 13 testes Vitest estão aprovados;
- Kanban: a FIX-022 substituiu a carga integral por paginação no banco, com 25
  cartões por padrão, máximo de 100 e controles independentes na interface.
- exportações: a FIX-023 moveu CSV/XLSX/PDF para fila com timeout, limites por
  formato, armazenamento privado, propriedade do download e expiração.
- paginação: a FIX-024 impôs teto global configurável nas 16 listagens; valores
  inválidos ou acima de 100 recebem 422 antes da consulta.
- estrutura: a FIX-025 reduziu `ReportController` de 591 para 123 linhas,
  desacoplou as exportações da camada HTTP e extraiu o quadro Kanban para um
  componente próprio, sem mudar os contratos funcionais.
- testes unitários Vue: a FIX-026 incorporou Vitest/JSDOM para formulários,
  login, store de autenticação e serviço API, com 13 testes e audit npm em zero.
- E2E: a FIX-027 incorporou Playwright com cinco testes para login, nove rotas
  em duas viewports, CRUD de usuário e respostas 403/422 em SQLite descartável.
- autorização/IDOR: a FIX-028 adicionou 7 testes/59 asserções e corrigiu a
  geração de conhecimento por chamado externo e o vínculo de patrimônio de
  outro setor.
- webhook: a FIX-029 ampliou a suíte assinada para 21 testes/78 asserções e
  passou a rejeitar do processamento mensagens sem ID deduplicável.

## Backend

- 143 rotas API;
- pelo menos 53 padrões literais de endpoint exercitados pela suíte, além de 18 variantes de relatório e chamadas E2E;
- 194 testes/1.241 asserções aprovados após a FIX-029;
- 401, 403, 404 e 422 exercitados; 201 confirmado em criações; 409 não é adotado explicitamente;
- duas falhas IDOR confirmadas e corrigidas pela FIX-028: conhecimento a partir
  de chamado externo e patrimônio externo vinculado ao chamado;
- falhas na auditoria original: webhook, rate limit, telefone/placa, expiração e
  segredos; as respectivas correções incrementais estão registradas no status;
- arquitetura: `ReportController` foi reduzido a 123 linhas pela FIX-025;
  controllers de 827/746 linhas e páginas Vue grandes permanecem como risco
  residual.

## Banco

- MySQL 8.4.11, utf8mb4, strict mode;
- 24 migrations aplicadas;
- 59 tabelas, 99 FKs, 269 entradas de índice;
- zero órfãos detectados;
- transações/locks em estoque e patrimônio;
- concorrência real MySQL ainda não validada;
- nenhum risco imediato de perda de dados foi reproduzido;
- na auditoria original, a restauração de backup não foi executada; a FIX-008
  validou posteriormente backup/restore em MySQL descartável, com 59 tabelas,
  99 FKs, 26 migrations e contagens/hashes íntegros;

## Help Desk

| Fase | Estado | Evidência |
|---|---|---|
| A — Fundação | CONCLUÍDA | categorias, tipos, paginação, datas, notas, timeline e cancelamento testados |
| B — Gestão operacional | CONCLUÍDA | equipes, atribuição, SLA/calendário, escalonamento, notificações e Kanban paginado |
| C — Experiência | PARCIAL | meus chamados, avaliação, templates e conhecimento funcionam; WhatsApp possui assinatura/replay testados localmente, sem validação contra conta Meta real |
| D — Gestão técnica | CONCLUÍDA | patrimônio, causa, checklists, tarefas, relações e incidentes presentes; partes com cobertura parcial |
| E — Automação | CONCLUÍDA | regras, catálogo, aprovações, impacto/urgência e preventiva testados |
| F — Gestão e BI | CONCLUÍDA | dashboards, indicadores, recorrência e 18 relatórios |
| G — Consolidação | PARCIAL | testes backend e deploy evoluíram; segurança, frontend tests, máscaras, CI e produção pendentes |

Fase atual: **G — Consolidação parcial**. Última fase sequencial considerada concluída: **F — Gestão e BI**.

## Prontidão para produção

### NÃO PRONTO

Justificativa original baseada em evidências históricas:

1. webhook anônimo criou chamado no banco isolado;
2. login aceitou dez tentativas sem 429;
3. dependências têm avisos críticos/altos;
4. segredos são JSON não criptografado;
5. readiness local falha em debug, HTTPS, cookie, mail, usuário DB e senhas padrão;
6. CI/CD, restore e monitoramento não foram comprovados na auditoria original;
   as FIX-008, FIX-030 e FIX-033 prepararam e validaram esses componentes
   localmente, permanecendo ativação remota, sonda externa e restore periódico/off-site.

Os itens 1 a 4 foram corrigidos pelas FIX-001 a FIX-006 e consolidados pela
FIX-029. A FIX-030 incorporou a pipeline, atualmente bloqueada pelos novos
advisories Composer. A FIX-031 endureceu o template Nginx e seus headers. A
FIX-032 entregou configuração segura e aprovou 33/33 controles em MySQL 8.4
isolado. A FIX-033 adicionou dez checks operacionais, alertas opcionais e timer;
permanecem o provisionamento/validação no host final, sonda externa e
continuidade/restore periódico.

## Próximas 10 ações recomendadas

1. Concluída: assinatura e replay do webhook validados nas FIX-001/FIX-029.
2. Atualizar dependências vulneráveis com regressão completa.
3. Adicionar rate limiting ao login.
4. Criptografar e rotacionar segredos; eliminar defaults.
5. Configurar expiração/inatividade de tokens.
6. Modelo concluído na FIX-032; aplicar credenciais reais via cofre e repetir o
   production-check no host de homologação/produção.
7. Concluída: CRUD de Administração/Materiais na FIX-007 e matriz negativa de
   IDOR na FIX-028.
8. Validar e mascarar telefone, placa e moeda.
9. Concluída: paginação do Kanban na FIX-022 e exportações assíncronas/limitadas
   na FIX-023.
10. Pipeline concluída na FIX-030 e monitor preparado na FIX-033; corrigir os
    gates Composer/npm, ativar a sonda externa e executar restore periódico.
