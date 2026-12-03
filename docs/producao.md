# Preparação para produção

## Estado atual

O ambiente local continua disponível em http://127.0.0.1:9000 com MySQL.
Nenhum domínio foi publicado nem serviço instalado no sistema operacional.
Os modelos abaixo assumem uma VM Linux com Nginx 1.26+, PHP-FPM 8.4 e MySQL 8.4.
Domínio, servidor, certificados, SMTP e destino externo de backups ainda precisam
ser definidos. Não copiar o `.env` local como configuração pronta de produção.

## Arquivos entregues

- `deploy/production.env.example`: variáveis de produção sem credenciais.
- `deploy/mysql/siges-users.sql.example`: usuários separados para runtime e
  migrations, com senhas aleatórias geradas pelo MySQL e sem grants globais.
- `deploy/nginx/siges.conf.example`: HTTPS, TLS 1.2/1.3, headers defensivos,
  SPA e API no mesmo domínio.
- `deploy/php/siges-pool.conf.example`: pool PHP-FPM, uploads até 50 MiB,
  limite de requisição de 60 segundos.
- `deploy/systemd/siges-queue.service`: filas `exports,notifications,default`.
- `deploy/systemd/siges-scheduler.service` e `.timer`: scheduler a cada minuto.
- `deploy/systemd/siges-monitor.service` e `.timer`: dez checks operacionais a
  cada cinco minutos, com saída no journal e alerta opcional.
- `deploy/systemd/siges-backup.service` e `.timer`: backup diário às 03:00,
  no fuso do servidor, com janela de manutenção.
- `deploy/backup/run-backup.sh`: coordena manutenção e interrupção dos serviços.
- `scripts/backup-mysql.php`: dump MySQL, configuração, anexos e manifesto SHA-256;
  opção `--verify` restaura em um banco novo e compara todo o conteúdo.
- `php artisan siges:production-check`: diagnóstico de configuração, somente leitura.
- `scripts/browser-smoke.cjs`: navegação autenticada e downloads no navegador.
- `scripts/test-mysql-concurrency.php`: cria um schema MySQL descartável, executa
  os cenários multiprocesso da FIX-013 e remove o schema em qualquer resultado.

O frontend compilado usa `/api` por padrão; desenvolvimento mantém a porta 8000.
`QCLI_API_URL` permite substituir o endereço no build quando a arquitetura exigir.
O login não apresenta nem preenche credenciais de demonstração.
O tempo de reserva dos jobs passou para 180 segundos, acima do timeout de 120
segundos dos workers, conforme a documentação de filas do Laravel.
Exportações são geradas pela fila `exports`, armazenadas no disco privado e
expiram por padrão após 60 minutos. O scheduler remove arquivos expirados a
cada hora. Os limites padrão são 10.000 linhas para CSV, 5.000 para XLSX e 500
para PDF; ajuste-os somente após teste de capacidade em homologação.
Listagens autenticadas rejeitam `per_page` fora do intervalo de 1 até
`PAGINATION_MAX_PER_PAGE`, cujo padrão é 100.

### HTTPS, TLS, headers e uploads

O template Nginx aceita somente TLS 1.2/1.3, desabilita tickets de sessão,
redireciona HTTP para o domínio canônico com status 308 e envia os headers de
segurança também em respostas de erro. A CSP restringe scripts e conexões à
mesma origem, impede plugins e enquadramento e força atualização de conteúdo
inseguro. A API e o SPA devem permanecer no mesmo domínio. Se uma arquitetura
futura usar `QCLI_API_URL` externo, acrescente somente a origem HTTPS exata ao
`connect-src`; não use curingas.

O HSTS possui um ano e `includeSubDomains`, mas não solicita preload. Antes de
publicar esse header, confirme que o domínio e todos os seus subdomínios são
servidos permanentemente por HTTPS com certificado válido. Não habilite HSTS
durante uma publicação provisória ou antes de validar a renovação automática do
certificado, pois navegadores que receberem o header deixarão de aceitar HTTP.

O corpo de requisição fica limitado a 1 MiB em geral. Somente
`/api/attachments/` aceita até 55 MiB para acomodar o arquivo de 50 MiB e o
envelope multipart, alinhado a `upload_max_filesize=50M`, `post_max_size=55M` e
à validação Laravel. A exceção não elimina a necessidade de antimalware e
quarentena, que continuam como risco residual dos anexos.

