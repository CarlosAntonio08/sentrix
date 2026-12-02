<?php
/**
 * Admin → E-mail: mostra o provedor configurado, envia um e-mail de teste
 * e apresenta o histórico. Em produção, as credenciais da Brevo vêm do Render.
 */
require_once 'includes/auth.php';
require_once 'includes/email.php';
exigir_permissao('gerenciar_usuarios');

const ARQUIVO_EMAIL_LOCAL = __DIR__ . '/config/email.local.php';

function gravar_config_email(array $c): bool
{
    $linhas = ["<?php", "// Gerado em Admin > E-mail em " . date('d/m/Y H:i') . ". Pode editar ou apagar."];
    foreach ($c as $const => $valor) {
        $linhas[] = "define('{$const}', " . var_export($valor, true) . ");";
    }
    $ok = file_put_contents(ARQUIVO_EMAIL_LOCAL, implode("\n", $linhas) . "\n") !== false;
    // Sem isto, o cache do PHP (OPcache) pode continuar usando a versão antiga por alguns segundos
    if ($ok && function_exists('opcache_invalidate')) {
        opcache_invalidate(ARQUIVO_EMAIL_LOCAL, true);
    }
    return $ok;
}

$erros = [];
$form = [
    'usuario'   => email_provedor() === 'brevo' ? BREVO_SENDER_EMAIL : MAIL_USUARIO,
    'remetente' => email_provedor() === 'brevo' ? BREVO_SENDER_NAME : MAIL_REMETENTE_NOME,
    'host'      => MAIL_SMTP_HOST,
    'porta'     => (string) MAIL_SMTP_PORTA,
    'confirmar' => LOGIN_CONFIRMAR_EMAIL,
    'app_url'   => APP_URL,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verificar();
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'salvar') {
        $form = [
            'usuario'   => trim($_POST['usuario'] ?? ''),
            'remetente' => trim($_POST['remetente'] ?? '') ?: 'Sentrix Guard Flow',
            'host'      => trim($_POST['host'] ?? '') ?: 'smtp.gmail.com',
            'porta'     => trim($_POST['porta'] ?? '') ?: '587',
            'confirmar' => !empty($_POST['confirmar']),
            'app_url'   => trim($_POST['app_url'] ?? ''),
        ];
        // A senha de app do Google vem com espaços ("abcd efgh ijkl mnop"); eles são removidos
        $senhaNova = str_replace(' ', '', (string) ($_POST['senha'] ?? ''));
        $senha = $senhaNova !== '' ? $senhaNova : MAIL_SENHA;

        if ($form['usuario'] !== '' && !filter_var($form['usuario'], FILTER_VALIDATE_EMAIL)) $erros[] = 'Informe um e-mail válido.';
        if ($form['usuario'] !== '' && $senha === '') $erros[] = 'Informe a senha de app.';
        if (!ctype_digit($form['porta'])) $erros[] = 'A porta deve ser um número (Gmail: 587).';
        if ($form['app_url'] !== '' && !preg_match('#^https?://#', $form['app_url'])) $erros[] = 'O endereço do site deve começar com http:// ou https://';
        if (mb_strlen($form['remetente']) > 80) $erros[] = 'Nome do remetente muito longo.';

        if (!$erros) {
            $ok = gravar_config_email([
                'MAIL_SMTP_HOST'        => $form['host'],
                'MAIL_SMTP_PORTA'       => (int) $form['porta'],
                'MAIL_USUARIO'          => $form['usuario'],
                'MAIL_SENHA'            => $form['usuario'] !== '' ? $senha : '',
                'MAIL_REMETENTE_NOME'   => $form['remetente'],
                'LOGIN_CONFIRMAR_EMAIL' => $form['confirmar'],
                'APP_URL'               => $form['app_url'],
            ]);
            if ($ok) {
                registrar_log($pdo, $usuarioLogado['id'], 'email_configurado',
                    $form['usuario'] !== '' ? 'Envio de e-mail configurado (' . mascarar_email($form['usuario']) . ')' : 'Envio de e-mail em modo demonstração');
                flash('ok', 'Configurações salvas. Use "Enviar e-mail de teste" para conferir.');
            } else {
                flash('erro', 'Não foi possível gravar o arquivo config/email.local.php. Verifique as permissões da pasta.');
            }
            redirecionar('configuracoes-email.php');
        }
    }

    if ($acao === 'testar') {
        $html = modelo_email(
            'Teste de envio',
            'Se você está lendo isto, o Sentrix já consegue enviar e-mails. Os links de acesso vão chegar normalmente. ✓'
        );
        $r = enviar_email($pdo, $usuarioLogado['id'], $usuarioLogado['email'], 'Teste de envio — Sentrix', $html,
            'Se você está lendo isto, o Sentrix já consegue enviar e-mails.');
        if ($r['status'] === 'enviado') {
            flash('ok', 'E-mail de teste enviado para ' . $usuarioLogado['email'] . '. Confira a caixa de entrada (e o Spam).');
        } elseif ($r['status'] === 'demonstracao') {
            flash('info', email_provedor() === 'brevo'
                ? 'Modo demonstração: configure BREVO_API_KEY, BREVO_SENDER_EMAIL e SENTRIX_MAIL_PROVIDER no ambiente do Render.'
                : 'Modo demonstração: o e-mail foi gerado, mas não saiu. Configure o provedor de e-mail para enviar de verdade.');
        } else {
            flash('erro', explicar_erro_email($r['erro']));
        }
        redirecionar('configuracoes-email.php');
    }
}

