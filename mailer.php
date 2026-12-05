<?php

define('GMAIL_USER',         (string)(getenv('PALDO_GMAIL_USER') ?: ''));
define('GMAIL_APP_PASSWORD', (string)(getenv('PALDO_GMAIL_APP_PASSWORD') ?: ''));
define('MAIL_FROM_NAME',     'Paldo Rental System (CTU Daanbantayan Campus)');

function send_gmail(string $to, string $toName, string $subject, string $htmlBody): bool {
    $user     = GMAIL_USER;
    $password = str_replace(' ', '', GMAIL_APP_PASSWORD);
    if ($user === '' || $password === '') {
        error_log('[mailer] Gmail is not configured; set PALDO_GMAIL_USER and PALDO_GMAIL_APP_PASSWORD.');
        return false;
    }
    $from     = GMAIL_USER;
    $fromName = MAIL_FROM_NAME;

    $host = 'smtp.gmail.com';
    $port = 587;
    $timeout = 15;

    $boundary = md5(uniqid('', true));
    $date     = date('r');
    $fromDomain = substr(strrchr($from, '@') ?: '@gmail.com', 1);
    $msgId    = '<' . bin2hex(random_bytes(12)) . '@' . $fromDomain . '>';

    $headers  = "Date: $date\r\n";
    $headers .= "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$from>\r\n";
    $headers .= "Reply-To: <$from>\r\n";
    $headers .= "To: =?UTF-8?B?" . base64_encode($toName) . "?= <$to>\r\n";
    $headers .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
    $headers .= "Message-ID: $msgId\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n";

    $plainText = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</h1>', '</h2>'], "\n", $htmlBody));
    $plainText = html_entity_decode($plainText, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plainText = preg_replace("/[ \t]+/", " ", $plainText);
    $plainText = preg_replace("/\n{3,}/", "\n\n", trim((string)$plainText));

    $body  = "--$boundary\r\n";
    $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $body .= chunk_split(base64_encode($plainText)) . "\r\n";
    $body .= "--$boundary\r\n";
    $body .= "Content-Type: text/html; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $body .= chunk_split(base64_encode($htmlBody)) . "\r\n";
    $body .= "--$boundary--\r\n";

    $rawMessage = $headers . "\r\n" . $body;

    try {
        $sock = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if (!$sock) {
            error_log("[mailer] fsockopen failed: $errstr ($errno)");
            return false;
        }
        stream_set_timeout($sock, $timeout);

        $read = function() use ($sock) {
            $buf = '';
            while ($line = fgets($sock, 4096)) {
                $buf .= $line;
                if ($line[3] === ' ') break;
            }
            return $buf;
        };
        $cmd = function($command) use ($sock, $read) {
            fwrite($sock, $command . "\r\n");
            return $read();
        };

        $read();
        $cmd("EHLO localhost");
        $cmd("STARTTLS");

        stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);

        $cmd("EHLO localhost");
        $cmd("AUTH LOGIN");
        $cmd(base64_encode($user));
        $r = $cmd(base64_encode($password));
        if (strpos($r, '235') === false) {
            error_log("[mailer] AUTH failed: $r");
            fclose($sock);
            return false;
        }

        $cmd("MAIL FROM:<$from>");
        $rcptResp = $cmd("RCPT TO:<$to>");
        if (strpos($rcptResp, '250') === false && strpos($rcptResp, '251') === false) {
            error_log("[mailer] RCPT TO failed for <$to>: $rcptResp");
            $cmd("QUIT");
            fclose($sock);
            return false;
        }
        $dataResp = $cmd("DATA");
        if (strpos($dataResp, '354') === false) {
            error_log("[mailer] DATA failed: $dataResp");
            $cmd("QUIT");
            fclose($sock);
            return false;
        }
        fwrite($sock, $rawMessage . "\r\n.\r\n");
        $r = $read();
        $cmd("QUIT");
        fclose($sock);

        if (strpos($r, '250') === false) {
            error_log("[mailer] Send failed for <$to>: $r");
            return false;
        }
        return true;
    } catch (\Throwable $e) {
        error_log("[mailer] Exception: " . $e->getMessage());
        return false;
    }
}

function build_email_html(string $studentName, string $subject, string $messageBody): string {
    $studentName = htmlspecialchars($studentName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $subject = htmlspecialchars($subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $messageBody = nl2br(htmlspecialchars($messageBody, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    return <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#f7f7f7;font-family:Arial,sans-serif;">
  <div style="max-width:580px;margin:30px auto;background:#fff;border-radius:8px;overflow:hidden;border:1px solid #ddd;">
    <div style="background:#111;padding:24px 32px;">
      <h1 style="margin:0;color:#fff;font-size:1.4rem;">₱aldo Rental System</h1>
      <p style="margin:4px 0 0;color:#ccc;font-size:0.85rem;">CTU Daanbantayan Campus · Agujo, Daanbantayan, Cebu</p>
    </div>
    <div style="padding:28px 32px;">
      <h2 style="color:#111;font-size:1.1rem;margin:0 0 12px;">$subject</h2>
      <p style="color:#333;line-height:1.6;">Hello, <strong>$studentName</strong>,</p>
      <div style="background:#fff0f0;border-left:4px solid #991b1b;padding:14px 18px;border-radius:4px;margin:16px 0;">
        <p style="margin:0;color:#991b1b;font-weight:bold;">⚠ $messageBody</p>
      </div>
      <p style="color:#555;font-size:0.9rem;margin-top:16px;">Please return the item to the designated rental location at CTU Daanbantayan Campus. Contact campus rental staff if you have any questions.</p>
    </div>
    <div style="background:#f4f4f4;padding:16px 32px;border-top:1px solid #eee;">
      <p style="margin:0;color:#888;font-size:0.8rem;">This is an automated message from the ₱aldo Rental Management System. Do not reply to this email.</p>
    </div>
  </div>
</body>
</html>
HTML;
}