Depois de substituir domínio, certificados e socket, valide antes de recarregar:

```bash
sudo nginx -t
curl -I http://siges.example.org/up
curl -I https://siges.example.org/up
openssl s_client -connect siges.example.org:443 -servername siges.example.org -tls1_2
openssl s_client -connect siges.example.org:443 -servername siges.example.org -tls1_3
```

O primeiro `curl` deve retornar 308 para o domínio canônico. O segundo deve
exibir CSP, HSTS, `X-Frame-Options: DENY`, `nosniff` e os demais headers do
template. Faça também uma verificação externa do certificado e confirme que
TLS 1.0/1.1 são recusados. Guarde a chave privada fora do repositório e com
permissões mínimas para o processo mestre do Nginx.

### Ambiente, credenciais e usuário MySQL

Nunca copie o `.env` local para produção. Crie um novo arquivo a partir de
`deploy/production.env.example`, substitua todos os domínios `example.org` e
mantenha modo 0600 (ou 0640 somente quando o grupo do PHP-FPM precisar de
leitura). O diagnóstico rejeita arquivo gravável pelo grupo ou acessível por
outros usuários.

Em instalação nova, gere a chave sem registrá-la no histórico:

```bash
php artisan key:generate --show
```

Em migração de dados existente, preserve a `APP_KEY` que criptografou os
segredos. Durante rotação, mantenha temporariamente as chaves antigas em
`APP_PREVIOUS_KEYS` e remova-as somente depois de recriptografar e validar os
dados. Nunca execute `key:generate` diretamente sobre uma base existente.

Para o MySQL 8.4, revise e execute `deploy/mysql/siges-users.sql.example` como
administrador no host definido. O arquivo usa `IDENTIFIED BY RANDOM PASSWORD`:
capture as duas senhas exibidas uma única vez e salve-as no cofre institucional.
Não grave o resultado no repositório ou em tickets.

- `siges_app`: usuário permanente do PHP-FPM, workers e scheduler, limitado a
  `SELECT`, `INSERT`, `UPDATE` e `DELETE` no schema `siges`;
- `siges_deploy`: usuário temporário de migrations, com DDL apenas no mesmo
  schema; não deve permanecer no `.env` da aplicação.

Se aplicação e MySQL estiverem em hosts diferentes, restrinja o host da conta
no SQL, configure `MYSQL_ATTR_SSL_CA` e valide a cadeia TLS. Não use `%` em
produção. O `production-check` recusa usuário genérico, senha curta, `DB_URL`
que sobrescreva as variáveis auditadas, grants globais, DDL no usuário da
aplicação e conta conectada diferente da configuração.

Depois das migrations, use novamente `siges_app`, confirme o `.env` protegido,
limpe/cacheie a configuração e execute:

```bash
php artisan config:clear
php artisan config:cache
php artisan siges:production-check
```

Todos os controles devem retornar `OK`. O comando é somente leitura e não
imprime chaves, senhas, tokens ou ciphertext. Também exige URL/CORS HTTPS sem
placeholders, sessão criptografada, cookies `Secure`/`HttpOnly`/`SameSite`,
bcrypt com custo mínimo 12, SMTP TLS não local, App Secret forte, segredos do
banco criptografados e ausência das senhas conhecidas do seeder.

## Publicação no servidor definido

1. Instalar PHP CLI/FPM 8.4, extensões exigidas pelo Composer, Nginx 1.26+,
   MySQL client, `tar`, Composer e Node compatível com Quasar.
2. Colocar o projeto em `/var/www/siges`. Código deve pertencer ao usuário de
   deploy/root, sem escrita por `www-data`; permitir escrita somente em
   `storage` e `bootstrap/cache`. Não usar permissões 777.
3. Criar os usuários MySQL pelo modelo entregue. Separar `siges_app` (CRUD) de
   `siges_deploy` (migrations); validar separadamente os privilégios do backup.
   Não utilizar `root`, `dev` ou o usuário de deploy no serviço web.
4. Preencher `.env` com base em `deploy/production.env.example`, preservando
   a APP_KEY do conjunto de dados importado. Proteger o arquivo e backups.
   Substituir senhas iniciais de usuários por credenciais individuais antes da
   abertura pública; o diagnóstico detecta as senhas conhecidas do seeder.
