<?php

declare(strict_types=1);

// One connection on loopback only. Private synthetic material, never a fiscal endpoint.
$directory = $argv[1];
$context = stream_context_create(['ssl' => [
    'local_cert' => $directory.'/server.pem',
    'local_pk' => $directory.'/server.key',
    'verify_peer' => is_file($directory.'/client-ca.pem'),
    'cafile' => is_file($directory.'/client-ca.pem') ? $directory.'/client-ca.pem' : null,
    'capture_peer_cert' => true,
    'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    exit(2);
}
echo stream_socket_get_name($server, false)."\n";
flush();
$connection = @stream_socket_accept($server, 8);
if ($connection !== false) {
    stream_set_timeout($connection, 4);
    if (@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        $head = '';
        while (($line = @fgets($connection)) !== false && $line !== "\r\n") {
            $head .= $line;
        }
        // A TLS session can close before the client sends any HTTP bytes.
        if ($head === '' && $line === false) {
            fclose($connection);
            fclose($server);
            exit(0);
        }
        preg_match('/Content-Length:\s*(\d+)/i', $head, $length);
        $body = '';
        $remaining = (int) ($length[1] ?? 0);
        while ($remaining > 0 && ($chunk = fread($connection, $remaining)) !== false && $chunk !== '') {
            $body .= $chunk;
            $remaining -= strlen($chunk);
        }
        $peer = stream_context_get_params($connection)['options']['ssl']['peer_certificate'] ?? null;
        file_put_contents($directory.'/captured.json', json_encode(['head' => $head, 'body' => $body,
            'client_fingerprint' => $peer === null ? null : openssl_x509_fingerprint($peer, 'sha256')], JSON_THROW_ON_ERROR));
        $response = json_decode(file_get_contents($directory.'/response.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($response['delay_microseconds'] ?? 0) > 0) {
            usleep($response['delay_microseconds']);
        }
        $raw = ($response['interim'] ?? '').'HTTP/1.1 '.$response['status']." Test\r\nConnection: close\r\nContent-Type: text/xml\r\n"
            .($response['status'] === 302 ? "Location: https://localhost:1/forbidden\r\n" : '')
            .($response['extra_headers'] ?? '');
        if ($response['chunked'] ?? false) {
            $raw .= "Transfer-Encoding: chunked\r\n\r\n";
            foreach (str_split($response['body'], 4096) as $chunk) {
                $raw .= dechex(strlen($chunk))."\r\n".$chunk."\r\n";
            }
            $raw .= "0\r\n".($response['trailers'] ?? '')."\r\n";
        } else {
            $raw .= ($response['without_length'] ?? false) ? '' : 'Content-Length: '.strlen($response['body'])."\r\n";
            $raw .= "\r\n".$response['body'];
        }
        // Short writes are possible even on loopback; the client may intentionally abort.
        while ($raw !== '') {
            $written = @fwrite($connection, substr($raw, 0, 16384));
            if ($written === false || $written === 0) {
                break;
            }
            $raw = substr($raw, $written);
        }
    }
    fclose($connection);
}
fclose($server);
