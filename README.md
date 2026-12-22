# OpenGraph

Plataforma open source de **dashboards NOC** alimentada exclusivamente pela **API JSON-RPC do Zabbix**: uma alternativa enxuta ao Grafana, inspirada no plugin *HTML Graphics*. Cada painel aceita HTML5, CSS3 e JavaScript livres, com um SDK (`og`) injetado e dados entregues por um proxy seguro no backend.

- **Stack:** Debian 13 · Apache2 (event + PHP-FPM) · **PHP 8.4** · PostgreSQL 17 (JSONB) · ES modules sem build step
- **Frontend 100% local (funciona em rede isolada):** Apache ECharts 6, GridStack.js 14 e CodeMirror 6 vendorizados em `public/assets/vendor/`

### Por que PHP 8.4 (e não FastAPI)?

O alvo é Apache2 em Debian 13. Com PHP-FPM o deploy é só o Apache servindo `public/`. Não é preciso um serviço systemd extra, nem reverse proxy, nem virtualenv. O Debian 13 já traz PHP 8.4 com `sodium` e Argon2id nos repositórios oficiais, e o `phpseclib3` (SSH/SFTP em PHP puro) vai junto em `vendor/`. Assim a instalação offline é só `install.sh`.

---

## 1. Árvore de diretórios (`/var/www/opengraph`)

```
/var/www/opengraph
├── install.sh                    # instalador Debian 13 (Apache, PHP-FPM, vhost, permissões, token do /setup)
├── deploy/apache/opengraph.conf  # vhost 80→443, headers de segurança, bloqueio de .env/src/migrations…
├── migrations/
│   └── schema.sql                # schema completo PostgreSQL (aplicado pelo /setup ou bin/migrate.php)
├── config/                       # (www-data, 0750) .env gerado pelo /setup (0640) + setup.token
├── storage/{sessions,logs}/      # (www-data, 0750) sessões PHP
├── bin/
│   ├── migrate.php               # aplica migrations pendentes (CLI)
│   ├── auto-setup.php            # configuração automática do install.sh (cria o primeiro acesso "admin")
│   ├── create-admin.php          # cria/recupera Super Admin (CLI de emergência)
│   ├── reset-2fa.php             # remove o 2FA de uma conta (CLI de emergência)
│   ├── host-status.php           # (root, timer) atualizações do Debian, fail2ban, firewall → painel
│   ├── fail2ban-agent.php        # (root, path+timer) aplica ban/desban/whitelist pedidos em Administração → Fail2Ban
│   ├── tls-agent.php             # (root, path) aplica/remove o certificado HTTPS de Administração → Certificado/HTTPS
│   ├── tls-export.php            # (www-data) entrega ao install.sh o certificado salvo no banco (reinstalação)
│   ├── backup.php                # (root, timer) pg_dump diário + cópia do .env
│   └── app-backup.php            # backups da aplicação (Admin → Backup): agenda, verificar, restaurar
├── public/                       # ÚNICO diretório exposto pelo Apache (DocumentRoot)
│   ├── index.php                 # front controller + rotas + CSP
│   └── assets/
│       ├── css/app.css           # tema Dark NOC
│       ├── js/lib/               # api.js (fetch+CSRF), ui.js, shell.js
│       ├── js/pages/             # setup, auth, admin, dashboards, dashboard
│       ├── js/dashboard/         # widget-editor.js, widget-host.js, templates.js (5 templates)
│       ├── js/sandbox/og-runtime.js   # SDK `og` executado dentro do iframe sandbox
│       └── vendor/               # echarts, gridstack, codemirror (sem CDN)
├── src/                          # backend (PSR-4 OpenGraph\)
│   ├── Core/                     # Env, Database (PDO), Router, Http, Session/CSRF, Audit
│   ├── Security/                 # Crypto (AES-256-GCM + HKDF), RateLimiter
│   ├── Auth/                     # Auth (sessão, RBAC, Argon2id), TwoFactor (TOTP), Ldap (Active Directory)
│   ├── Setup/                    # SetupService, Migrator, PostgresProvisioner (SSH+sudo), ScramSha256
│   ├── Mail/                     # SmtpClient (log de handshake), Mailer
│   ├── Zabbix/                   # ZabbixClient (JSON-RPC), ZabbixService (proxy+cache+resolver)
│   └── Controllers/              # Setup, Auth, Admin, Dashboard, Zabbix
├── templates/                    # views PHP + sandbox.html
├── vendor/                       # phpseclib3 (commitado para instalação offline)
└── tools/
    ├── frontend-build/           # package.json + build.mjs que gera public/assets/vendor
    └── dev/                      # router do `php -S` e mock do Zabbix para desenvolvimento
```

