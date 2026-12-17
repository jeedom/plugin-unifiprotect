<?php

/**
 * Read the local Protect event stream from the existing Jeedom daemon.
 * Keep partial frames between polls. Only the HTTP upgrade is blocking.
 */
class unifiprotectEvents {
    private $socket;
    private $buffer = '';
    private $message = null;
    private $lastPing;
    private $lastRead;

    public function __construct($baseurl, $apiKey, $verify) {
        $host = parse_url($baseurl, PHP_URL_HOST) . ':' . (parse_url($baseurl, PHP_URL_PORT) ?: 443);
        $context = stream_context_create(array('ssl' => array(
            'verify_peer' => $verify,
            'verify_peer_name' => $verify,
        )));
        $this->socket = @stream_socket_client('tls://' . $host, $errno, $error, 3, STREAM_CLIENT_CONNECT, $context);
        if (!$this->socket) {
            throw new RuntimeException('Protect WebSocket unavailable (' . $errno . ')');
        }

        stream_set_timeout($this->socket, 3);
        $key = base64_encode(random_bytes(16));
        $this->write("GET /proxy/protect/integration/v1/subscribe/events HTTP/1.1\r\n"
            . "Host: $host\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n"
            . "Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: $key\r\n"
            . "Accept: application/json\r\nX-API-Key: $apiKey\r\n\r\n");
        $status = @fgets($this->socket, 1024);
        if (!preg_match('#^HTTP/1\.1 (\d{3})\b#', (string) $status, $matches) || $matches[1] !== '101') {
            throw new RuntimeException('Protect WebSocket upgrade failed (HTTP ' . ($matches[1] ?? '?') . ')');
        }
        $headers = array();
        for ($i = 0; $i < 64; $i++) {
            $line = @fgets($this->socket, 4096);
            if ($line === false || $line === "\r\n") {
                break;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower($parts[0])] = trim($parts[1]);
            }
        }
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if ($line !== "\r\n" || strtolower($headers['upgrade'] ?? '') !== 'websocket'
            || ($headers['sec-websocket-accept'] ?? '') !== $accept) {
            throw new RuntimeException('Invalid Protect WebSocket handshake');
        }
        stream_set_blocking($this->socket, false);
        $this->lastRead = $this->lastPing = time();
    }

    private function write($data) {
        if (@fwrite($this->socket, $data) !== strlen($data)) {
            throw new RuntimeException('Protect WebSocket write failed');
        }
    }

    // Clients must mask control frames, including empty pings.
    private function control($opcode, $payload = '') {
        $mask = random_bytes(4);
        $this->write(chr(0x80 | $opcode) . chr(0x80 | strlen($payload)) . $mask
            . ($payload ^ str_repeat($mask, 32)));
    }

    public function read() {
        // Bound each pass so a busy stream cannot starve the REST refresh.
        for ($i = 0; $i < 32; $i++) {
            $chunk = @fread($this->socket, 8192);
            if ($chunk === false || ($chunk === '' && feof($this->socket))) {
                throw new RuntimeException('Protect WebSocket disconnected');
            }
            if ($chunk === '') {
                break;
            }
            $this->lastRead = time();
            $this->buffer .= $chunk;
            while (($frame = $this->nextFrame()) !== null) {
                list($opcode, $final, $payload) = $frame;
                if ($opcode === 8) {
                    $this->control(8, $payload);
                    throw new RuntimeException('Protect WebSocket closed');
                }
                if ($opcode === 9) {
                    $this->control(10, $payload);
                    continue;
                }
                if ($opcode === 10) {
                    continue;
                }
                if (($opcode === 0 && $this->message === null)
                    || ($opcode !== 0 && ($this->message !== null || !in_array($opcode, array(1, 2), true)))) {
                    throw new RuntimeException('Invalid Protect WebSocket message');
                }
                $this->message .= $payload;
                if (strlen($this->message) > 1048576) {
                    throw new RuntimeException('Protect WebSocket message too large');
                }
                if ($final) {
                    $data = json_decode($this->message, true);
                    $this->message = null;
                    // Yield add and update messages: the caller decides which ones trigger scenarios.
                    if (in_array($data['type'] ?? '', array('add', 'update'), true)
                        && is_array($data['item'] ?? null) && ($data['item']['modelKey'] ?? '') === 'event') {
                        yield $data;
                    }
                }
            }
        }
        if (time() - $this->lastRead > 60) {
            throw new RuntimeException('Protect WebSocket timeout');
        }
        if (time() - $this->lastPing >= 25) {
            $this->control(9);
            $this->lastPing = time();
        }
    }

    private function nextFrame() {
        $size = strlen($this->buffer);
        if ($size < 2) {
            return null;
        }
        $first = ord($this->buffer[0]);
        $opcode = $first & 15;
        $final = (bool) ($first & 128);
        $length = ord($this->buffer[1]);
        if (($first & 112) || $length > 127 || ($opcode >= 8 && (!$final || $length > 125))) {
            throw new RuntimeException('Invalid Protect WebSocket frame');
        }
        $offset = $length === 127 ? 10 : ($length === 126 ? 4 : 2);
        if ($size < $offset) {
            return null;
        }
        if ($length === 126) {
            $length = unpack('n', $this->buffer, 2)[1];
        } elseif ($length === 127) {
            $length = unpack('J', $this->buffer, 2)[1];
            if ($length < 0 || $length > 1048576) {
                throw new RuntimeException('Protect WebSocket frame too large');
            }
        }
        if ($size < $offset + $length) {
            return null;
        }
        $payload = substr($this->buffer, $offset, $length);
        $this->buffer = substr($this->buffer, $offset + $length);
        return array($opcode, $final, $payload);
    }
}