5. Configurar DNS e obter certificado TLS. Substituir `siges.example.org` e
   caminhos no modelo Nginx; instalar o pool FPM e conferir o socket.
6. Executar `composer install --no-dev --optimize-autoloader` e
   `composer check-platform-reqs --no-dev`. Executar `npm ci` no frontend e
   `npm run build`; publicar `dist/spa`. Dependências de build não precisam
   permanecer disponíveis ao servidor web após a compilação.
7. Restaurar o backup final do MySQL e os anexos após interromper as escritas
   na origem. Conferir hashes, contagens e vínculos. Não rodar `migrate:fresh`,
   `db:seed` ou `key:generate` sobre os dados migrados.
8. Conferir `php artisan migrate:status`, executar apenas migrations pendentes
   com `php artisan migrate --force`, e executar `php artisan config:cache`
   e `php artisan view:cache`. Validar Nginx com `nginx -t` e o pool com o
   comando de teste da versão PHP-FPM instalada antes de recarregar serviços.
9. Instalar os novos serviços systemd em `/etc/systemd/system`, executar
   `systemctl daemon-reload` e habilitar `siges-queue.service` e
   `siges-scheduler.timer` e `siges-monitor.timer`. Não habilitar simultaneamente
   os antigos workers `siges-notifications` de Supervisor/systemd nem um cron
   duplicado.
10. Configurar SMTP e integrações no servidor. Validar entregas apenas para
    destinatários autorizados; nenhum envio externo foi feito nesta preparação.
11. Confirmar o heartbeat com `php artisan schedule:run`, executar
    `php artisan siges:monitor --json --no-alert` e revisar os limites. Depois,
    executar `php artisan siges:production-check`, validar login, permissões,
    downloads e `/up` pelo HTTPS real e somente então liberar usuários.

Mudanças de código/configuração exigem reinício gracioso dos workers.
O servidor de desenvolvimento (`artisan serve` e `quasar dev`) não é o serviço
definitivo. O diagnóstico não substitui o teste de DNS, certificado ou serviços.

### Regressão de concorrência MySQL

Execute em desenvolvimento/homologação com permissão temporária para criar e
remover schemas, nunca com as credenciais limitadas do processo web:

```bash
php scripts/test-mysql-concurrency.php
```

O executor aceita como alvo destrutivo apenas o schema aleatório que ele próprio
cria com prefixo `siges_fix013_`. Ele não migra nem altera o banco configurado da
aplicação e remove o schema descartável em `finally`.

### Sessões e tokens Sanctum

Revise antes da publicação:

```dotenv
SANCTUM_TOKEN_EXPIRATION_MINUTES=480
SANCTUM_TOKEN_IDLE_TIMEOUT_MINUTES=120
SANCTUM_MAX_TOKENS_PER_USER=5
SANCTUM_PRUNE_EXPIRED_HOURS=24
```

O parâmetro `session_timeout_minutes` administrado no sistema prevalece sobre o
fallback de inatividade do ambiente. Mantenha o scheduler ativo para executar
`siges:prune-tokens` diariamente. Reduções de timeout afetam tokens existentes na
requisição seguinte; alterações de senha e bloqueio de usuário revogam suas
sessões. O Bearer token fica apenas em `sessionStorage`, portanto fechar a sessão
do navegador exige novo login. A migração futura para cookie `HttpOnly` depende
da homologação E2E descrita em `docs/auditoria/10-autenticacao-sessoes.md`.

### Verify Token do webhook WhatsApp

Defina `WHATSAPP_BUSINESS_VERIFY_TOKEN` com um valor exclusivo antes do primeiro
seeding e antes de habilitar a integração. Gere um token sem reutilizar senhas ou
outros segredos:

```bash
openssl rand -hex 32
```

O valor precisa ter pelo menos 32 caracteres. O seeder recusa valores fracos ou
padrão e não fornece fallback. Em instalações existentes, salve o novo token em
**Configurações > WhatsApp**, atualize o mesmo valor na configuração do webhook
da Meta e só então habilite a integração. `php artisan siges:production-check`
falha enquanto o token estiver ausente, fraco ou igual ao padrão legado. Não
confunda o Verify Token com `WHATSAPP_BUSINESS_APP_SECRET`, usado para validar a
assinatura dos eventos recebidos.

