<?php
/**
 * Configurações gerais do Sentrix Guard Flow.
 * Ajuste aqui as credenciais do banco conforme o seu ambiente
 * (XAMPP, Laragon, WAMP, MAMP ou servidor de hospedagem).
 *
 * Cada valor também pode ser definido por variável de ambiente
 * (ex.: SENTRIX_DB_PASS), útil em hospedagem/produção.
 */

define('SITE_NAME', 'Sentrix Guard Flow');

// true  = mostra detalhes técnicos de erros na tela (use só no seu computador)
// false = mostra mensagem genérica e grava o detalhe no log do PHP (produção)
define('APP_DEBUG', filter_var(getenv('SENTRIX_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN));

defined('BANCO_GERENCIADO') || define(
    'BANCO_GERENCIADO',
    filter_var(getenv('SENTRIX_BANCO_GERENCIADO') ?: 'false', FILTER_VALIDATE_BOOLEAN)
);


// Banco de dados (MySQL / MariaDB)
// O instalador (instalar.php) grava em config/config.local.php as credenciais
// digitadas por você quando forem diferentes do padrão do XAMPP (root, sem senha).
if (is_file(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}
defined('DB_HOST')    || define('DB_HOST', getenv('SENTRIX_DB_HOST') ?: '127.0.0.1');
defined('DB_PORT')    || define('DB_PORT', getenv('SENTRIX_DB_PORT') ?: '3306');
defined('DB_NAME')    || define('DB_NAME', getenv('SENTRIX_DB_NAME') ?: 'sentrix_guard_flow');
defined('DB_USER')    || define('DB_USER', getenv('SENTRIX_DB_USER') ?: 'root');
defined('DB_PASS')    || define('DB_PASS', getenv('SENTRIX_DB_PASS') !== false ? getenv('SENTRIX_DB_PASS') : '');
define('DB_CHARSET', 'utf8mb4');

// Arquivo criado pelo instalador quando o banco está pronto
define('ARQUIVO_INSTALADO', __DIR__ . '/instalado.lock');

// E-mail (login com link de confirmação)
// SMTP local pode ser configurado em config/email.local.php. No Render Free,
// use a API HTTPS da Brevo e mantenha a chave apenas nas variáveis de ambiente.
// Sem credenciais válidas, o sistema funciona em modo demonstração.
if (is_file(__DIR__ . '/email.local.php')) {
    require __DIR__ . '/email.local.php';
}
defined('MAIL_SMTP_HOST')        || define('MAIL_SMTP_HOST', 'smtp.gmail.com');
defined('MAIL_SMTP_PORTA')       || define('MAIL_SMTP_PORTA', 587);
defined('MAIL_USUARIO')          || define('MAIL_USUARIO', '');      // ex.: seuemail@gmail.com
defined('MAIL_SENHA')            || define('MAIL_SENHA', '');        // senha de app do Google (16 letras)
defined('MAIL_REMETENTE_NOME')   || define('MAIL_REMETENTE_NOME', 'Sentrix Guard Flow');
defined('LOGIN_CONFIRMAR_EMAIL') || define('LOGIN_CONFIRMAR_EMAIL', true); // exige o link do e-mail para entrar
defined('APP_URL')               || define('APP_URL', '');           // endereço do site usado nos links (vazio = automático)

// Provedor de e-mail para produção. No Render Free, use 'brevo' (API HTTPS).
// A chave da API deve ficar nas variáveis de ambiente do Render, nunca no código.
defined('MAIL_PROVIDER')       || define('MAIL_PROVIDER', strtolower(getenv('SENTRIX_MAIL_PROVIDER') ?: 'smtp'));
defined('BREVO_API_KEY')       || define('BREVO_API_KEY', getenv('BREVO_API_KEY') ?: '');
defined('BREVO_SENDER_EMAIL')  || define('BREVO_SENDER_EMAIL', getenv('BREVO_SENDER_EMAIL') ?: MAIL_USUARIO);
defined('BREVO_SENDER_NAME')   || define('BREVO_SENDER_NAME', getenv('BREVO_SENDER_NAME') ?: MAIL_REMETENTE_NOME);
define('LOGIN_LINK_MINUTOS', 15);                                     // validade do link de acesso
define('ARQUIVO_MIGRACAO', __DIR__ . '/banco-v2.lock');

// Sessão: tempo máximo sem atividade antes de pedir login de novo (segundos)
define('SESSAO_TIMEOUT', 30 * 60);

// Login: quantas tentativas erradas por IP são permitidas na janela abaixo
define('LOGIN_MAX_TENTATIVAS', 5);
define('LOGIN_JANELA_MINUTOS', 15);

date_default_timezone_set('America/Sao_Paulo');
