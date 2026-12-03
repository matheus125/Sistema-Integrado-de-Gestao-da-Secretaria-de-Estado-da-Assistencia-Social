# 37 — FIX-033: monitoramento e alertas

Data da validação final: 01/12/2026.

## Diagnóstico

O projeto possuía o endpoint público `/up`, worker de filas e timer do
scheduler, mas nenhum processo verificava esses componentes em conjunto. Não
havia heartbeat do scheduler, limite de backlog/idade de jobs, contador de
erros, inspeção de recursos do host, código de saída para automação ou alerta
operacional. Uma indisponibilidade poderia permanecer invisível até ser
percebida por um usuário.

## Correção aplicada

O comando somente leitura `php artisan siges:monitor` passou a verificar:

- disponibilidade HTTP de `/up` e conexão com o banco;
- tamanho individual das filas `exports`, `notifications` e `default`;
- idade do job mais antigo e total de jobs falhos;
- heartbeat gravado a cada minuto pelo scheduler;
- erros `error` ou superiores registrados pelo canal `stack`, sem armazenar
  mensagem, contexto ou stack trace no contador;
- espaço livre, memória disponível e carga por CPU do host Linux.

`--json` produz saída estável para automação e o comando retorna `0` somente
quando todos os controles estão saudáveis. Falhas são registradas como
`critical`, apenas com os identificadores dos checks. Um e-mail síncrono e com
cooldown pode ser habilitado por `MONITOR_ALERT_EMAIL`; ele fica vazio nos
templates e nenhum envio real foi executado. O próprio alerta é excluído do
contador de erros para não criar realimentação.

O estado do monitor usa o cache em arquivo, separado do cache/banco principal,
para continuar detectando indisponibilidade do banco. O timer
`siges-monitor.timer` executa a inspeção a cada cinco minutos e deixa JSON,
erros e código de saída no journal. `Persistent=true` solicita uma execução
após períodos em que o host esteve desligado.

## Limites padrão

| Controle | Limite inicial |
|---|---:|
| jobs por fila | 100 |
| idade do job mais antigo | 300 s |
| jobs falhos | 0 |
| idade do heartbeat | 300 s |
| erros na janela de 5 min | 0 |
| disco livre | 1 GiB e 15% |
| memória disponível | 10% |
| carga de 1 min por CPU | 2,0 |
| cooldown do e-mail | 30 min |

Esses valores são ponto de partida e precisam ser calibrados com volume real
em homologação. A saída não inclui payloads de jobs, exceções, URLs com query,
credenciais ou conteúdo de chamados.

## Testes automatizados

`OperationalMonitoringTest` possui cinco cenários e 37 asserções:

1. estado saudável cobre uptime, banco, filas, scheduler, erros e capacidade;
2. HTTP 503, backlog, job antigo, job falho, erro e heartbeat ausente falham;
3. JSON e códigos de saída `0/1` são apropriados para automação;
4. e-mail é opcional, limitado por cooldown e informa recuperação;
5. `/up`, agenda do heartbeat e unidades systemd estão presentes.

O cenário negativo inclui payload e exceção sintéticos e comprova que esses
valores não aparecem no relatório. A cobertura é funcional sobre os dez checks
do monitor; não foi calculado percentual de linhas porque o ambiente não possui
driver de cobertura PHP.

## Defeito de regressão identificado

Na primeira regressão completa, o resumo de manutenções de veículos retornou
zero no primeiro dia do mês. `completed_at` é uma data, mas o filtro comparava
com limites datetime; no SQLite, a representação textual excluía exatamente o
dia inicial. Os limites passaram a usar datas `Y-m-d`, e o teste fixa o relógio
no primeiro dia do mês. Essa correção não altera o monitoramento nem os dados.

## Resultados

| Verificação | Resultado |
|---|---|
| Testes dirigidos | 5 testes/37 asserções aprovados |
| Laravel completo | 204 testes/1.350 asserções aprovados |
| Pint | aprovado |
| PHPStan/Larastan nível 1 | aprovado, zero erros |
| ESLint | aprovado, zero erros |
| Node | 47 testes aprovados |
| Vitest | 13 testes aprovados |
| Build Quasar | aprovado, 39 arquivos JS e 669,74 KB |
| Playwright | 5 testes E2E aprovados |
| systemd-analyze | unidades do monitor aprovadas; aviso externo apenas do AnyDesk local |
| Composer validate | aprovado |
| Composer audit | bloqueado por 5 advisories Symfony já registrados na FIX-030 |
| npm audit | bloqueado por 1 advisory crítico novo em `cross-spawn` |

Pacotes não foram atualizados porque a FIX-033 não autoriza correção de
dependências. Os dois audits permanecem bloqueadores de promoção.

## Ativação pelo administrador

1. substituir domínios de exemplo e calibrar limites em homologação;
2. instalar `siges-monitor.service` e `.timer` em `/etc/systemd/system`;
3. habilitar primeiro `siges-scheduler.timer` e confirmar o heartbeat;
4. executar `php artisan siges:monitor --json --no-alert` manualmente;
5. autorizar um destinatário operacional, homologar SMTP e só então definir
   `MONITOR_ALERT_EMAIL`;
6. habilitar o timer e acompanhar `journalctl -u siges-monitor`;
7. configurar uma sonda externa para o `/up`, pois o monitor no mesmo host não
   detecta queda total da VM, DNS externo ou falha de rota do usuário.

## Riscos residuais

- unidades não foram instaladas nem executadas no host final;
- uptime local não substitui uma sonda externa em outra rede;
- métricas usam estado local e precisam de estratégia compartilhada em mais de
  um nó;
- não há APM, agregador de logs nem histórico de séries temporais;
- logs/journal precisam de retenção e coleta definidas pela infraestrutura;
- uso real, picos e limites exigem teste de carga em homologação;
- dependências vulneráveis impedem promoção mesmo com o monitor aprovado.

## Conclusão

A FIX-033 fica **validada localmente**: uptime, erros, jobs, filas, scheduler,
espaço e capacidade possuem checks, código de saída, journal e alerta opcional
cobertos por testes. A ativação e a sonda externa continuam sob responsabilidade
da infraestrutura autorizada.