### Criptografia dos segredos de configuracao

Depois de aplicar a migration que adiciona `encrypted_value`, faça um backup
verificado antes de converter valores legados. A simulacao nao altera dados:

```bash
php artisan siges:encrypt-secrets
php artisan siges:encrypt-secrets --apply --backup=/caminho/backup-verificado.sql
```

O comando nunca imprime os valores, exige um arquivo de backup existente e
verifica o round-trip de cada segredo dentro de transacao. Preserve a `APP_KEY`
junto ao plano de recuperacao: sem ela, os valores e backups permanecem
ilegíveis. Para rotacionar a chave, mantenha temporariamente a chave anterior em
`APP_PREVIOUS_KEYS`, configure a nova `APP_KEY`, limpe o cache de configuracao e
execute `php artisan siges:encrypt-secrets --apply --rotate
--backup=/caminho/novo-backup-verificado.sql`. Remova `APP_PREVIOUS_KEYS` somente
depois da verificacao funcional e de um novo backup. Nunca execute `key:generate`
sobre uma base existente.

## Monitoramento operacional

O scheduler executa `siges:monitor-heartbeat` a cada minuto. O monitor consulta
o `/up`, banco, filas, idade/falha de jobs, heartbeat, erros recentes, disco,
memória e carga. A saída JSON nunca inclui payloads, exceções ou segredos:

```bash
php artisan siges:monitor --json --no-alert
sudo systemctl enable --now siges-monitor.timer
systemctl list-timers siges-monitor.timer
journalctl -u siges-monitor --since today
```

Copie as duas unidades de `deploy/systemd` antes de habilitar o timer. O código
de saída é `1` quando algum controle falha. O journal recebe a saída em toda
execução; `MONITOR_ALERT_EMAIL` habilita e-mail síncrono apenas depois de SMTP e
destinatário autorizados. O cooldown padrão é 30 minutos, com uma notificação
de recuperação na transição para saudável.

Calibre backlog, idade de jobs, erros, disco, memória e carga com o volume de
homologação. Mantenha `MONITOR_CACHE_STORE=file` para não perder heartbeat e
contadores durante indisponibilidade do banco/cache principal. Em mais de um nó,
defina qual nó executa o scheduler/monitor ou substitua o estado local por uma
estratégia compartilhada.

Esse monitor roda na própria VM. Configure adicionalmente uma sonda externa
HTTPS para `/up`, capaz de detectar queda do host, DNS, certificado e rota. Um
APM/agregador continua recomendado para histórico e investigação detalhada.

## Backups automáticos e recuperação

Criar `/var/backups/siges` com modo 0700 e proprietário `www-data` antes de
habilitar o timer. O wrapper usa exclusivamente os serviços novos deste pacote.
Se houver outro worker, cron, integração com escrita direta ou outro nó da
aplicação, adaptar a interrupção de todos eles antes de habilitar a rotina.

O backup diário coloca a aplicação em manutenção, para scheduler/workers,
aguarda requisições em andamento e copia banco, anexos e configuração. Reabre
a aplicação e retoma somente os serviços anteriormente ativos, inclusive em
caso de erro tratado. Uma manutenção já existente faz a rotina recusar execução.
`Persistent=false` evita uma parada inesperada para compensar um horário perdido;
monitorar execução diária com `systemctl list-timers` e `journalctl -u siges-backup`.
Interrupções abruptas do host exigem conferir manutenção e serviços ao reiniciar.

Somente diretórios com `COMPLETE` representam execução bem-sucedida. O arquivo
`manifest.json` contém hashes e contagens; `env` contém segredos. Programar
cópia criptografada para armazenamento fora do servidor e definir retenção
(por exemplo, 7 diários e 4 semanais) com o responsável pela infraestrutura.
Não foi configurada exclusão automática nem cópia externa sem destino definido.

Para ensaiar restauração, numa janela com todos os escritores interrompidos:

```bash
php artisan down --retry=60
php scripts/backup-mysql.php --quiesced --verify
php artisan up
```

