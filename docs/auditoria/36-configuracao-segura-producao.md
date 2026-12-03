# 36 — FIX-032: configuração segura de produção

Data da validação final: 01/12/2026.

## Diagnóstico

O modelo de produção já declarava `APP_ENV=production`, debug desligado, MySQL
e cookie seguro, mas o diagnóstico aceitava qualquer `APP_KEY` preenchida,
qualquer usuário diferente de `root/dev`, senha de banco vazia, CORS local,
sessão não criptografada e App Secret ausente. Também não verificava grants,
permissões do `.env`, ciphertext corrompido ou `HttpOnly`/`SameSite`.

O `config/cors.php` sempre acrescentava `http://localhost:9000`, inclusive em
produção. O template não separava operacionalmente o usuário CRUD daquele usado
para migrations.

## Correção aplicada

`ProductionReadiness` centraliza 33 controles sem imprimir valores sensíveis:

- ambiente production, debug desligado e APP_KEY AES válida com diversidade;
- chaves anteriores válidas para rotação controlada;
- URL e origem CORS HTTPS, sem localhost, IP privado ou domínio placeholder;
- `.env` sem escrita pelo grupo e sem acesso para outros usuários;
- MySQL estrito com schema/usuário dedicados, senha forte e `DB_URL` vazio;
- conexão local ou CA TLS quando o banco é remoto;
- conta efetivamente conectada igual à configurada;
- grants limitados a CRUD no único schema da aplicação, sem DDL, privilégios
  globais ou `GRANT OPTION`;
- sessão em banco, payload criptografado e cookie host-only com `Secure`,
  `HttpOnly` e `SameSite` seguro;
- bcrypt com custo mínimo 12, filas e timeouts coerentes;
- build, diretórios, SMTP TLS não local e Meta App Secret forte;
- ausência das senhas padrão conhecidas;
- segredos persistidos sem legado em claro e com ciphertext descriptografável;
- Verify Token forte.

O CORS local agora existe somente fora de produção. O modelo de ambiente passou
a declarar sessão criptografada, cookie próprio, rotação de APP_KEY, CA do
MySQL e SMTP TLS. Nenhum valor real foi inserido.

`deploy/mysql/siges-users.sql.example` cria senhas aleatórias e separa:

- `siges_app`, limitado a `SELECT`, `INSERT`, `UPDATE` e `DELETE`;
- `siges_deploy`, reservado a migrations e nunca usado pelo PHP-FPM.

## Testes automatizados

`ProductionReadinessTest` possui cinco cenários:

1. configuração fictícia segura aprovada;
2. chaves, URLs, banco, cookies e segredos inseguros rejeitados;
3. parser de grants aceita somente CRUD no schema correto;
4. senha seed, segredo em claro e ciphertext corrompido detectados;
5. templates sem credenciais, grants globais ou senhas fixas.

Os testes direcionados, junto à regressão do Verify Token, aprovaram 12 testes
e 103 asserções.

## Regressão completa

| Verificação | Resultado |
|---|---|
| Pint | aprovado |
| PHPStan/Larastan nível 1 | aprovado, zero erros |
| Laravel | 199 testes/1.313 asserções aprovados |
| ESLint | aprovado, zero erros |
| Node | 47 testes aprovados |
| Vitest | 13 testes aprovados |
| Build Quasar | aprovado, 39 arquivos JS e 669,74 KB |
| Playwright | 5 testes E2E aprovados |
| Template SQL | executado no MySQL 8.4.11; senha aleatória e grants CRUD aprovados |

## Ensaio MySQL isolado

Foi iniciado `mysql:8.4` em contêiner com filesystem temporário. O ensaio:

1. criou o schema sintético `siges_fix032`;
2. aplicou as 27 migrations como administrador temporário;
3. criou `siges_app` com somente CRUD;
4. executou `SystemSettingSeeder` como esse usuário;
5. usou APP_KEY, senha e tokens fictícios;
6. executou `php artisan siges:production-check`.

Resultado: **33/33 controles em OK**. O contêiner, schema e credenciais foram
removidos ao final. O MySQL real e o `.env` local não foram modificados.

O arquivo `siges-users.sql.example` também foi executado integralmente em uma
segunda instância descartável. As senhas aleatórias foram suprimidas da saída;
`SHOW GRANTS` confirmou apenas `USAGE` global e CRUD no schema `siges`.

## Riscos e ações do administrador

- gerar e armazenar APP_KEY, senhas, SMTP e tokens no cofre institucional;
- preservar APP_KEY ao migrar dados já criptografados;
- substituir todos os domínios `example.org`;
- restringir os hosts das contas MySQL e configurar CA se o banco for remoto;
- usar `siges_deploy` apenas durante migrations e `siges_app` nos serviços;
- converter qualquer segredo legado com backup verificado;
- trocar/remover as contas seed antes da liberação;
- repetir os 33 controles no host real após `config:cache`;
- validar DNS, certificado, SMTP e integrações externamente.

O ensaio não criou credenciais de produção, não enviou e-mails/mensagens e não
autoriza promoção enquanto o Composer audit da FIX-030 permanecer bloqueado.

## Conclusão

A configuração segura está preparada e validada em ambiente isolado. A FIX-032
fica concluída tecnicamente, condicionada ao provisionamento de valores reais
pelo administrador no host autorizado.