## 2. Instalação (Debian 13)

### Deploy com um comando (curl)

```bash
curl -fsSL https://raw.githubusercontent.com/efbecker/opengraph/main/install.sh \
  | sudo bash -s -- --domain noc.exemplo.com
```

O script baixa o código do GitHub por HTTPS (`codeload.github.com`, sem precisar de `git`), instala e configura tudo.

**Primeiro acesso criado no deploy (padrão).** Num servidor novo, o instalador instala o PostgreSQL local, aplica as migrations e cria o primeiro acesso, sem passar pelo assistente:

```
   Acesse:            https://noc.exemplo.com/login
   Primeiro acesso:   usuário admin   senha <20 caracteres aleatórios>
```

A senha também fica em `/root/opengraph-first-access.txt` (0600). No primeiro login o OpenGraph pede a troca da senha. O 2FA **não** é exigido no primeiro acesso: fica opcional e pode ser exigido depois, por usuário ou por perfil. Para usar banco remoto ou provisionar via SSH, rode com `--setup-wizard` e conclua em `/setup`.

Opções úteis, sempre depois de `bash -s --`:

| Opção | Efeito |
|---|---|
| `--domain FQDN` | `ServerName` do vhost (padrão: `hostname -f`) |
| `--admin-email EMAIL` | e-mail do primeiro acesso (padrão `admin@DOMINIO`; o login também aceita só `admin`) |
| `--setup-wizard` | não configura sozinho: usa o assistente web `/setup` (banco remoto, SSH, PostgreSQL existente) |
| `--with-local-db` | com `--setup-wizard`: instala PostgreSQL local e cria banco/usuário (credenciais em `/root/opengraph-db-credentials.txt`) |
| `--ref TAG\|BRANCH` | versão a instalar (padrão `main`; também `OPENGRAPH_REF=...`) |
| `--repo OWNER/NOME` | fork alternativo (padrão `efbecker/opengraph`) |
| `--cert PEM --key PEM` | certificado TLS próprio (padrão: snakeoil) |
| `--app-dir DIR` | destino (padrão `/var/www/opengraph`) |
| `--behind-proxy` | atrás de Cloudflare/proxy (`--http-port N`, `--trusted-proxies`). Com `--cert/--key` (Origin Certificate) vira **Full (strict)** em 443 |
| `--restrict-origin` | Apache só aceita conexões do proxy (Cloudflare); `--allow-cidr "192.168.0.0/24"` libera a rede local |
| `--harden` | atalho para `--auto-updates --fail2ban --backup` |
| `--auto-updates` | `unattended-upgrades` só com atualizações de segurança do Debian, sem reboot automático |
| `--fail2ban` | fail2ban (nftables) para SSH e, sem proxy, para falhas de login do OpenGraph |
| `--backup` | `pg_dump` diário às 02:30 + cópia do `config/.env` em `/var/backups/opengraph` (`--backup-keep 14`, `--backup-dir`); roda também antes de cada atualização |
| `--no-…` | desliga a opção salva (`--no-restrict-origin`, `--no-backup`, `--no-behind-proxy`…) |

As opções ficam salvas em `/etc/opengraph/install.conf`: depois da primeira execução, atualizar é só `curl -fsSL https://raw.githubusercontent.com/efbecker/opengraph/main/install.sh | sudo bash`.

Para **atualizar**, rode o mesmo comando de novo. O código é substituído, mas `config/.env` e as sessões são preservados. O instalador aplica automaticamente as migrations novas quando o OpenGraph já está configurado (manualmente: `/setup` como Super Admin ou `sudo -u www-data php /var/www/opengraph/bin/migrate.php`).

> Prefere revisar antes de executar? `curl -fsSLO https://raw.githubusercontent.com/efbecker/opengraph/main/install.sh && less install.sh && sudo bash install.sh --domain noc.exemplo.com`

### A partir de um clone

```bash
git clone https://github.com/efbecker/opengraph.git /opt/opengraph-src
cd /opt/opengraph-src
sudo ./install.sh --domain noc.exemplo.com            # mesmas opções acima
```

