<?php
/**
 * Envio de e-mails pela API HTTPS da Brevo (produção) ou SMTP (ambiente local)
 * e modelo visual das mensagens.
 *
 * Todo e-mail fica registrado na tabela emails_enviados. Sem credenciais válidas,
 * o sistema usa o modo demonstração e registra a mensagem na caixa de saída.
 */
require_once __DIR__ . '/../lib/PHPMailer/Exception.php';
require_once __DIR__ . '/../lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../lib/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;

function email_provedor(): string
{
    $provedor = strtolower(trim((string) MAIL_PROVIDER));
    return in_array($provedor, ['brevo', 'smtp'], true) ? $provedor : 'smtp';
}

function email_configurado(): bool
{
    if (email_provedor() === 'brevo') {
        return BREVO_API_KEY !== '' && filter_var(BREVO_SENDER_EMAIL, FILTER_VALIDATE_EMAIL) !== false;
    }

    return MAIL_USUARIO !== '' && MAIL_SENHA !== '';
}

/** Envia uma mensagem pela API HTTPS da Brevo (porta 443, compatível com Render Free). */
function enviar_email_brevo(string $para, string $assunto, string $html, string $texto): array
{
    if (!function_exists('json_encode')) {
        return ['ok' => false, 'erro' => 'A extensão JSON do PHP não está disponível.'];
    }

    $payload = [
        'sender' => [
            'name'  => BREVO_SENDER_NAME,
            'email' => BREVO_SENDER_EMAIL,
        ],
        'to' => [['email' => $para]],
        'subject' => $assunto,
        'htmlContent' => $html,
        'textContent' => $texto,
    ];

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return ['ok' => false, 'erro' => 'Não foi possível preparar o conteúdo do e-mail.'];
    }

    $headers = [
        'accept: application/json',
        'content-type: application/json',
        'api-key: ' . BREVO_API_KEY,
    ];
    $url = 'https://api.brevo.com/v3/smtp/email';
    $resposta = false;
    $codigoHttp = 0;
    $erroConexao = '';

    // Usa cURL quando disponível; caso contrário, usa o stream HTTPS nativo do PHP.
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $resposta = curl_exec($ch);
        $codigoHttp = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($resposta === false) {
            $erroConexao = curl_error($ch);
        }
        curl_close($ch);
    } else {
        $contexto = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $json,
                'timeout' => 15,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $resposta = @file_get_contents($url, false, $contexto);
        foreach (($http_response_header ?? []) as $cabecalho) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $cabecalho, $m)) {
                $codigoHttp = (int) $m[1];
            }
        }
        if ($resposta === false) {
            $ultimoErro = error_get_last();
            $erroConexao = $ultimoErro['message'] ?? 'Não foi possível abrir a conexão HTTPS.';
        }
    }

    if ($resposta === false) {
        return ['ok' => false, 'erro' => 'Falha na conexão HTTPS com a Brevo: ' . $erroConexao];
    }

    if ($codigoHttp >= 200 && $codigoHttp < 300) {
        return ['ok' => true, 'erro' => null];
    }

    $dadosErro = json_decode((string) $resposta, true);
    $mensagem = is_array($dadosErro)
        ? ($dadosErro['message'] ?? $dadosErro['code'] ?? 'A API recusou o envio.')
        : 'A API recusou o envio.';
    if (is_array($mensagem)) {
        $mensagem = json_encode($mensagem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'A API recusou o envio.';
    }
    $mensagem = (string) $mensagem;

    return ['ok' => false, 'erro' => 'Brevo HTTP ' . $codigoHttp . ': ' . $mensagem];
}

/**
 * Envia um e-mail e registra no histórico.
 * Retorna ['status' => 'enviado'|'falhou'|'demonstracao', 'erro' => ?string].
 */
