<?php
use function OpenGraph\Core\e;
$title = 'Assistente de Instalação';
$bodyClass = 'setup-page';
$scripts = ['js/pages/setup.js'];
include __DIR__ . '/partials/head.php';
$allOk = !in_array(false, array_column($requirements, 'ok'), true);
?>
<main class="setup-wrap">
  <header class="setup-header">
    <div class="auth-brand"><img src="/assets/img/logo.svg" alt="" width="34" height="34"> OpenGraph</div>
    <p class="muted"><?= $installed ? 'Manutenção da instalação (Super Admin)' : 'Assistente de instalação' ?></p>
  </header>

  <?php if ($installed): ?>
  <section class="card">
    <h2>Migrations do banco</h2>
    <table class="table">
      <thead><tr><th>Arquivo</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($migrations as $m): ?>
        <tr><td class="mono"><?= e($m['file']) ?></td><td><?= $m['applied'] ? '<span class="pill ok">aplicada</span>' : '<span class="pill warn">pendente</span>' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <div class="row gap">
      <button class="btn primary" id="btn-migrate">Aplicar migrations pendentes</button>
      <button class="btn ghost" id="btn-reconfigure">Reconfigurar conexão com o banco…</button>
      <a class="btn ghost" href="/admin#maintenance">Voltar à administração</a>
    </div>
    <pre class="console" id="migrate-log" hidden></pre>
  </section>
  <?php endif; ?>

  <div id="wizard" <?= $installed ? 'hidden' : '' ?> data-installed="<?= $installed ? '1' : '0' ?>">
    <ol class="stepper" id="stepper">
      <li class="active" data-step="1">Requisitos</li>
      <li data-step="2">Banco de dados</li>
      <li data-step="3">Administrador</li>
      <li data-step="4">Instalação</li>
    </ol>

    <!-- STEP 1 -->
    <section class="card step" data-step="1">
      <h2>1. Verificação do ambiente</h2>
      <ul class="checklist">
        <?php foreach ($requirements as $r): ?>
          <li class="<?= $r['ok'] ? 'ok' : 'fail' ?>"><span class="ic"><?= $r['ok'] ? '✔' : '✖' ?></span><?= e($r['label']) ?> <small class="muted"><?= e($r['detail']) ?></small></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($tokenRequired): ?>
      <label>Token de instalação
        <input type="password" id="setup_token" autocomplete="off" placeholder="exibido pelo install.sh / config/setup.token" required>
        <small class="hint">Protege o assistente contra uso não autorizado antes da instalação. Veja <code>/var/www/opengraph/config/setup.token</code>.</small>
      </label>
      <?php endif; ?>
      <?php if (!$allOk): ?><div class="alert error">Corrija os itens acima antes de continuar (veja o install.sh).</div><?php endif; ?>
      <div class="actions"><button class="btn primary" data-next <?= $allOk ? '' : 'disabled' ?>>Continuar</button></div>
    </section>

    <!-- STEP 2 -->
    <section class="card step" data-step="2" hidden>
      <h2>2. Banco de dados PostgreSQL</h2>
      <?php $localDefault = $localDbAvailable && !$localDbRunning; ?>
      <div class="mode-switch">
        <?php if (!$installed): ?>
        <label class="mode-card<?= $localDbAvailable ? '' : ' disabled' ?>"><input type="radio" name="mode" value="local" <?= $localDefault ? 'checked' : '' ?> <?= $localDbAvailable ? '' : 'disabled' ?>>
          <b>Instalar PostgreSQL neste servidor</b><span class="muted"><?= $localDbAvailable
            ? ($localDbRunning ? 'Já existe um PostgreSQL em 127.0.0.1:5432: o banco e o usuário do OpenGraph serão criados nele.' : 'Instala e configura o banco aqui mesmo (apt), só com acesso local, com log em tempo real.')
            : 'Indisponível: rode o install.sh atualizado neste servidor para ativar.' ?></span></label>
        <?php endif; ?>
        <label class="mode-card"><input type="radio" name="mode" value="existing" <?= $localDefault ? '' : 'checked' ?>>
          <b>Banco já existente</b><span class="muted">Local (127.0.0.1) ou em outro servidor: valida as credenciais e aplica as migrations.</span></label>
        <label class="mode-card"><input type="radio" name="mode" value="provision">
          <b>Provisionar novo servidor PostgreSQL</b><span class="muted">Debian 13 remoto via SSH + sudo, com log em tempo real.</span></label>
      </div>

      <div id="form-local" <?= $localDefault ? '' : 'hidden' ?>>
        <ul class="checklist">
          <li class="ok"><span class="ic">✔</span>Pacotes <code>postgresql</code> e <code>postgresql-contrib</code> instalados via apt neste servidor</li>
          <li class="ok"><span class="ic">✔</span>Banco <code>opengraph</code> (UTF8) e usuário <code>opengraph_app</code> sem privilégios extras</li>
          <li class="ok"><span class="ic">✔</span>Senha aleatória de 32 caracteres gerada no próprio servidor e gravada no <code>config/.env</code></li>
          <li class="ok"><span class="ic">✔</span>PostgreSQL ouvindo só em localhost: nada é exposto na rede</li>
        </ul>
        <p class="hint">A instalação roda no passo 4, com o log ao vivo. Para o banco em outro servidor, escolha "Provisionar novo servidor PostgreSQL".</p>
      </div>

      <form id="form-existing" class="form grid-2" autocomplete="off" <?= $localDefault ? 'hidden' : '' ?>>
        <label>Host <input name="host" value="127.0.0.1" required></label>
        <label>Porta <input name="port" type="number" value="5432" min="1" max="65535" required></label>
        <label>Banco <input name="name" value="opengraph" pattern="[a-z_][a-z0-9_]*" required></label>
        <label>Usuário <input name="user" value="opengraph_app" pattern="[a-z_][a-z0-9_]*" required></label>
        <label>Senha <input name="password" type="password" autocomplete="new-password"></label>
        <label>SSL
          <select name="sslmode">
            <option value="prefer">prefer</option><option value="require">require</option>
            <option value="verify-full">verify-full</option><option value="disable">disable</option>
          </select>
        </label>
        <div class="span-2 row gap">
          <button type="button" class="btn ghost" id="btn-test-db">Testar conexão</button>
          <span id="test-db-result" class="muted"></span>
        </div>
      </form>

      <form id="form-provision" class="form grid-2" autocomplete="off" hidden>
        <h3 class="span-2">Acesso SSH ao servidor de destino</h3>
        <label>IP / Hostname <input name="host" placeholder="10.10.20.50" required></label>
        <label>Porta SSH <input name="ssh_port" type="number" value="22" min="1" max="65535" required></label>
        <label>Usuário SSH <input name="ssh_user" placeholder="debian" required></label>
        <label>Autenticação
          <select name="auth_method"><option value="password">Senha</option><option value="key">Chave privada SSH</option></select>
        </label>
        <label class="auth-password">Senha SSH <input name="ssh_password" type="password" autocomplete="new-password"></label>
        <label class="auth-key span-2" hidden>Chave privada (OpenSSH/PEM)
          <textarea name="private_key" rows="5" class="mono" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"></textarea></label>
        <label class="auth-key" hidden>Passphrase da chave <input name="key_passphrase" type="password" autocomplete="new-password"></label>
        <label>Senha do sudo <input name="sudo_password" type="password" autocomplete="new-password" placeholder="vazio se NOPASSWD"></label>
        <label class="span-2">Fingerprint esperado da chave do host (opcional)
          <input name="host_fingerprint" class="mono" placeholder="SHA256:… (ssh-keyscan host | ssh-keygen -lf -)">
          <small class="hint">Se informado, a instalação aborta se a chave SSH do servidor não conferir (proteção contra MITM).</small></label>

        <h3 class="span-2">Banco a ser criado</h3>
        <label>Nome do banco <input name="db_name" value="opengraph" pattern="[a-z_][a-z0-9_]*" required></label>
        <label>Usuário do banco <input name="db_user" value="opengraph_app" pattern="[a-z_][a-z0-9_]*" required></label>
        <label class="span-2">Senha do banco
          <div class="input-group">
            <input name="db_password" type="text" class="mono" minlength="16" required autocomplete="off">
            <button type="button" class="btn ghost" id="btn-gen-pw">Gerar senha segura</button>
          </div>
        </label>
        <label>IP/CIDR do servidor OpenGraph <input name="allowed_cidr" value="<?= e($serverIp ? $serverIp . '/32' : '') ?>" placeholder="10.10.20.15/32" required>
          <small class="hint">Único endereço liberado no pg_hba.conf e no firewall.</small></label>
        <label>listen_addresses <input name="listen_addresses" value="*" placeholder="* ou IP da interface interna"></label>
      </form>
      <div class="actions"><button class="btn ghost" data-prev>Voltar</button><button class="btn primary" data-next>Continuar</button></div>
    </section>

    <!-- STEP 3 -->
    <section class="card step" data-step="3" hidden>
      <h2>3. Aplicação e primeiro Super Admin</h2>
      <form id="form-admin" class="form grid-2" autocomplete="off">
        <label class="span-2">URL pública do OpenGraph <input name="app_url" value="<?= e($appUrl) ?>" required>
          <small class="hint">Usada nos links de e-mail. Use HTTPS em produção (cookies Secure).</small></label>
        <label>Fuso horário <input name="timezone" value="America/Sao_Paulo" list="tz-list"></label>
        <span></span>
        <?php if ($installed): ?><p class="span-2 hint">Deixe os campos abaixo vazios para manter os administradores existentes.</p><?php endif; ?>
        <label>Nome <input name="name" value="Administrador" <?= $installed ? '' : 'required' ?>></label>
        <label>E-mail <input name="email" type="email" <?= $installed ? '' : 'required' ?> autocomplete="off"></label>
        <label>Senha <input name="password" type="password" minlength="12" autocomplete="new-password" <?= $installed ? '' : 'required' ?>></label>
        <label>Confirmar senha <input name="password_confirm" type="password" minlength="12" autocomplete="new-password"></label>
        <p class="span-2 hint">Senha com 12+ caracteres e 3 tipos (minúsculas, maiúsculas, números, símbolos). Armazenada com Argon2id.</p>
      </form>
      <datalist id="tz-list"><?php foreach (DateTimeZone::listIdentifiers() as $tz): ?><option value="<?= e($tz) ?>"><?php endforeach; ?></datalist>
      <div class="actions"><button class="btn ghost" data-prev>Voltar</button><button class="btn primary" id="btn-install">Instalar agora</button></div>
    </section>

    <!-- STEP 4 -->
    <section class="card step" data-step="4" hidden>
      <h2>4. Instalação</h2>
      <div class="progress"><div class="bar" id="install-bar"></div></div>
      <pre class="console" id="install-log" aria-live="polite"></pre>
      <div class="actions">
        <button class="btn ghost" data-prev id="btn-back-after-error" hidden>Voltar e corrigir</button>
        <a class="btn primary" href="/login" id="btn-go-login" hidden>Ir para o login</a>
      </div>
    </section>
  </div>
</main>
<?php include __DIR__ . '/partials/foot.php'; ?>