O instalador:
1. Valida Debian 13+, instala `apache2 php-fpm php-pgsql php-curl php-mbstring php-intl php-opcache php-ldap`.
2. Copia o código para `/var/www/opengraph` com **código root:www-data somente leitura**. Apenas `config/` e `storage/` são graváveis pelo `www-data`.
3. Configura PHP-FPM (`expose_php=Off`, `allow_url_fopen=Off`, opcache), `mpm_event` + `proxy_fcgi` e o vhost `opengraph.conf`.
4. Num servidor novo: instala o PostgreSQL local, configura o `.env` e cria o primeiro acesso (`admin`, troca de senha obrigatória no primeiro login).
5. Com `--setup-wizard` (ou se a configuração automática falhar): gera um **token de instalação** (`config/setup.token`), exigido pelo wizard. Assim ninguém na rede consegue concluir o `/setup` antes de você. Depois acesse `https://noc.exemplo.com/setup`.

### Capacidade (muitos usuários e TVs)

O instalador dimensiona o servidor a cada execução:

- **PHP-FPM**: `pool.d/zz-opengraph.conf` define até 60% da RAM em processos de ~64 MB (mínimo 10, máximo 80 por causa do `max_connections = 100` do PostgreSQL). Com 4 GB são cerca de 36 processos. Aumentou a RAM? Rode o instalador de novo.
- **Apache**: até 400 pedidos simultâneos. `enablereuse` fica **desligado** de propósito: ligado, cada conexão ociosa do Apache prende um processo do PHP-FPM e o site para de responder.
- **Dados dos painéis**: usuários e TVs no mesmo dashboard e período dividem um único resultado (`src/Dashboard/DashboardData.php`), renovado por um só pedido a cada *cache* da conexão Zabbix. No máximo 1/3 dos processos espera pelo Zabbix ao mesmo tempo, e um pedido gasta no máximo 45 s com ele. Com o Zabbix lento, o login e as páginas continuam abrindo.

### Login pelo Active Directory

Em **Administração → Active Directory** (Super Admin): controladores de domínio, LDAPS/STARTTLS, Base DN, sufixo UPN, conta de serviço só leitura (opcional, senha cifrada com AES-256-GCM) e grupo obrigatório (opcional, com grupos aninhados). O botão **Testar conexão** valida a conta de serviço, a Base DN e, com um usuário de teste, a busca, o grupo e a senha.

Em **Usuários**, escolha *Autenticação: Active Directory* e informe o login do AD (`sAMAccountName`, ex.: `joao.silva`). O usuário entra com `joao.silva`, `EMPRESA\joao.silva`, `joao.silva@empresa.local` ou o e-mail cadastrado, e a senha do Windows. A senha é conferida no DC a cada login e nunca é guardada. Perfil, clientes e 2FA continuam definidos no OpenGraph; conta desativada, bloqueada ou com senha expirada no AD não entra.

### Wizard `/setup`

Enquanto `config/.env` não existir, **toda rota redireciona para `/setup`**. São 4 passos: requisitos → banco → admin → instalação, com log em tempo real (NDJSON em streaming).

**Modo 0: instalar PostgreSQL neste servidor** (`src/Setup/LocalDbInstaller.php`). Vem marcado quando nada responde em `127.0.0.1:5432`. O PHP (www-data) só cria `/var/lib/opengraph/localdb-request/install.request`; o `opengraph-localdb.path` (instalado pelo `install.sh` enquanto não há `config/.env`) roda como root o script fixo `/usr/local/sbin/opengraph-local-db`, que não lê nada do www-data: `apt-get install postgresql postgresql-contrib`, `systemctl enable --now postgresql`, cria o role `opengraph_app` (sem privilégios extras) e o banco `opengraph` com senha aleatória de 32 caracteres gerada pelo root, e confirma o login em `127.0.0.1` (scram-sha-256). O PostgreSQL fica ouvindo só em localhost. O wizard mostra o log ao vivo (`localdb.log`), lê as credenciais (`localdb-credentials.json`, 0640 root:www-data) e segue com migrations, Super Admin e `.env`. Depois da instalação o script se recusa a rodar e o próximo `install.sh` remove as units.

**Modo 1: banco já existente (local ou remoto).** Testa credenciais, aplica as migrations, cria o Super Admin, gera a `APP_KEY` e grava o `.env` (0640).

**Modo 2: provisionar PostgreSQL remoto via SSH + sudo** (`src/Setup/PostgresProvisioner.php`):

