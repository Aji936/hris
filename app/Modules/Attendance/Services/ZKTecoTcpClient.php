<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Contracts\FingerprintDeviceClientInterface;
use App\Modules\Attendance\Models\FingerprintDevice;
use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;

/**
 * Pure-PHP TCP socket client for ZKTeco / Solution / Fingerspot attendance terminals (TCP port 4370).
 * Uses PHP core stream_socket_client so it works cleanly even without ext-sockets.
 */
class ZKTecoTcpClient implements FingerprintDeviceClientInterface
{
    private const TCP_MAGIC_LOW = 0x5050;

    private const TCP_MAGIC_HIGH = 0x7D82;

    private const CMD_CONNECT = 1000;

    private const CMD_EXIT = 1001;

    private const CMD_ACK_OK = 2000;

    private const CMD_ACK_UNAUTH = 2005;

    private const CMD_AUTH = 1102;

    private const CMD_ATTLOG_RRQ = 13;

    private const CMD_PREPARE_DATA = 1500;

    private const CMD_DATA = 1501;

    private const CMD_FREE_DATA = 1502;

    private const USHRT_MAX = 65535;

    public function pullAttendanceLogs(FingerprintDevice $device, int $timeoutSeconds = 5): array
    {
        $ip = trim((string) $device->ip_address);
        $port = (int) ($device->port ?: 4370);

        if ($ip === '') {
            throw new DomainException("IP Address mesin '{$device->name}' belum dikonfigurasi.");
        }

        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            "tcp://{$ip}:{$port}",
            $errno,
            $errstr,
            max(1, $timeoutSeconds),
            STREAM_CLIENT_CONNECT,
        );

        if (! is_resource($stream)) {
            throw new DomainException("Koneksi TCP ke {$ip}:{$port} gagal/timeout ({$errstr} [{$errno}]).");
        }

        stream_set_timeout($stream, max(1, $timeoutSeconds));