$historico = $pdo->query(
    'SELECT destinatario, assunto, status, erro, criado_em FROM emails_enviados ORDER BY id DESC LIMIT 20'
)->fetchAll();

$titulo = 'E-mail — Sentrix Guard Flow';
require_once 'includes/header.php';
?>

<main>
  <section class="page-hero page-hero-compact">
    <div class="page-hero-orb"></div>
    <div class="page-hero-inner">
      <span class="section-label">// ADMINISTRAÇÃO</span>
      <h1 class="page-hero-title">ENVIO DE <span class="accent">E-MAIL</span></h1>
      <p class="page-hero-desc">Serviço utilizado para enviar os links de acesso e mensagens de confirmação.</p>
    </div>
  </section>

  <section class="page-section">
    <div class="page-section-inner">
      <?php require 'includes/abas-admin.php'; ?>
      <?= flash_exibir() ?>

      <?php if (email_configurado()): ?>
        <div class="status-card status-card-ok">
          <span class="device-dot device-dot-online"></span>
          <?php if (email_provedor() === 'brevo'): ?>
            <div><strong>Envio ativo pela API HTTPS</strong><p>Os e-mails são enviados pela Brevo usando <?= e(BREVO_SENDER_EMAIL) ?>. A conexão utiliza HTTPS, compatível com o Render Free.</p></div>
          <?php else: ?>
            <div><strong>Envio ativo por SMTP</strong><p>Os e-mails saem por <?= e(MAIL_USUARIO) ?> (<?= e(MAIL_SMTP_HOST) ?>:<?= (int) MAIL_SMTP_PORTA ?>).</p></div>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="status-card status-card-demo">
          <span class="device-dot device-dot-manutencao"></span>
          <?php if (email_provedor() === 'brevo'): ?>
            <div><strong>Configuração da Brevo pendente</strong><p>Os e-mails ainda ficam em modo demonstração. Configure a chave da API e o remetente nas variáveis de ambiente do serviço no Render.</p></div>
          <?php else: ?>
            <div><strong>Modo demonstração</strong><p>Os e-mails são gerados, mas não saem: aparecem na caixa de saída durante o login. Configure um provedor de e-mail para enviar de verdade.</p></div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if (!LOGIN_CONFIRMAR_EMAIL): ?>
        <p class="msg msg-info">ℹ A confirmação por e-mail no login está <strong>desligada</strong>: o acesso é liberado só com a senha.</p>
      <?php endif; ?>

      <?php if (email_provedor() === 'brevo'): ?>
        <div class="panel-grid">
          <div class="panel-block">
            <h2 class="block-title">Integração Brevo — API HTTPS</h2>
            <p class="form-hint">O Render Free bloqueia conexões SMTP de saída nas portas 25, 465 e 587. O Sentrix agora pode enviar e-mails pela API HTTPS da Brevo, na porta 443, sem alterar o restante do sistema.</p>
            <p><strong>Variáveis que precisam estar configuradas no Render:</strong></p>
            <ul class="passos-gmail">
              <li><code>SENTRIX_MAIL_PROVIDER</code> = <code>brevo</code></li>
              <li><code>BREVO_API_KEY</code> = sua chave privada da API Brevo</li>
              <li><code>BREVO_SENDER_EMAIL</code> = remetente cadastrado e verificado na Brevo</li>
              <li><code>BREVO_SENDER_NAME</code> = <code>Sentrix Guard Flow</code></li>
            </ul>
            <p class="form-hint">A chave da API é mantida somente no ambiente do servidor. Não a coloque em campos do site, arquivos públicos, JavaScript ou repositórios.</p>
            <form method="POST" action="configuracoes-email.php" class="mt-28">
              <?= csrf_campo() ?>
              <input type="hidden" name="acao" value="testar">
              <button type="submit" class="btn-outline btn-block">Enviar e-mail de teste para <?= e($usuarioLogado['email']) ?></button>
            </form>
          </div>

          <div class="panel-block">
            <h2 class="block-title">Como ativar o envio</h2>
            <ol class="passos-gmail">
              <li>Crie uma conta na <a href="https://www.brevo.com/" target="_blank" rel="noopener">Brevo</a> e abra as configurações da conta.</li>
              <li>Cadastre um remetente em <strong>Senders / Remetentes</strong>. Se utilizar um endereço Gmail, confirme o código recebido nesse e-mail. A Brevo recomenda domínio próprio autenticado para melhorar a entrega.</li>
              <li>Gere uma chave de API nas configurações da Brevo e copie-a. Não compartilhe essa chave.</li>
              <li>No painel do Render, abra o serviço do Sentrix, entre em <strong>Environment</strong> e adicione as quatro variáveis mostradas ao lado.</li>
              <li>Salve as variáveis e aguarde o novo deploy. Depois volte aqui e clique em <strong>Enviar e-mail de teste</strong>.</li>
            </ol>
            <p class="form-hint">Documentação: <a href="https://developers.brevo.com/docs/send-a-transactional-email" target="_blank" rel="noopener">Enviar e-mail transacional pela API Brevo</a>.</p>
          </div>
        </div>
      <?php else: ?>
        <?php /* Configuração SMTP mantida para instalação local/XAMPP. */ ?>
        <div class="panel-grid">
          <div class="panel-block">
            <h2 class="block-title">Configurar SMTP local</h2>
            <?php if ($erros): ?>
              <div class="msg msg-erro" role="alert"><ul><?php foreach ($erros as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <form method="POST" action="configuracoes-email.php" class="form-stack">
              <?= csrf_campo() ?>
              <input type="hidden" name="acao" value="salvar">

              <label class="form-label" for="usuario">E-mail que vai enviar</label>
              <input class="form-input" id="usuario" name="usuario" type="email" value="<?= e($form['usuario']) ?>" placeholder="sentrix.tcc@gmail.com" autocomplete="off">

              <label class="form-label" for="senha">Senha de app (16 letras)</label>
              <input class="form-input" id="senha" name="senha" type="password" autocomplete="new-password"
                     placeholder="<?= MAIL_SENHA !== '' ? '•••••••••••••••• (salva — deixe em branco para manter)' : 'abcd efgh ijkl mnop' ?>">

              <label class="form-label" for="remetente">Nome do remetente</label>
              <input class="form-input" id="remetente" name="remetente" maxlength="80" value="<?= e($form['remetente']) ?>">

              <details class="instalador-avancado mt-28">
                <summary>Opções avançadas</summary>
                <div class="form-row">
                  <div>
                    <label class="form-label" for="host">Servidor SMTP</label>
                    <input class="form-input" id="host" name="host" value="<?= e($form['host']) ?>">
                  </div>
                  <div>
                    <label class="form-label" for="porta">Porta</label>
                    <input class="form-input" id="porta" name="porta" inputmode="numeric" value="<?= e($form['porta']) ?>">
                  </div>
                </div>
                <label class="form-label" for="app_url">Endereço do site nos links (opcional)</label>
                <input class="form-input" id="app_url" name="app_url" value="<?= e($form['app_url']) ?>" placeholder="https://sentrix.seudominio.com">
                <p class="form-hint">Em branco, o sistema usa o endereço atual (<?= e(url_base()) ?>).</p>
                <label class="form-check">
                  <input type="checkbox" name="confirmar" value="1" <?= $form['confirmar'] ? 'checked' : '' ?>>
                  <span>Exigir o link por e-mail para entrar (recomendado)</span>
                </label>
              </details>

              <button type="submit" class="btn-primary form-submit">Salvar</button>
            </form>
            <form method="POST" action="configuracoes-email.php" class="mt-28">
              <?= csrf_campo() ?>
              <input type="hidden" name="acao" value="testar">
              <button type="submit" class="btn-outline btn-block">Enviar e-mail de teste para <?= e($usuarioLogado['email']) ?></button>
            </form>
          </div>

          <div class="panel-block">
            <h2 class="block-title">Como criar a senha de app do Gmail</h2>
            <ol class="passos-gmail">
              <li>Use uma conta Gmail própria do projeto.</li>
              <li>Ative a verificação em duas etapas na sua Conta Google.</li>
              <li>Gere uma senha de app de 16 letras.</li>
              <li>Copie a senha e cole no campo correspondente.</li>
              <li>Clique em Salvar e depois em Enviar e-mail de teste.</li>
            </ol>
            <p class="form-hint">Esta opção SMTP é indicada para ambientes locais ou hospedagens que permitam conexões SMTP. No Render Free, selecione a integração Brevo por API HTTPS.</p>
          </div>
        </div>
      <?php endif; ?>

      <div class="panel-block mt-28">
        <h2 class="block-title">Últimos e-mails</h2>
        <?php if (!$historico): ?>
          <p class="panel-empty">Nenhum e-mail gerado ainda.</p>
        <?php else: ?>
        <div class="panel-table-wrap">
          <table class="panel-table">
            <thead><tr><th>Quando</th><th>Para</th><th>Assunto</th><th>Status</th></tr></thead>
            <tbody>
              <?php foreach ($historico as $h): ?>
              <tr>
                <td class="td-mono"><?= date('d/m/Y H:i:s', strtotime($h['criado_em'])) ?></td>
                <td class="td-mono"><?= e(mascarar_email($h['destinatario'])) ?></td>
                <td><?= e($h['assunto']) ?></td>
                <td><span class="pill pill-status-<?= e($h['status']) ?>" title="<?= e($h['erro'] ?? '') ?>">
                  <?= ['enviado' => 'Enviado', 'falhou' => 'Falhou', 'demonstracao' => 'Demonstração'][$h['status']] ?? e($h['status']) ?></span></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </section>
</main>

<?php require_once 'includes/footer.php'; ?>