| # | Ação |
|---|------|
| 1 | Conecta via SSH (senha ou chave + passphrase), mostra o fingerprint SHA256 da chave do host (opcionalmente **verifica** contra o valor informado), valida `sudo` e exige Debian 13+ |
| 2 | `DEBIAN_FRONTEND=noninteractive apt-get update && apt-get install -y postgresql postgresql-contrib` (saída do apt transmitida linha a linha) |
| 3 | `systemctl enable --now postgresql` |
| 4 | Cria role (`NOSUPERUSER NOCREATEDB NOCREATEROLE`) e banco `UTF8`, revoga `PUBLIC`, concede só `CONNECT/TEMP/CREATE` no próprio banco |
| 5 | `listen_addresses` no `postgresql.conf` (com backup `.og-bak`) |
| 6 | Regra `hostssl db user CIDR scram-sha-256` no `pg_hba.conf` (idempotente) |
| 7 | Se `ufw` ativo: `ufw allow proto tcp from CIDR to any port 5432`; se `nftables` ativo: regra no `inet filter input` + persistência em `/etc/nftables.conf` |
| 8 | Restart, aguarda `pg_isready`, testa a conexão **a partir do servidor web**, roda as migrations, cria o Super Admin, gera a `APP_KEY` e salva o `.env` 0640 (www-data) |

Decisões de segurança do provisionador:
- A **senha do banco nunca trafega em texto claro**: o role é criado com um **verificador SCRAM-SHA-256 calculado localmente** (`ScramSha256.php`).
- A senha do sudo vai por `printf` (builtin do shell) para `sudo -S`, então não aparece na lista de processos e nunca é logada.
- O SQL é enviado por SFTP para um arquivo temporário 0600 e removido em seguida.

Após a instalação, o `/setup` fica **bloqueado** e só reabre para **Super Admin autenticado** (status das migrations, aplicar pendentes, reconfigurar o banco preservando a `APP_KEY`).

## 3. Segurança

| Tema | Implementação |
|---|---|
| Senhas | Argon2id (64 MiB, t=4), rehash automático, política de 12+ caracteres com 3 classes |
| Brute-force | Tabela `login_attempts`: 5 falhas/conta em 15 min bloqueiam a conta por 15 min; 20 falhas/IP bloqueiam o IP; tempo constante para e-mail inexistente |
| Sessão | Cookie `og_session` `HttpOnly` + `Secure` + `SameSite=Strict`, `use_strict_mode`, regeneração no login, timeout de inatividade, `session_version` (troca de senha, bloqueio ou mudança de perfil derruba todas as sessões) |
| CSRF | Token por sessão em todas as requisições mutáveis (`X-CSRF-Token`) + verificação de `Origin` |
| Recuperação de senha | Token de 32 bytes, guardado como SHA-256, expira em 30 min, uso único, invalida tokens anteriores, resposta genérica (não revela se o e-mail existe), rate limit |
| Segredos | Token/senha do Zabbix e senha SMTP com **AES-256-GCM** (nonce de 96 bits, tag de 128 bits); chave por finalidade derivada da `APP_KEY` via HKDF-SHA256 |
| Proxy Zabbix | O navegador nunca fala com o Zabbix nem vê tokens. Lista branca de métodos somente leitura; o viewer só consulta o que os painéis salvos declaram |
| Código dos painéis | Executa em `<iframe sandbox="allow-scripts">` (origem opaca) com CSP `connect-src 'none'`: o JS do painel não lê cookies, não chama a API e não exfiltra dados. CSS 100% isolado por painel |
| HTTP | CSP estrita (`script-src 'self'`), HSTS, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, `X-Frame-Options`, TLS 1.2+ |
| Apache | Só `public/` é servido; `.env`, `migrations/`, `src/`, `vendor/`, `config/`, dotfiles e `*.sql/*.sh/*.md` dão 403/404 |
| Auditoria | `audit_logs` (login, falhas, CRUD, testes SMTP/Zabbix, import/export) |
| 2FA | TOTP (RFC 6238, qualquer app autenticador) + 10 códigos de recuperação de uso único. Segredo cifrado com AES-256-GCM, cada código aceito uma vez. Opcional por padrão (nunca exigido no primeiro acesso). O administrador exige por usuário (Usuários → Editar → "Exigir verificação em duas etapas"; Client Admin pode exigir dos usuários dos seus clientes) ou para um perfil inteiro (Segurança e Atualizações); admin pode "Resetar 2FA" de outro usuário; emergência: `sudo -u www-data php bin/reset-2fa.php EMAIL` |
| PHP-FPM | `disable_functions` (exec, system, proc_open…), `open_basedir`, `allow_url_fopen/include=Off`, `expose_php=Off` |
| Apache | `ServerTokens Prod`, sem `mod_status`, `mod_reqtimeout`, só os métodos GET/HEAD/POST/PUT/DELETE/OPTIONS |
| Logs para fail2ban | falhas de login vão ao journald (`SYSLOG_IDENTIFIER=opengraph`): `OpenGraph login failure ip=… user=… reason=…` |