        try {
            $sessionId = 0;
            $replyId = self::USHRT_MAX;

            $connectReply = $this->sendTcpCommand($stream, self::CMD_CONNECT, $sessionId, 0, '');
            $sessionId = $connectReply['session_id'];
            $replyId = $connectReply['reply_id'];

            if ($connectReply['command'] === self::CMD_ACK_UNAUTH) {
                $commKey = (int) ($device->comm_key ?? 0);
                $authHash = $this->makeCommKey($commKey, $sessionId);
                $authReply = $this->sendTcpCommand($stream, self::CMD_AUTH, $sessionId, $replyId, pack('V', $authHash));
                if ($authReply['command'] !== self::CMD_ACK_OK) {
                    throw new DomainException("Autentikasi Comm Key mesin {$ip}:{$port} ditolak.");
                }
                $replyId = $authReply['reply_id'];
            } elseif ($connectReply['command'] !== self::CMD_ACK_OK) {
                throw new DomainException("Handshake mesin ZKTeco {$ip}:{$port} gagal (kode {$connectReply['command']}).");
            }

            $attReply = $this->sendTcpCommand($stream, self::CMD_ATTLOG_RRQ, $sessionId, $replyId, '');
            $rawData = $this->readAttLogPayload($stream, $attReply);

            // Attempt graceful disconnect
            @fwrite($stream, $this->buildTcpPacket(self::CMD_FREE_DATA, $sessionId, $attReply['reply_id'] + 1, ''));
            @fwrite($stream, $this->buildTcpPacket(self::CMD_EXIT, $sessionId, $attReply['reply_id'] + 2, ''));

            return $this->decodeAttLogRecords($rawData);
        } finally {
            @fclose($stream);
        }
    }

    /**
     * @return array{command: int, checksum: int, session_id: int, reply_id: int, data: string}
     */
    private function sendTcpCommand($stream, int $command, int $sessionId, int $replyId, string $data): array
    {
        $nextReply = ($replyId + 1) % self::USHRT_MAX;
        $packet = $this->buildTcpPacket($command, $sessionId, $nextReply, $data);

        if (@fwrite($stream, $packet) === false) {
            throw new DomainException('Gagal mengirim paket perintah ke terminal fingerprint.');
        }

        return $this->readTcpPacket($stream);
    }

    private function buildTcpPacket(int $command, int $sessionId, int $replyId, string $data): string
    {
        $headerNoChecksum = pack('vvvv', $command, 0, $sessionId, $replyId).$data;
        $checksum = $this->computeChecksum($headerNoChecksum);
        $zkPayload = pack('vvvv', $command, $checksum, $sessionId, $replyId).$data;

        return pack('vvV', self::TCP_MAGIC_LOW, self::TCP_MAGIC_HIGH, strlen($zkPayload)).$zkPayload;
    }

    /**
     * @return array{command: int, checksum: int, session_id: int, reply_id: int, data: string}
     */
    private function readTcpPacket($stream): array
    {
        $prefix = $this->readExactBytes($stream, 8);
        if (strlen($prefix) < 8) {
            throw new DomainException('Timeout membaca header TCP dari mesin fingerprint.');
        }

        $meta = unpack('vmagic1/vmagic2/Vlen', $prefix);
        if ($meta === false || $meta['len'] < 8 || $meta['len'] > 10485760) {
            throw new DomainException('Format frame TCP dari terminal fingerprint tidak valid.');
        }

        $payload = $this->readExactBytes($stream, (int) $meta['len']);
        if (strlen($payload) < 8) {
            throw new DomainException('Data respons dari mesin fingerprint terputus.');
        }

        $hdr = unpack('vcommand/vchecksum/vsession_id/vreply_id', substr($payload, 0, 8));
        if ($hdr === false) {
            throw new DomainException('Header respons ZKTeco tidak dapat diurai.');
        }

        return [
            'command' => (int) $hdr['command'],
            'checksum' => (int) $hdr['checksum'],
            'session_id' => (int) $hdr['session_id'],
            'reply_id' => (int) $hdr['reply_id'],
            'data' => substr($payload, 8),
        ];
    }

    private function readAttLogPayload($stream, array $attReply): string
    {
        if ($attReply['command'] === self::CMD_DATA) {
            return $attReply['data'];
        }

        if ($attReply['command'] === self::CMD_PREPARE_DATA) {
            $sizeMeta = unpack('Vsize', substr($attReply['data'], 0, 4));
            $expectedSize = (int) ($sizeMeta['size'] ?? 0);
            $buffer = '';

            while (strlen($buffer) < $expectedSize) {
                $chunk = $this->readTcpPacket($stream);
                if ($chunk['command'] === self::CMD_DATA) {
                    $buffer .= $chunk['data'];
                } elseif ($chunk['command'] === self::CMD_ACK_OK) {
                    break;
                } else {
                    break;
                }
            }

            return $buffer;
        }

        return $attReply['data'];
    }

    /**
     * Decode ZKTeco 40-byte binary attendance log records.
     *
     * @return list<array{fingerprint_pin: string, scanned_at: string, verify_mode: int, in_out_mode: int, raw_payload: array<string, mixed>}>
     */
    private function decodeAttLogRecords(string $rawData): array
    {
        if (strlen($rawData) < 44) {
            return [];
        }

        // First 4 bytes indicate total size header
        $payload = substr($rawData, 4);
        $records = [];
        $offset = 0;
        $recordSize = 40;

        while ($offset + $recordSize <= strlen($payload)) {
            $chunk = substr($payload, $offset, $recordSize);
            $offset += $recordSize;

            $uid = unpack('vuid', substr($chunk, 0, 2))['uid'] ?? 0;
            $pinRaw = rtrim(substr($chunk, 2, 24), "\0 ");
            $verify = ord($chunk[26]);
            $timeInt = unpack('Vtime', substr($chunk, 27, 4))['time'] ?? 0;
            $inOut = ord($chunk[31]);

            if ($pinRaw === '' || $timeInt === 0) {
                continue;
            }

            $scannedAt = $this->decodeZkTimestamp((int) $timeInt);
            $records[] = [
                'fingerprint_pin' => $pinRaw,
                'scanned_at' => $scannedAt,
                'verify_mode' => $verify,
                'in_out_mode' => $inOut,
                'raw_payload' => [
                    'uid' => $uid,
                    'verify_mode' => $verify,
                    'in_out_mode' => $inOut,
                ],
            ];
        }

        return $records;
    }

    private function decodeZkTimestamp(int $t): string
    {
        $second = $t % 60;
        $t = intdiv($t, 60);
        $minute = $t % 60;
        $t = intdiv($t, 60);
        $hour = $t % 24;
        $t = intdiv($t, 24);
        $day = ($t % 31) + 1;
        $t = intdiv($t, 31);
        $month = ($t % 12) + 1;
        $t = intdiv($t, 12);
        $year = $t + 2000;

        return CarbonImmutable::create($year, $month, $day, $hour, $minute, $second)->format('Y-m-d H:i:s');
    }

    private function readExactBytes($stream, int $length): string
    {
        $buf = '';
        while (strlen($buf) < $length) {
            $chunk = @fread($stream, $length - strlen($buf));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    private function computeChecksum(string $data): int
    {
        $length = strlen($data);
        $checksum = 0;

        for ($i = 0; $i + 1 < $length; $i += 2) {
            $word = unpack('vval', substr($data, $i, 2))['val'] ?? 0;
            $checksum += $word;
            if ($checksum > self::USHRT_MAX) {
                $checksum -= self::USHRT_MAX;
            }
        }

        if ($length % 2 === 1) {
            $checksum += ord($data[$length - 1]);
            if ($checksum > self::USHRT_MAX) {
                $checksum -= self::USHRT_MAX;
            }
        }

        return (~$checksum) & self::USHRT_MAX;
    }

    private function makeCommKey(int $key, int $sessionId): int
    {
        $k = 0;
        for ($i = 0; $i < 32; $i++) {
            $k = ($key & (1 << $i)) !== 0 ? (($k << 1) | 1) : ($k << 1);
        }
        $k += $sessionId;
        $bytes = pack('V', $k);
        $xor = chr(ord($bytes[0]) ^ ord('Z'))
            .chr(ord($bytes[1]) ^ ord('K'))
            .chr(ord($bytes[2]) ^ ord('S'))
            .chr(ord($bytes[3]) ^ ord('O'));

        $swapped = unpack('Vval', $xor[2].$xor[3].$xor[0].$xor[1]);

        return (int) ($swapped['val'] ?? 0);
    }
}
