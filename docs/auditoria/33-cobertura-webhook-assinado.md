# 33 — Cobertura permanente do webhook assinado

Data da validação: 30/11/2026.

## Escopo analisado

A FIX-029 revisou o contrato completo do webhook WhatsApp já protegido pela
FIX-001:

- `POST /api/webhooks/whatsapp` usa `VerifyWhatsappWebhookSignature` antes do
  controller;
- a assinatura `X-Hub-Signature-256` tem formato estrito
  `sha256=<64 caracteres hexadecimais>`;
- o HMAC-SHA256 é calculado sobre o corpo bruto com
  `WHATSAPP_BUSINESS_APP_SECRET` e comparado por `hash_equals`;
- segredo ausente falha de forma segura com `503`;
- `GET /api/webhooks/whatsapp` mantém separada a verificação inicial pelo
  Verify Token;
- mensagens recebidas usam `provider_message_id` único e verificação antes e
  dentro da transação para suportar reentregas;
- status de entrega repetido não duplica notificações.

Todos os testes usaram App Secret, Verify Token, telefones, IDs e payloads
fictícios. Não houve comunicação com a Meta nem envio de mensagem real. O
Laravel executou em SQLite em memória e o E2E usou SQLite temporário removido
ao final; o MySQL real não foi acessado.

## Vulnerabilidade confirmada

Uma mensagem assinada sem `messages.*.id` era aceita. Como
`provider_message_id` ficava nulo, a mesma entrega não podia ser reconhecida de
forma persistente e criava mensagens duplicadas em replays.

O teste foi executado antes da correção e falhou ao encontrar um chamado quando
esperava zero registros.

## Correção

`WhatsappWebhookController::messagesFromPayload()` agora exige um identificador
de provedor textual, não vazio e compatível com o limite de 255 caracteres do
banco. Mensagens sem ID válido são ignoradas antes de chamar
`WhatsappTicketService`; nenhum conteúdo do payload ou segredo é escrito no
log.

Reentregas com ID válido continuam respondendo `200`, evitando que o provedor
insista no evento, mas são neutralizadas de forma idempotente: não criam novo
chamado, não duplicam mensagem ou notificação e não alteram o conteúdo original.

## Cobertura permanente

`WhatsappWebhookSecurityTest` possui 21 casos e 78 asserções:

- assinatura válida processa mensagem legítima;
- assinatura inválida, ausente ou de corpo adulterado recebe `401`;
- seis formatos malformados são rejeitados: prefixo ausente, algoritmo errado,
  digest curto, caractere não hexadecimal, prefixo em caixa alta e espaço
  inicial;
- App Secret ausente recebe `503` sem alteração no banco;
- integração desabilitada continua exigindo assinatura antes de responder
  `202`;
- telefone brasileiro inválido é ignorado;
- replay do mesmo ID não duplica chamado ou mensagem;
- replay assinado com conteúdo diferente não altera os dados originais;
- mensagem sem ID do provedor é ignorada e permanece sem efeito no replay;
- registro legado por `metadata.message_id` continua deduplicado;
- assinatura inválida não altera status de entrega;
- status assinado legítimo funciona e seu replay não duplica notificação;
- verificação inicial por Verify Token continua funcionando sem App Secret.

## Arquivos da FIX-029

- `app/Http/Controllers/Api/Webhooks/WhatsappWebhookController.php`;
- `tests/Feature/WhatsappWebhookSecurityTest.php`;
- documentação e status da auditoria.

## Resultados

| Validação | Resultado |
|---|---|
| Webhook assinado | 21 testes, 78 asserções, aprovados |
| WhatsApp, Verify Token e segredos | 39 testes, 160 asserções, aprovados |
| Laravel completa | 194 testes, 1.241 asserções, aprovados |
| Frontend Node | 40 testes aprovados |
| Frontend Vitest | 13 testes aprovados |
| Playwright E2E isolado | 5 testes aprovados |
| Audit npm | 0 vulnerabilidades |
| Audit Composer | 5 advisories novos em 3 pacotes Symfony; fora do escopo da FIX-029 |
| Pint | aprovado |
| Build Quasar SPA | aprovado |

## Configuração administrativa

- provisionar `WHATSAPP_BUSINESS_APP_SECRET` com o App Secret real da aplicação
  Meta no gerenciador seguro do ambiente;
- manter o Verify Token forte separado do App Secret;
- limpar o cache de configuração após alterar o segredo;
- confirmar que o proxy preserva o corpo bruto e o header
  `X-Hub-Signature-256`;
- nunca registrar ou enviar o App Secret em chamados e logs.

## Riscos residuais

- a suíte comprova idempotência sequencial e preserva a constraint única, mas
  não dispara dois webhooks simultâneos em processos MySQL separados;
- não houve validação contra uma conta Meta real, pois isso exigiria credenciais
  e efeitos externos fora do ambiente isolado;
- métricas e alertas operacionais para falhas de assinatura pertencem à
  etapa de monitoramento;
- o `composer audit` de 30/11/2026 encontrou cinco advisories publicados em
  25/11/2026 para `symfony/http-kernel`, `symfony/mailer` e `symfony/routing`;
  a análise/atualização deve ocorrer em uma nova rodada de dependências, sem
  misturá-la à correção do webhook;
- a FIX-030 incluiu a suíte Laravel completa no job obrigatório `backend`.

## Conclusão

A FIX-029 está **VALIDADA**. A autenticação por HMAC permanece protegida, a
lacuna de replay sem ID foi fechada e os fluxos legítimos, reentregas e
verificação inicial possuem cobertura automatizada permanente no repositório.