### Painel "Segurança e Atualizações"

Em **Administração → Segurança e Atualizações** (Super Admin): versão instalada × GitHub (lista dos commits novos e o comando de atualização), migrations pendentes, versões de PHP/Apache/PostgreSQL/OpenSSL/bibliotecas, pacotes do Debian com atualização (destacando as de segurança), reboot pendente, fail2ban, firewall, portas abertas, SSH, backup e um checklist de riscos (Cloudflare Flexible, acesso direto à origem, `APP_DEBUG`, permissões do `.env`, administradores sem 2FA, falhas de login…).

O servidor web não roda `apt` nem lê o estado do sistema: os dados do host vêm de `/var/lib/opengraph/*.json`, gravados como root pelos timers `opengraph-host-status` (a cada 6 h) e `opengraph-backup` (diário).

### Fail2Ban (Administração → Fail2Ban)

Disponível quando o servidor foi instalado com `--fail2ban` (ou `--harden`). A aba mostra o status do serviço e dos jails, os IPs bloqueados (jail, data do ban, expiração, tentativas) com botão **Desbanir**, o bloqueio manual de IP com motivo e duração (10 min a 30 dias, ou permanente) e a whitelist (`ignoreip`), com o botão para adicionar o seu próprio IP.

O PHP não executa comandos: cada ação vira um arquivo em `/var/lib/opengraph/fail2ban-request/`, e o agente root `bin/fail2ban-agent.php` (disparado por `opengraph-fail2ban.path`) valida de novo o IP, o jail e a duração antes de chamar o `fail2ban-client`. O mesmo agente roda a cada minuto (`opengraph-fail2ban.timer`) para atualizar o painel e liberar bloqueios manuais vencidos. Bloqueios manuais vão para o jail `opengraph-manual` (todas as portas); a whitelist fica em `/etc/fail2ban/jail.d/opengraph-ignoreip.local`. Atrás da Cloudflare o servidor só enxerga os IPs do proxy no HTTP/HTTPS, então o bloqueio local protege SSH e demais portas; para o site, use as regras da Cloudflare.

### Certificado/HTTPS (Administração → Certificado/HTTPS)

Envie o **domínio**, o **certificado** (PEM/CRT/DER, pode ser o fullchain), a **chave privada sem senha** e, se o certificado não trouxer os intermediários, a **cadeia intermediária**. O OpenGraph confere que a chave é do certificado, que o certificado está no prazo e que cobre o domínio (inclusive curinga `*.empresa.com`). Depois ativa HTTPS na porta 443 com esse certificado e faz o HTTP (porta 80) redirecionar para `https://<domínio>`. A aba mostra o emissor, os nomes cobertos, a validade com os dias restantes, a cadeia e a impressão digital SHA-256, além dos botões **Aplicar novamente** e **Remover certificado**. Quando faltam menos de 30 dias para vencer, o menu mostra um contador.

O certificado e a chave (criptografada com a `APP_KEY`) ficam na tabela `tls_certificates`. Numa reinstalação que use o mesmo banco e o mesmo `.env`, o `install.sh` devolve o certificado ao Apache sozinho (`bin/tls-export.php | bin/tls-agent.php --restore`). Se o servidor for reinstalado pelo assistente `/setup`, a aba avisa que o certificado não está aplicado: basta clicar em **Aplicar novamente**.

Como nas outras abas, o PHP não executa comandos. O pedido vira um arquivo em `/var/lib/opengraph/tls-request/` e o agente root `bin/tls-agent.php` (disparado por `opengraph-tls.path`) valida tudo de novo, grava `/etc/opengraph/tls/fullchain.pem` e `privkey.pem` (0600) e monta o virtual host a partir de `/etc/opengraph/apache/https.conf`. Antes do reload roda `apache2ctl configtest`, e se o Apache recusar, a configuração anterior volta. **Remover** devolve o virtual host da instalação (`/etc/opengraph/apache/base.conf`): o certificado do `--cert/--key` ou o autoassinado. Não existe a opção de voltar para HTTP puro, porque o cookie de sessão do OpenGraph exige HTTPS.

### Backup (Administração → Backup)