function enviar_email(PDO $pdo, ?int $usuarioId, string $para, string $assunto, string $html, string $texto): array
{
    $status = 'demonstracao';
    $erro   = null;

    if (email_configurado()) {
        if (email_provedor() === 'brevo') {
            $resultado = enviar_email_brevo($para, $assunto, $html, $texto);
            if ($resultado['ok']) {
                $status = 'enviado';
            } else {
                $status = 'falhou';
                $erro = mb_substr((string) $resultado['erro'], 0, 255);
                error_log('[Sentrix] Falha ao enviar e-mail pela API Brevo: ' . $erro);
            }
        } else {
            $mail = new PHPMailer(true);
            try {
                $mail->isSMTP();
                $mail->Host     = MAIL_SMTP_HOST;
                $mail->Port     = (int) MAIL_SMTP_PORTA;
                $mail->SMTPAuth = true;
                $mail->Username = MAIL_USUARIO;
                $mail->Password = MAIL_SENHA;
                $mail->Timeout  = 12;
                $mail->getSMTPInstance()->Timelimit = 12;
                if ((int) MAIL_SMTP_PORTA === 465) {
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
                } elseif ((int) MAIL_SMTP_PORTA === 587) {
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                } else {
                    $mail->SMTPAutoTLS = false;
                }
                $mail->CharSet = PHPMailer::CHARSET_UTF8;
                $mail->setFrom(MAIL_USUARIO, MAIL_REMETENTE_NOME);
                $mail->addAddress($para);
                $mail->Subject = $assunto;
                $mail->isHTML(true);
                $mail->Body    = $html;
                $mail->AltBody = $texto;
                $mail->send();
                $status = 'enviado';
            } catch (Throwable $e) {
                $status = 'falhou';
                $erro   = mb_substr($mail->ErrorInfo ?: $e->getMessage(), 0, 255);
                error_log('[Sentrix] Falha ao enviar e-mail: ' . $erro);
            }
        }
    }

    $pdo->prepare(
        'INSERT INTO emails_enviados (usuario_id, destinatario, assunto, corpo_html, status, erro) VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$usuarioId, $para, $assunto, $html, $status, $erro]);

    return ['status' => $status, 'erro' => $erro];
}

/** Explica em português os erros mais comuns dos provedores de e-mail. */
function explicar_erro_email(?string $erro): string
{
    $erro = (string) $erro;
    if (stripos($erro, 'Brevo HTTP 401') !== false || stripos($erro, 'unauthorized') !== false) {
        return 'A Brevo recusou a chave da API. Confira a variável BREVO_API_KEY no Render.';
    }
    if (stripos($erro, 'Brevo HTTP 400') !== false || stripos($erro, 'Brevo HTTP 403') !== false) {
        return 'A Brevo recusou o remetente ou a mensagem. Confira se BREVO_SENDER_EMAIL está cadastrado e verificado na Brevo.';
    }
    if (stripos($erro, 'HTTPS com a Brevo') !== false) {
        return 'Não foi possível acessar a API da Brevo por HTTPS. Confira os logs do serviço no Render e tente novamente.';
    }
    if (stripos($erro, 'authenticate') !== false || stripos($erro, 'Username and Password') !== false) {
        return 'O Gmail recusou o login. Confira o e-mail e use uma senha de app (não a senha normal da conta).';
    }
    if (stripos($erro, 'connect') !== false) {
        return 'Não foi possível conectar ao servidor SMTP. No Render Free, use a API HTTPS da Brevo em vez de SMTP.';
    }
    return 'Falha no envio do e-mail' . ($erro ? ": {$erro}" : '.');
}

/** Esconde parte do e-mail: anamaria@gmail.com → an*****a@gmail.com */
function mascarar_email(string $email): string
{
    [$nome, $dominio] = array_pad(explode('@', $email, 2), 2, '');
    $tam = mb_strlen($nome);
    $visivel = $tam <= 3 ? mb_substr($nome, 0, 1) . str_repeat('*', max($tam - 1, 1))
        : mb_substr($nome, 0, 2) . str_repeat('*', $tam - 3) . mb_substr($nome, -1);
    return $visivel . '@' . $dominio;
}

/** Modelo HTML dos e-mails do Sentrix (estilos inline, compatível com Gmail/Outlook). */
function modelo_email(string $titulo, string $paragrafosHtml, ?string $textoBotao = null, ?string $urlBotao = null, string $rodapeHtml = ''): string
{
    $tituloE = htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8');
    $botao = '';
    if ($textoBotao && $urlBotao) {
        $u = htmlspecialchars($urlBotao, ENT_QUOTES, 'UTF-8');
        $t = htmlspecialchars($textoBotao, ENT_QUOTES, 'UTF-8');
        $botao = <<<HTML
<tr><td align="center" style="padding:8px 0 28px">
  <a href="{$u}" style="display:inline-block;background:#dc2626;color:#ffffff;text-decoration:none;font-weight:bold;font-size:16px;letter-spacing:1px;text-transform:uppercase;padding:16px 36px;border-radius:12px">{$t}</a>
</td></tr>
<tr><td style="font-size:12px;color:#71717a;line-height:1.6;padding-bottom:8px">Se o botão não funcionar, copie e cole este endereço no navegador:<br><a href="{$u}" style="color:#dc2626;word-break:break-all">{$u}</a></td></tr>
HTML;
    }
    return <<<HTML
<!DOCTYPE html>
<html lang="pt-br"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{$tituloE}</title></head>
<body style="margin:0;padding:0;background:#0b0b0d">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#0b0b0d;padding:32px 12px;font-family:Arial,Helvetica,sans-serif">
<tr><td align="center">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#18181b;border:1px solid #27272a;border-radius:18px;padding:36px 32px">
    <tr><td style="padding-bottom:24px">
      <div style="font-size:28px;letter-spacing:6px;color:#dc2626;font-weight:bold">SENTRIX</div>
      <div style="font-size:10px;letter-spacing:5px;color:#a1a1aa">GUARD FLOW</div>
    </td></tr>
    <tr><td style="font-size:22px;color:#ffffff;font-weight:bold;padding-bottom:16px">{$tituloE}</td></tr>
    <tr><td style="font-size:15px;color:#d4d4d8;line-height:1.7;padding-bottom:20px">{$paragrafosHtml}</td></tr>
    {$botao}
    <tr><td style="border-top:1px solid #27272a;padding-top:18px;font-size:12px;color:#71717a;line-height:1.6">{$rodapeHtml}
      Este é um e-mail automático do Sentrix Guard Flow (projeto acadêmico — TCC). Não responda.</td></tr>
  </table>
</td></tr>
</table>
</body></html>
HTML;
}
