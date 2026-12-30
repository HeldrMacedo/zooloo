<?php

use PHPMailer\PHPMailer\PHPMailer;

/** Envio de e-mail do site, por SMTP configurado no ambiente (`SITE_SMTP_*`, `SITE_EMAIL_REMETENTE`). */
class SiteEmail
{
    /** Troca o envio nos testes: recebe destino, assunto e texto. */
    public static ?Closure $enviador = null;

    private const PISO_MS = 1500;

    /** @var list<array{int, string, string, string}> */
    private static array $pendentes = [];
    private static bool $igualar = false;

    /** Deixa para depois da resposta: o tempo dela não conta se houve envio, e ninguém espera o SMTP. */
    public static function enviarCodigo(int $usuarioId, string $destino, string $finalidade, string $codigo): void
    {
        self::$pendentes[] = [$usuarioId, $destino, $finalidade, $codigo];
    }

    /** A conexão só fecha no fim do script: com ou sem envio, ele dura o mesmo. */
    public static function igualarTempo(): void
    {
        self::$igualar = true;
    }

    /**
     * Chamado por `site.php` com a resposta já entregue.
     * shortcut: SMTP acima de 1,5 s ainda aparece no fechamento da conexão, não na resposta; se importar, usar fila.
     */
    public static function enviarPendentes(): void
    {
        $inicio = hrtime(true);
        [$pendentes, $igualar] = [self::$pendentes, self::$igualar];
        [self::$pendentes, self::$igualar] = [[], false];
        foreach ($pendentes as $envio) {
            self::enviar(...$envio);
        }
        if ($igualar) {
            usleep(max(0, self::PISO_MS * 1000 - intdiv(hrtime(true) - $inicio, 1000)));
        }
    }

    /** Falha no envio não derruba a operação: fica no log e na auditoria, e a pessoa pode pedir outro código. */
    private static function enviar(int $usuarioId, string $destino, string $finalidade, string $codigo): void
    {
        [$assunto, $texto] = self::mensagem($finalidade, $codigo);
        try {
            (self::$enviador ?? self::smtp(...))($destino, $assunto, $texto);
        } catch (Throwable $e) {
            error_log('SiteEmail: ' . SiteAuditoria::resumir($e));
            SiteBanco::transacao(fn (PDO $c) => SiteAuditoria::registrar($c, $usuarioId, 'email_falhou', $finalidade));
        }
    }

    /** @return array{string, string} */
    private static function mensagem(string $finalidade, string $codigo): array
    {
        $validade = 'O código vale por ' . SiteCodigo::MINUTOS . ' minutos. Não o informe a ninguém.';
        return $finalidade === SiteCodigo::CONFIRMAR
            ? ['Confirme seu e-mail no Zooloo', "Seu código de confirmação é {$codigo}.\n\n{$validade}\n\nSe você não criou uma conta, ignore esta mensagem."]
            : ['Troca de senha no Zooloo', "Seu código para criar uma senha nova é {$codigo}.\n\n{$validade}\n\nSe você não pediu a troca, ignore esta mensagem: sua senha continua a mesma."];
    }

    private static function smtp(string $destino, string $assunto, string $texto): void
    {
        $servidor = (string) getenv('SITE_SMTP_HOST');
        $remetente = (string) getenv('SITE_EMAIL_REMETENTE');
        if ($servidor === '' || $remetente === '') {
            throw new RuntimeException('SITE_SMTP_HOST ou SITE_EMAIL_REMETENTE ausente');
        }
        $email = new PHPMailer(true);
        $email->isSMTP();
        $email->Host = $servidor;
        $email->Port = (int) (getenv('SITE_SMTP_PORT') ?: 587);
        $email->Timeout = 10;
        $email->SMTPAuth = (string) getenv('SITE_SMTP_USER') !== '';
        $email->Username = (string) getenv('SITE_SMTP_USER');
        $email->Password = (string) getenv('SITE_SMTP_PASS');
        if ($email->SMTPAuth) { // senha nunca viaja sem TLS
            $email->SMTPSecure = $email->Port === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        }
        $email->CharSet = PHPMailer::CHARSET_UTF8;
        $email->setFrom($remetente, 'Zooloo');
        $email->addAddress($destino);
        $email->Subject = $assunto;
        $email->Body = $texto;
        $email->send();
    }
}