- **Backup da aplicação** (Super Admin): todas as tabelas exportadas num snapshot consistente para `storage/backups/*.ogbak` (gzip, AES-256-GCM opcional com senha via Argon2id). Agenda por hora/dia/semana, retenção pelo número de backups, "Rodar backup agora", baixar, excluir e restaurar (do histórico ou de um arquivo enviado). O timer `opengraph-app-backup` (www-data) confere a agenda a cada 5 min.
- **Verificação automática** de cada backup: SHA-256 do arquivo, contagem e hash de cada tabela, e uma **restauração de teste** num schema temporário do PostgreSQL (dentro de uma transação desfeita no final), relendo todos os registros e comparando com o backup. O status "verificado" só aparece se tudo for idêntico.
- **Restauração**: antes é feito um backup de segurança dos dados atuais; a troca acontece numa única transação (se algo falhar, nada muda).
- **Linha de comando**: `sudo -u www-data php bin/app-backup.php create|list|verify ID|restore ARQUIVO.ogbak [--password SENHA]` (sem limite de upload).
- O `pg_dump` diário do servidor (`--backup`) continua existindo, agora também verificado com `pg_restore --list`, e aparece no mesmo painel.

### O que fazer fora do OpenGraph

1. **Cloudflare SSL "Full (strict)"** em vez de "Flexible": SSL/TLS → Origin Server → *Create Certificate*, salve em `/etc/ssl/opengraph/origin.pem` e `origin.key` (chmod 600), rode o instalador com `--behind-proxy --cert … --key … --restrict-origin`, redirecione a porta **443** no roteador e mude o modo para Full (strict). Ative também *Always Use HTTPS*.
2. **Roteador/NAT:** exponha só a porta do OpenGraph. Nunca o SSH (22) nem o PostgreSQL (5432).
3. **Cloudflare WAF:** regra de *Rate Limiting* para `/api/auth/login` e, se quiser, *Cloudflare Access* na frente de `/admin` e `/setup`.
4. **SSH:** login por chave, `PasswordAuthentication no`, `PermitRootLogin no`.
5. **Backups fora do servidor:** copie `/var/backups/opengraph` (inclui o `.env` com a `APP_KEY`) para outro lugar.
6. **Reboot** quando o painel indicar "Reinicialização pendente" (kernel/bibliotecas).

## 4. RBAC multi-tenant

| Perfil | Pode |
|---|---|
| **Super Admin** | Tudo: clientes, usuários, SMTP, integrações Zabbix de todos os clientes, `/setup` |
| **Client Admin** | Dashboards/painéis e usuários *NOC Viewer* apenas dos seus clientes |
| **NOC Viewer** | Visualizar dashboards dos seus clientes, modo TV/Kiosk, playlist |

## 5. Motor de dashboards

- **Lista de dashboards para centenas de painéis:** busca no topo (nome, descrição, cliente e tags, sem diferenciar acentos; atalho `/`), filtros por cliente e por tag, ordenação por nome, cliente ou última alteração, e alternância entre **grade** (cards compactos) e **lista** (tabela). Cada usuário marca seus **favoritos** (☆) e vê os **abertos recentemente**, fixos no topo enquanto não há busca. As tags ficam em Configurações do dashboard e acompanham a exportação/importação (as tags de dashboards do Grafana também são importadas).
- Grid drag-and-drop/redimensionável (GridStack), seletor de tempo (`15m…30d`), auto-refresh (`5s…5m/off`), estado na URL.
- **1 requisição por ciclo** (`POST /api/dashboards/{id}/data`) para o dashboard inteiro, com **cache em PostgreSQL** (`zabbix_cache`, TTL por conexão) e janelas de tempo alinhadas ao TTL, de modo que várias TVs compartilham as mesmas respostas. Acima de 24 h usa `trend.get`; séries são reduzidas a ≤ 360 pontos.
- **Modo NOC/TV (F11 ou botão ⛶ TV):** esconde menus, tela cheia, cursor oculto. **Playlist TV Wall:** botão “▶ Playlist TV Wall” na lista de dashboards → escolha, ordene (arrastar ou ↑↓) e defina o tempo de cada dashboard; salve com um nome (qualquer usuário, inclusive NOC Viewer, com os dashboards do próprio cliente) e abra na TV pelo link fixo `/tv?playlist={uid}` (inicia sozinho em 10 s). Ad-hoc: `/tv?d=uid1,uid2&interval=60`. No player: ←/→ navega, espaço pausa, Esc sai. Cada cliente cria as suas playlists (uma ou mais), visíveis só para os usuários daquele cliente, nem o Super Admin as vê. Playlists criadas por um Super Admin são pessoais (só ele vê) e só ele pode misturar clientes.
- **Links públicos (Administração → Links públicos):** link sem senha `/share/{token}` para as TVs do NOC e para clientes. Abre um ou mais dashboards (cada um com o seu tempo na tela) ou uma playlist do TV Wall, em tela cheia, só leitura, sem login e sem logout por inatividade; começa sozinho e alterna as telas. Os navegadores só liberam tela cheia depois de um clique ou tecla: o primeiro clique (em qualquer lugar, inclusive nos painéis) ou tecla entra em tela cheia; para a TV já abrir em tela cheia, inicie o navegador com `--kiosk` (ou `--start-fullscreen`) apontando para o link. Cada link pertence a um cliente e só mostra dashboards dele. Opções: validade, IPs/redes permitidos (CIDR), revogar/reativar, regenerar (o endereço antigo para na hora) e excluir; a lista mostra último acesso, IP e número de aberturas, e tudo entra na Auditoria. A TV confere o link a cada minuto: revogado/expirado mostra "Link indisponível" e volta sozinha ao reativar; telas alteradas pelo admin entram sem recarregar a TV na mão. O token tem 192 bits, fica no banco só como SHA-256 (busca) e cifrado com a APP_KEY (para copiar de novo); as definições das métricas e o token do Zabbix nunca vão para o navegador. Super Admin cria links de qualquer cliente; Client Admin só quando o Super Admin liga "Permitir links públicos" no cadastro do cliente (desligado por padrão).
- **Importar/Exportar JSON:** grid, métricas (conexões mapeadas pelo nome) e código.