Conferir o resultado do backup e sempre reabrir a aplicação após falha tratada.
`--verify` requer permissão para criar banco: gera `siges_restore_*`, restaura
SQL e arquivos em destinos separados e compara conteúdos. Não sobrescreve o
banco ativo; deixa a cópia disponível para inspeção. A implementação atual
calcula hashes em memória e é adequada ao volume local; reavaliar para bancos
grandes. A rotina cobre as tabelas atuais, sem stored routines/events externos.

Para ensaios descartáveis, `--isolated-test` exige `APP_ENV=testing`, um banco
com prefixo `siges_fix008_`, `--verify` e `--cleanup-restore`. Esse modo não
copia `.env`, credenciais ou anexos locais, valida contagens/hashes, foreign
keys, migrations e `CHECK TABLE`, e remove o banco restaurado ao final. O banco
fonte de teste também deve ser removido pelo operador depois do ensaio.

No desastre real, restaurar para um banco vazio usando `mysql`, conferir hashes
do manifesto, restaurar `storage/app` e APP_KEY correspondente, testar o sistema
isoladamente e depois apontar a aplicação ao banco recuperado. Novas gravações
posteriores ao backup exigem recuperação adicional; backup diário não implica
perda máxima zero. Nunca retornar ao SQLite antigo sem reconciliar alterações.

## Auditoria de telefones legados

Antes de considerar qualquer constraint de formato para telefones, execute:

```bash
php artisan siges:audit-phones --fail-on-invalid
```

O comando não exibe números nem altera dados. Corrija os registros apontados por
meio do fluxo administrativo e repita a auditoria até obter retorno aprovado.

Para placas, execute também:

```bash
php artisan siges:audit-plates --fail-on-issues
```

O comando informa apenas quantidades de placas inválidas, não normalizadas ou
duplicadas pela forma canônica. Nenhuma placa é exibida ou alterada.

Para CNH e RENAVAM, execute:

```bash
php artisan siges:audit-transport-identifiers --fail-on-issues
```

O comando valida o checksum dos RENAVAM e contabiliza, sem exibir valores, as
CNHs pendentes de classificação institucional. Não altere nem migre CNHs até que
seja definido se o campo representa registro nacional, número do espelho ou
formulário RENACH.

## Evidências locais em 10/09/2026

- 84 testes em MySQL isolado, 468 assertions, aprovados.
- Login e nove telas navegadas em Chromium; sem erros JS/HTTP no primeiro ensaio.
- Build de produção: nove telas sem erros JS/HTTP, 18 prévias de relatórios,
  downloads CSV/Excel/PDF e um anexo de chamado validados.
- Build SPA de produção gerado, sem endereço local da API embutido.
- Template Nginx da FIX-031 aprovado por `nginx -t` na imagem oficial 1.30.8;
  cinco testes permanentes validam TLS, headers, CSP, herança e uploads.
- FIX-032 aprovada em MySQL 8.4.11 descartável: 27 migrations, segredo
  criptografado, usuário somente CRUD e 33/33 controles de produção em `OK`.
- Unidades systemd validadas por `systemd-analyze verify`.
- FIX-033: 10 checks operacionais e unidades do monitor validados; 5 testes/37
  asserções dirigidos e nenhuma notificação externa enviada.
- Backup real e restauração das 59 tabelas e arquivos comparados:
  `backups/mysql-20260910T133714Z-91d26e/restore-validation.json`.
- Evidências do navegador em `backups/browser-validation` e
  `backups/browser-production-validation`, ignoradas pelo Git por conterem
  capturas e relatórios com dados reais.
- Nginx/PHP-FPM/HTTPS ainda não foram instalados ou testados no servidor final.

Fontes: [Laravel Queues](https://laravel.com/framework/docs/12.x/queues),
[Laravel Scheduling](https://laravel.com/framework/docs/12.x/scheduling),
[Laravel Error Handling](https://laravel.com/framework/docs/12.x/errors),
[MySQL mysqldump](https://dev.mysql.com/doc/refman/8.4/en/mysqldump.html),
[Nginx SSL](https://nginx.org/en/docs/http/ngx_http_ssl_module.html),
[Nginx headers](https://nginx.org/en/docs/http/ngx_http_headers_module.html) e
[Nginx request body](https://nginx.org/en/docs/http/ngx_http_core_module.html#client_max_body_size).
