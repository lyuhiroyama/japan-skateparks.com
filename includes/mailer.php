<?php
// ============================================================
// Minimal SMTP mailer
// Purpose: send admin notifications via Gmail SMTP (STARTTLS, AUTH LOGIN).
// No dependencies, no Composer. Single-recipient, plain-text only.
// ============================================================

function site_config(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $path = __DIR__ . '/../config/site.php';
    $cfg  = file_exists($path) ? (array) require $path : [];
    return $cfg;
}

// Strip CR/LF/NUL from any string heading into mail headers (defense in depth;
// the values we pass are server-controlled, but never trust that).
function _hdr_safe(string $s): string {
    return preg_replace('/[\r\n\0]+/', ' ', $s);
}

// RFC 2047 encode a header value if it contains non-ASCII bytes.
function _hdr_encode(string $s): string {
    $s = _hdr_safe($s);
    if (preg_match('/[^\x20-\x7E]/', $s)) {
        return '=?UTF-8?B?' . base64_encode($s) . '?=';
    }
    return $s;
}

function _smtp_read($sock): string {
    $resp = '';
    while (($line = fgets($sock, 1024)) !== false) {
        $resp .= $line;
        // Multi-line replies have '-' in the 4th column; final has ' '.
        if (isset($line[3]) && $line[3] === ' ') break;
    }
    return $resp;
}

function _smtp_cmd($sock, string $cmd, int $expect): bool {
    fwrite($sock, $cmd . "\r\n");
    $resp = _smtp_read($sock);
    return (int) substr($resp, 0, 3) === $expect;
}

// Send a plain-text email. Returns true on success.
// Failures are silent (logged via error_log) so callers don't break the user flow.
function send_mail(string $to, string $subject, string $body): bool {
    $cfg = site_config();
    if (empty($cfg['smtp_user']) || empty($cfg['smtp_pass']) || empty($to)) {
        return false;
    }

    $host      = $cfg['smtp_host']      ?? 'smtp.gmail.com';
    $port      = (int) ($cfg['smtp_port'] ?? 587);
    $user      = $cfg['smtp_user'];
    $pass      = $cfg['smtp_pass'];
    $from_addr = $cfg['smtp_from']      ?: $user;
    $from_name = $cfg['smtp_from_name'] ?? 'Japan Skateparks';

    $sock = @stream_socket_client("tcp://$host:$port", $errno, $errstr, 15);
    if (!$sock) {
        error_log("send_mail: connect failed: $errstr ($errno)");
        return false;
    }
    stream_set_timeout($sock, 15);

    try {
        // Greeting
        $resp = _smtp_read($sock);
        if ((int) substr($resp, 0, 3) !== 220) throw new RuntimeException("bad greeting: $resp");

        if (!_smtp_cmd($sock, "EHLO localhost", 250))      throw new RuntimeException("EHLO failed");
        if (!_smtp_cmd($sock, "STARTTLS", 220))            throw new RuntimeException("STARTTLS failed");

        $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT
                | (defined('STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT : 0)
                | (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT : 0);
        if (!@stream_socket_enable_crypto($sock, true, $crypto)) {
            throw new RuntimeException("TLS handshake failed");
        }

        // EHLO again after TLS
        if (!_smtp_cmd($sock, "EHLO localhost", 250))      throw new RuntimeException("EHLO (TLS) failed");

        // AUTH LOGIN
        if (!_smtp_cmd($sock, "AUTH LOGIN", 334))          throw new RuntimeException("AUTH LOGIN init failed");
        if (!_smtp_cmd($sock, base64_encode($user), 334))  throw new RuntimeException("AUTH user failed");
        if (!_smtp_cmd($sock, base64_encode($pass), 235))  throw new RuntimeException("AUTH pass failed");

        // Envelope
        if (!_smtp_cmd($sock, "MAIL FROM:<" . _hdr_safe($from_addr) . ">", 250)) throw new RuntimeException("MAIL FROM failed");
        if (!_smtp_cmd($sock, "RCPT TO:<"   . _hdr_safe($to)        . ">", 250)) throw new RuntimeException("RCPT TO failed");
        if (!_smtp_cmd($sock, "DATA", 354))                                       throw new RuntimeException("DATA failed");

        // Headers + body
        $headers   = [];
        $headers[] = "From: " . _hdr_encode($from_name) . " <" . _hdr_safe($from_addr) . ">";
        $headers[] = "To: <"  . _hdr_safe($to) . ">";
        $headers[] = "Subject: " . _hdr_encode($subject);
        $headers[] = "Date: " . date('r');
        $headers[] = "MIME-Version: 1.0";
        $headers[] = "Content-Type: text/plain; charset=UTF-8";
        $headers[] = "Content-Transfer-Encoding: 8bit";

        // Normalize line endings to CRLF, then dot-stuff per RFC 5321 §4.5.2.
        $body = preg_replace('/\r\n|\r|\n/', "\r\n", $body);
        $body = preg_replace('/(^|\r\n)\./',  "$1..", $body);

        fwrite($sock, implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.\r\n");
        $resp = _smtp_read($sock);
        if ((int) substr($resp, 0, 3) !== 250) throw new RuntimeException("body rejected: $resp");

        fwrite($sock, "QUIT\r\n");
    } catch (Throwable $e) {
        error_log('send_mail: ' . $e->getMessage());
        fclose($sock);
        return false;
    }

    fclose($sock);
    return true;
}

// Notify the admin (configured admin_email) that a new submission arrived.
// Body contains server-trusted data only: ID, type, park name from DB lookup,
// timestamp, link. The user's free-form message is omitted to keep the email
// shape boring and predictable.
function notify_admin_new_submission(int $submission_id, string $type, ?string $park_name = null): bool {
    $cfg = site_config();
    $to  = $cfg['admin_email'] ?? '';
    if (!$to) return false;

    $base = $_SERVER['HTTP_HOST'] ?? 'japan-skateparks.com';
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $review_url = $scheme . '://' . $base . '/admin/submissions.php';

    $subject = sprintf('[Japan Skateparks] New %s submission #%d', $type, $submission_id);

    $lines = [
        "A new submission was received.",
        "",
        "ID:        #{$submission_id}",
        "Type:      {$type}",
    ];
    if ($park_name) {
        $lines[] = "Park:      {$park_name}";
    }
    $lines[] = "Received:  " . date('Y-m-d H:i:s');
    $lines[] = "";
    $lines[] = "Review:    {$review_url}";

    return send_mail($to, $subject, implode("\n", $lines));
}