### Editor "HTML Graphics" (3 abas + preview ao vivo)
1. **Métricas Zabbix:** cascata Conexão → Host Group → Host → Item(ns)/Trigger(s), com **alias** por métrica. Tipos: *Item(ns)*, *Triggers* (problemas por severidade) e *Hosts* (disponibilidade).
2. **Código:** CodeMirror 6 (HTML/CSS/JS), preview em tempo real (Ctrl+Enter).
3. **SDK `og`:** documentação embutida.

```js
og.data.cpu_load        // { value, prev, units, clock, name, host, key, history: [[ms, v], ...] }
og.onUpdate((data) => { /* a cada refresh, sem recarregar o painel */ });
og.echarts              // instância ECharts no #chart / [data-og-chart] / container
og.chart(el)            // instâncias adicionais
og.formatBytes(v)  og.formatBits(v)  og.formatUptime(s)  og.formatValue(v, units)
og.getSeverityColor(p)  og.getSeverityName(p)  og.sparkline(hist, w, h)  og.timeAgo(unix)
```

**Templates de 1 clique** (`public/assets/js/dashboard/templates.js`): KPI Card Glassmorphism com sparkline SVG · Gauge circular animado (CPU/Mem/Disco) · Monitor de tráfego (bps/Mbps/Gbps, ECharts) · Matriz de disponibilidade de hosts · Triggers/incidentes por severidade. Todos mostram dados de demonstração até as métricas serem vinculadas.

### Modelos prontos e importação do Grafana

**+ Novo dashboard** oferece, além do dashboard em branco, três modelos derivados dos painéis *HTML Graphics* usados no Grafana (`resources/dashboard-templates/`, JSON do Grafana que também importa no próprio Grafana):

| Modelo | Consultas Zabbix | Variáveis pedidas |
|---|---|---|
| **NOC — Consumo do Link (NetFlow)** | itens `/NetFlow - Velocidade/`, `/NetFlow - Volume/`, `/NetFlow - Velocidade Contratada/` + gráfico de tráfego | grupo, host(s) |
| **KPI Firewall Fortinet** | `/^Interface /`, `/^VPN IPsec: /`, `/^BGP Peer: /`, `/^VPN SSL: /`, `/^IPS: /` (template "Fortigate Master API") | grupo, host do FortiGate |
| **Central de Alertas** | problemas ativos + histórico de eventos do período | grupo |

#### Gerenciar modelos (Administração → Modelos)

O Super Admin cria, edita (nome, ícone, descrição, conteúdo), duplica, ordena e exclui modelos, incluindo os três acima (que podem ser restaurados). Um modelo pode vir de um **JSON do Grafana** ou do **OpenGraph**, ou de um dashboard já montado: abra-o e use **⧉ Salvar como modelo** (como modelo novo ou nova versão de um existente).

- **Variáveis**: escreva `{nome}` em qualquer lugar do modelo (título, código dos painéis, filtros do Zabbix). O valor é pedido em **+ Novo dashboard**; `{cliente}` é sempre o nome do cliente. **Trocar textos fixos por variáveis** troca, por exemplo, `VDC_POLLUX` por `{host_group}` em todo o modelo, para que um cliente nunca veja nomes de outro.
- **Atualizações**: mudar o conteúdo ou as variáveis cria uma nova versão. Os dashboards criados a partir do modelo **não** mudam sozinhos: Super Admin e Client Admin veem o aviso no dashboard e escolhem **Aplicar atualização** (painéis refeitos com os mesmos valores e conexão; título mantido) ou **Manter como está**.
- Client Admins criam dashboards a partir dos modelos. A tabela já prevê modelos próprios de cada cliente (`tenant_id`) para quando eles puderem criar/editar os seus.

