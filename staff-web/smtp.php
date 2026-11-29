<?php
// A very small SMTP client, enough to hand a message to Gmail (or any other
// mail server that speaks STARTTLS and AUTH LOGIN). It lives in its own file so
// it can be tested on its own against a throwaway server.
declare(strict_types=1);

/**
 * @return array{code: int, text: string}
 */
function smtp_reply($socket): array
{
    $code = 0;
    $text = '';
    while (($line = fgets($socket, 2048)) !== false) {
        $text .= trim(substr($line, 4));
        $code = (int) substr($line, 0, 3);
        // "250-..." means another line follows; "250 ..." is the last one.
        if (strlen($line) < 4 || substr($line, 3, 1) !== '-') {
            break;
        }
    }
    return ['code' => $code, 'text' => $text];
}

/**
 * @param array{code: int, text: string} $reply
 */
function smtp_ok(array $reply, array $codes): bool
{
    return in_array($reply['code'], $codes, true);
}

/**
 * Sends a plain-text message. Configuration:
 * host, port, security (starttls, ssl or none), user, pass, from_name,
 * from_address, reply_to, to, subject, text. An older caller can pass
 * tls (bool) instead of security.
 *
 * @return array{ok: bool, stage?: string, code?: int, detail?: string}
 */
function smtp_send(array $mail): array
{
    $host = (string) ($mail['host'] ?? 'smtp.gmail.com');
    $port = (int) ($mail['port'] ?? 587);
    $security = strtolower(trim((string) ($mail['security'] ?? '')));
    if ($security === '') {
        $security = (bool) ($mail['tls'] ?? true) ? 'starttls' : 'none';
    }
    $use_tls = $security === 'starttls';
    $implicit_tls = $security === 'ssl';
    $user = (string) ($mail['user'] ?? '');
    $pass = str_replace(' ', '', (string) ($mail['pass'] ?? ''));
    $from = (string) ($mail['from_address'] ?? $user);
    $to = (string) ($mail['to'] ?? '');
    $hostname = gethostname() ?: 'localhost';
    $hostname = preg_replace('/[^A-Za-z0-9.\-]/', '', $hostname) ?: 'localhost';

    $errno = 0;
    $errstr = '';
    $context = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true]]);
    $socket = @stream_socket_client(
        ($implicit_tls ? 'ssl://' : 'tcp://') . $host . ':' . $port,
        $errno,
        $errstr,
        20,
        STREAM_CLIENT_CONNECT,
        $context
    );
    if ($socket === false) {
        return [
            'ok' => false,
            'stage' => 'connect',
            'detail' => 'Could not reach ' . $host . ' on port ' . $port . ($errstr !== '' ? ' (' . $errstr . ').' : '.'),
        ];
    }
    stream_set_timeout($socket, 20);

    $fail = static function (string $stage, array $reply, $socket) use (&$mail): array {
        @fwrite($socket, "QUIT\r\n");
        @fclose($socket);
        return ['ok' => false, 'stage' => $stage, 'code' => $reply['code'], 'detail' => $reply['text']];
    };

    $reply = smtp_reply($socket);
    if (!smtp_ok($reply, [220])) {
        return $fail('greeting', $reply, $socket);
    }

    fwrite($socket, 'EHLO ' . $hostname . "\r\n");
    $reply = smtp_reply($socket);
    if (!smtp_ok($reply, [250])) {
        return $fail('ehlo', $reply, $socket);
    }

    if ($use_tls) {
        fwrite($socket, "STARTTLS\r\n");
        $reply = smtp_reply($socket);
        if (!smtp_ok($reply, [220])) {
            return $fail('starttls', $reply, $socket);
        }
        if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            @fclose($socket);
            return ['ok' => false, 'stage' => 'tls', 'detail' => 'The secure connection to the mail server could not be set up.'];
        }
        fwrite($socket, 'EHLO ' . $hostname . "\r\n");
        $reply = smtp_reply($socket);
        if (!smtp_ok($reply, [250])) {
            return $fail('ehlo', $reply, $socket);
        }
    }

    fwrite($socket, "AUTH LOGIN\r\n");
    $reply = smtp_reply($socket);
    if (!smtp_ok($reply, [334])) {
        return $fail('auth', $reply, $socket);
    }
    fwrite($socket, base64_encode($user) . "\r\n");
    $reply = smtp_reply($socket);
    if (!smtp_ok($reply, [334])) {
        return $fail('auth', $reply, $socket);
    }
    fwrite($socket, base64_encode($pass) . "\r\n");
    $reply = smtp_reply($socket);
    if (!smtp_ok($reply, [235])) {
        return $fail('auth', $reply, $socket);
    }

    fwrite($socket, 'MAIL FROM:<' . $from . ">\r\n");
    $reply = smtp_reply($socket);
    if (!smtp_ok($reply, [250])) {
        return $fail('sender', $reply, $socket);
    }

    fwrite($socket, 'RCPT TO:<' . $to . ">\r\n");
    $reply = smtp_reply($socket);
    if (!smtp_ok($reply, [250, 251])) {
        return $fail('recipient', $reply, $socket);
    }

    fwrite($socket, "DATA\r\n");
    $reply = smtp_reply($socket);
    if (!smtp_ok($reply, [354])) {
        return $fail('data', $reply, $socket);
    }

    $message = smtp_message($mail);
    // A line that is just a dot ends the message, so one that starts with a dot
    // has to be doubled.
    $message = preg_replace('/^\./m', '..', $message);
    fwrite($socket, $message . "\r\n.\r\n");
    $reply = smtp_reply($socket);
    if (!smtp_ok($reply, [250])) {
        return $fail('data', $reply, $socket);
    }

    fwrite($socket, "QUIT\r\n");
    smtp_reply($socket);
    @fclose($socket);

    return ['ok' => true];
}

function smtp_message(array $mail): string
{
    $from = (string) $mail['from_address'];
    $name = trim((string) ($mail['from_name'] ?? ''));
    $domain = substr((string) strrchr($from, '@'), 1) ?: 'localhost';

    $headers = [];
    $headers[] = 'From: ' . ($name !== '' ? mb_encode_mimeheader($name, 'UTF-8') . ' <' . $from . '>' : $from);
    $headers[] = 'To: <' . $mail['to'] . '>';
    $headers[] = 'Subject: ' . mb_encode_mimeheader((string) $mail['subject'], 'UTF-8');
    if (!empty($mail['reply_to'])) {
        $headers[] = 'Reply-To: ' . $mail['reply_to'];
    }
    $headers[] = 'Date: ' . date('r');
    $headers[] = 'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $domain . '>';
    $headers[] = 'MIME-Version: 1.0';
    $headers[] = 'Content-Type: text/plain; charset=UTF-8';
    $headers[] = 'Content-Transfer-Encoding: base64';

    // base64 keeps long lines short and never starts a line with a dot.
    $body = rtrim(chunk_split(base64_encode((string) $mail['text']), 76, "\r\n"));

    return implode("\r\n", $headers) . "\r\n\r\n" . $body;
}