**Importar JSON** aceita também dashboards exportados do **Grafana** (datasource *alexanderzobnin-zabbix-datasource*):

- **gapit-htmlgraphics-panel** roda sem alterações no runtime *HTML Graphics (Grafana)*: HTML/CSS em um shadow root (`htmlNode`), `onRender` a cada refresh, `onInit` uma vez, `data.series[].fields[]` (frames com `labels.item`, `config.displayNameFromDS`, `values`), `data.timeRange`, `codeData`/`customProperties`, `theme`, `getTemplateSrv()`.
- **Time series/Graph**, **Stat/Gauge** e **Text** viram painéis equivalentes (ECharts); outros tipos entram como painel vazio com as métricas mantidas.
- Cada *target* vira uma métrica do tipo **Consulta por filtro (Grafana)**: filtros de grupo/host/item por nome exato ou `/regex/` (flags `i`, `m`, `s`), modos *métricas*, *texto*, *problemas ativos* e *histórico de problemas*. Funções do Grafana (`setAlias`, `groupBy`…) são ignoradas com aviso.
- Variáveis do dashboard (`$host`, `${grupo}`, `[[var]]`) são preenchidas no formulário de importação; *All* vira `/.*/`.
- A grade de 24 colunas do Grafana é convertida para 12 colunas mantendo as alturas (célula de 38 px).

### Isolamento por cliente

Dashboards pertencem a um cliente: *NOC Viewer* e *Client Admin* só listam, abrem e consultam dados dos seus clientes (o backend valida o cliente em toda rota de dashboard, painel e dados, e cada métrica só pode usar conexões Zabbix do mesmo cliente). Quando vários clientes compartilham o mesmo token Zabbix, preencha **Restringir a host groups** na integração (nome exato ou `/regex/`, ex.: `/^VDC_CLIENTE/`): toda chamada feita por aquela conexão (editor, painéis, histórico) fica limitada a esses grupos.

## 6. API REST (resumo)

| Método | Rota | Perfil |
|---|---|---|
| POST | `/api/auth/login` · `/logout` · `/forgot` · `/reset` | público |
| GET/POST/PUT/DELETE | `/api/tenants[/{id}]` | Super Admin (GET: todos) |
| GET/POST/PUT/DELETE | `/api/users[/{id}]`, POST `/api/users/{id}/unlock` | Super/Client Admin |
| GET/PUT, POST | `/api/smtp`, `/api/smtp/test` | Super Admin |
| GET/POST/PUT/DELETE | `/api/zabbix/connections[/{id}]`, POST `/test` | Super Admin (GET: nomes para editores) |
| POST | `/api/zabbix/query` (metadados), `/api/zabbix/preview` | Super/Client Admin |
| GET/POST/PUT/DELETE | `/api/dashboards[/{id}]`, `/export`, `/import` (OpenGraph, Grafana ou `template`), POST `/{id}/data` | conforme tenant |
| GET, POST | `/api/dashboard-templates`, `/api/dashboards/grafana-variables` | Super/Client Admin |
| POST/PUT/DELETE | `/api/dashboards/{id}/widgets`, `/api/widgets/{id}` | Super/Client Admin |
| GET | `/api/audit` | Super/Client Admin |
| GET/PUT, POST/DELETE | `/api/branding`, `/api/branding/{logo\|favicon\|login_banner}` (upload multipart) | Super Admin |
| GET | `/branding/{logo\|favicon\|login_banner}` (imagem gravada no banco) | público |
| GET, POST | `/api/tls` (status; envio multipart `domain`, `certificate`, `private_key`, `chain`), POST `/api/tls/apply`, `/api/tls/remove` | Super Admin |

## 7. Desenvolvimento

```bash
composer install
php -S 127.0.0.1:8081 tools/dev/mock-zabbix.php        # Zabbix falso (token: devtoken)
PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:8080 -t public tools/dev/router.php
# Regerar libs do frontend (ECharts/GridStack/CodeMirror):
cd tools/frontend-build && npm ci && npm run build
```

## Licença

A definir pelo mantenedor (nenhum arquivo LICENSE foi adicionado). As bibliotecas de terceiros mantêm suas licenças (Apache-2.0 / MIT) em `public/assets/vendor/*/LICENSE`.
