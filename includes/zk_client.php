<?php
declare(strict_types=1);
/**
 * Minimal ZKTeco terminal client (ZK binary protocol over the LAN, TCP or UDP, default port 4370).
 * Used by PRIMIS Attendance to read the punch log, read/write users and test the connection to e.g. the MB1000.
 * Pure PHP (sockets via stream_socket_client), no extensions needed. Every failure throws RuntimeException with a readable message.
 */
final class ZkClient
{
    public const CMD_CONNECT = 1000, CMD_EXIT = 1001, CMD_ENABLEDEVICE = 1002, CMD_DISABLEDEVICE = 1003,
        CMD_OPTIONS_RRQ = 11, CMD_USER_WRQ = 8, CMD_USERTEMP_RRQ = 9, CMD_ATTLOG_RRQ = 13, CMD_GET_FREE_SIZES = 50,
        CMD_GET_TIME = 201, CMD_REFRESHDATA = 1013, CMD_AUTH = 1102,
        CMD_ACK_OK = 2000, CMD_ACK_ERROR = 2001, CMD_ACK_DATA = 2002, CMD_ACK_UNAUTH = 2005,
        CMD_PREPARE_DATA = 1500, CMD_DATA = 1501, CMD_FREE_DATA = 1502, CMD_PREPARE_BUFFER = 1503, CMD_READ_BUFFER = 1504;
    private const USHRT_MAX = 65535, TCP_MAGIC_1 = 0x5050, TCP_MAGIC_2 = 0x7d82, MAX_CHUNK = 0xFFC0;

    /** @var resource|null */
    private $sock = null;
    private int $session = 0;
    private int $reply = 0;
    private bool $connected = false;
    private array $sizes = [];

    public function __construct(private string $host, private int $port = 4370, private string $protocol = 'tcp', private int $commKey = 0, private int $timeout = 6) {}

    /* ------------------------------------------------------------ low level */

    private static function checksum(string $p): int
    {
        $sum = 0; $n = strlen($p);
        for ($i = 0; $i + 1 < $n; $i += 2) { $sum += ord($p[$i]) + (ord($p[$i + 1]) << 8); if ($sum > self::USHRT_MAX) $sum -= self::USHRT_MAX; }
        if ($n % 2) $sum += ord($p[$n - 1]);
        while ($sum > self::USHRT_MAX) $sum -= self::USHRT_MAX;
        $sum = ~$sum; while ($sum < 0) $sum += self::USHRT_MAX;
        return $sum & 0xFFFF;
    }

    private function frame(int $cmd, string $data): string
    {
        $this->reply = ($this->reply + 1) % self::USHRT_MAX;
        $buf = pack('vvvv', $cmd, 0, $this->session, $this->reply) . $data;
        $buf = pack('vvvv', $cmd, self::checksum($buf), $this->session, $this->reply) . $data;
        return $this->protocol === 'udp' ? $buf : pack('vvV', self::TCP_MAGIC_1, self::TCP_MAGIC_2, strlen($buf)) . $buf;
    }

    private function readExact(int $len): string
    {
        $out = '';
        while (strlen($out) < $len) {
            $chunk = fread($this->sock, $len - strlen($out));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->sock);
                throw new RuntimeException(!empty($meta['timed_out']) ? 'The device did not answer in time' : 'The device closed the connection');
            }
            $out .= $chunk;
        }
        return $out;
    }

    /** @return array{0:int,1:int,2:int,3:string} command, session, reply, data */
    private function recv(): array
    {
        if ($this->protocol === 'udp') {
            $d = @stream_socket_recvfrom($this->sock, 65535);
            if ($d === false || $d === '') throw new RuntimeException('The device did not answer in time');
        } else {
            $h = $this->readExact(8);
            $u = unpack('vm1/vm2/Vlen', $h);
            if ($u['m1'] !== self::TCP_MAGIC_1 || $u['m2'] !== self::TCP_MAGIC_2) throw new RuntimeException('Unexpected reply from the device (not a ZKTeco terminal on this port?)');
            $d = $this->readExact((int)$u['len']);
        }
        if (strlen($d) < 8) throw new RuntimeException('Incomplete reply from the device');
        $u = unpack('vcmd/vchk/vsession/vreply', substr($d, 0, 8));
        return [(int)$u['cmd'], (int)$u['session'], (int)$u['reply'], substr($d, 8)];
    }

    /** Send one command and return [replyCommand, data]. */
    private function cmd(int $cmd, string $data = ''): array
    {
        if (!$this->sock) throw new RuntimeException('Not connected to the device');
        if (@fwrite($this->sock, $this->frame($cmd, $data)) === false) throw new RuntimeException('Could not send to the device');
        [$rc, $sess, , $rd] = $this->recv();
        if ($cmd === self::CMD_CONNECT) $this->session = $sess;
        return [$rc, $rd];
    }

    /** CMD_AUTH key derived from the device Comm Key (same algorithm as the official SDK). */
    private function commKeyBytes(): string
    {
        $key = $this->commKey; $k = 0;
        for ($i = 0; $i < 32; $i++) $k = ($key & (1 << $i)) ? (($k << 1) | 1) : ($k << 1);
        $k = ($k + $this->session) & 0xFFFFFFFF;
        $b = array_values(unpack('C4', pack('V', $k)));
        $b = [$b[0] ^ ord('Z'), $b[1] ^ ord('K'), $b[2] ^ ord('S'), $b[3] ^ ord('O')];
        $h = array_values(unpack('v2', pack('C4', ...$b)));
        $b = array_values(unpack('C4', pack('v2', $h[1], $h[0])));
        $t = 50;
        return pack('C4', $b[0] ^ $t, $b[1] ^ $t, $t, $b[3] ^ $t);
    }

    /* ------------------------------------------------------------ session */

    public function connect(): void
    {
        $url = ($this->protocol === 'udp' ? 'udp://' : 'tcp://') . $this->host . ':' . $this->port;
        $sock = @stream_socket_client($url, $errno, $errstr, $this->timeout);
        if (!$sock) throw new RuntimeException('Cannot reach the device at ' . $this->host . ':' . $this->port . ' (' . ($errstr ?: 'connection failed') . '). Check the IP address, port, network cable and that the PC and device are on the same network.');
        stream_set_timeout($sock, $this->timeout);
        $this->sock = $sock; $this->session = 0; $this->reply = self::USHRT_MAX - 1;
        [$rc, ] = $this->cmd(self::CMD_CONNECT);
        if ($rc === self::CMD_ACK_UNAUTH) {
            [$rc, ] = $this->cmd(self::CMD_AUTH, $this->commKeyBytes());
            if ($rc !== self::CMD_ACK_OK) throw new RuntimeException('The device rejected the Comm Key (communication password). Enter the same key that is set on the device (Menu > Comm. > Security).');
        } elseif ($rc !== self::CMD_ACK_OK) {
            throw new RuntimeException('The device refused the connection (code ' . $rc . ')');
        }
        $this->connected = true;
    }

    public function disconnect(): void
    {
        if ($this->sock) {
            if ($this->connected) { try { $this->cmd(self::CMD_EXIT); } catch (Throwable $e) { /* ignore */ } }
            @fclose($this->sock);
        }
        $this->sock = null; $this->connected = false;
    }

    public function __destruct() { $this->disconnect(); }

    public function disableDevice(): void { $this->cmd(self::CMD_DISABLEDEVICE, "\0\0"); }
    public function enableDevice(): void { $this->cmd(self::CMD_ENABLEDEVICE); }

    /* ------------------------------------------------------------ info */

    public static function decodeTime(int $t): string
    {
        $s = $t % 60; $t = intdiv($t, 60); $mi = $t % 60; $t = intdiv($t, 60); $h = $t % 24; $t = intdiv($t, 24);
        $d = $t % 31 + 1; $t = intdiv($t, 31); $mo = $t % 12 + 1; $t = intdiv($t, 12);
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $t + 2000, $mo, $d, $h, $mi, $s);
    }

    public static function encodeTime(int $ts): int
    {
        $y = (int)date('Y', $ts); $mo = (int)date('n', $ts); $d = (int)date('j', $ts);
        return ((($y % 100) * 12 * 31 + (($mo - 1) * 31) + $d - 1) * 86400) + ((int)date('G', $ts) * 3600 + (int)date('i', $ts) * 60 + (int)date('s', $ts));
    }

    public function getTime(): string
    {
        [$rc, $d] = $this->cmd(self::CMD_GET_TIME);
        if ($rc !== self::CMD_ACK_OK && $rc !== self::CMD_ACK_DATA || strlen($d) < 4) throw new RuntimeException('Could not read the device clock');
        return self::decodeTime((int)unpack('V', $d)[1]);
    }

    public function getOption(string $name): string
    {
        [$rc, $d] = $this->cmd(self::CMD_OPTIONS_RRQ, $name . "\0");
        if ($rc !== self::CMD_ACK_OK && $rc !== self::CMD_ACK_DATA) return '';
        $d = rtrim($d, "\0");
        return str_contains($d, '=') ? substr($d, strpos($d, '=') + 1) : $d;
    }

    /** Capacity/usage counters: users, fingers, records, ... */
    public function getSizes(): array
    {
        if ($this->sizes) return $this->sizes;
        [$rc, $d] = $this->cmd(self::CMD_GET_FREE_SIZES);
        $o = ['users' => 0, 'fingers' => 0, 'records' => 0];
        if (($rc === self::CMD_ACK_OK || $rc === self::CMD_ACK_DATA) && strlen($d) >= 72) {
            $f = array_values(unpack('V20', substr($d, 0, 80) . str_repeat("\0", max(0, 80 - strlen($d)))));
            $o = ['users' => (int)$f[4], 'fingers' => (int)$f[6], 'records' => (int)$f[8]];
        }
        return $this->sizes = $o;
    }

    /* ------------------------------------------------------------ bulk data */

    /** Read $size bytes starting at $start from the device buffer prepared with CMD_PREPARE_BUFFER. */
    private function readChunk(int $start, int $size): string
    {
        if (@fwrite($this->sock, $this->frame(self::CMD_READ_BUFFER, pack('VV', $start, $size))) === false) throw new RuntimeException('Could not send to the device');
        $buf = '';
        for ($guard = 0; $guard < 100000; $guard++) {
            [$rc, , , $d] = $this->recv();
            if ($rc === self::CMD_PREPARE_DATA) continue;
            if ($rc === self::CMD_DATA) { $buf .= $d; if (strlen($buf) >= $size) { $this->drainAck(); return $buf; } continue; }
            if ($rc === self::CMD_ACK_DATA) return $d;
            if ($rc === self::CMD_ACK_OK) { if (strlen($buf) > 0 || $size === 0) return $buf; continue; }
            if ($rc === self::CMD_ACK_ERROR) throw new RuntimeException('The device could not provide the data');
        }
        throw new RuntimeException('The device sent an invalid data stream');
    }

    private function drainAck(): void
    {
        // after the data the device sends a final ACK_OK; read it quickly (do not fail if it never comes)
        $old = $this->timeout; stream_set_timeout($this->sock, 1);
        try { $this->recv(); } catch (Throwable $e) { /* optional */ }
        stream_set_timeout($this->sock, $old);
    }

    /** Read a whole table (attendance log, users) from the device. Returns the raw bytes, first 4 bytes = total size. */
    private function readTable(int $command): string
    {
        [$rc, $d] = $this->cmd(self::CMD_PREPARE_BUFFER, pack('CvVV', 1, $command, 0, 0));
        if ($rc === self::CMD_ACK_OK && strlen($d) >= 5) {
            $size = (int)unpack('V', substr($d, 1, 4))[1];
            $data = ''; $start = 0;
            while ($start < $size) {
                $n = min(self::MAX_CHUNK, $size - $start);
                $data .= $this->readChunk($start, $n); $start += $n;
            }
            $this->cmd(self::CMD_FREE_DATA);
            return $data;
        }
        // older firmware: ask for the table directly; the data follows in CMD_DATA packets
        if (@fwrite($this->sock, $this->frame($command, '')) === false) throw new RuntimeException('Could not send to the device');
        $buf = ''; $expect = null;
        for ($guard = 0; $guard < 100000; $guard++) {
            [$rc, , , $d] = $this->recv();
            if ($rc === self::CMD_PREPARE_DATA) { $expect = (int)unpack('V', substr($d, 0, 4))[1]; continue; }
            if ($rc === self::CMD_DATA) { $buf .= $d; continue; }
            if ($rc === self::CMD_ACK_DATA) { $buf .= $d; break; }
            if ($rc === self::CMD_ACK_OK) { if ($expect === null || strlen($buf) >= $expect) break; continue; }
            if ($rc === self::CMD_ACK_ERROR) throw new RuntimeException('The device could not provide the data');
        }
        $this->cmd(self::CMD_FREE_DATA);
        return strlen($buf) >= 4 ? $buf : '';
    }

    /**
     * All punches stored on the device.
     * @return list<array{pin:string,punched_at:string,verify:int,state:int}>
     */
    public function getAttendance(): array
    {
        $records = $this->getSizes()['records'];
        if ($records < 1) return [];
        $raw = $this->readTable(self::CMD_ATTLOG_RRQ);
        if (strlen($raw) < 4) return [];
        $total = (int)unpack('V', substr($raw, 0, 4))[1];
        $body = substr($raw, 4);
        $rs = $total > 0 ? intdiv($total, $records) : 40;
        if (!in_array($rs, [8, 16, 40], true)) $rs = (strlen($body) % 40 === 0) ? 40 : ((strlen($body) % 8 === 0) ? 8 : 16);
        $out = [];
        for ($o = 0; $o + $rs <= strlen($body); $o += $rs) {
            $r = substr($body, $o, $rs);
            if ($rs === 8) { $u = unpack('vuid/Cstate/Vts/Cpunch', $r); $pin = (string)$u['uid']; $ts = (int)$u['ts']; $verify = (int)$u['state']; $st = (int)$u['punch']; }
            elseif ($rs === 16) { $u = unpack('Vuser/Vts/Cstate/Cpunch', $r); $pin = (string)$u['user']; $ts = (int)$u['ts']; $verify = (int)$u['state']; $st = (int)$u['punch']; }
            else { $u = unpack('vuid/a24user/Cstate/Cpunch/Vts', $r); $pin = rtrim((string)$u['user'], "\0"); $ts = (int)$u['ts']; $verify = (int)$u['state']; $st = (int)$u['punch']; }
            if ($pin === '' || $ts === 0) continue;
            $out[] = ['pin' => $pin, 'punched_at' => self::decodeTime($ts), 'verify' => $verify, 'state' => $st];
        }
        return $out;
    }

    /**
     * Users stored on the device (72-byte records).
     * @return list<array{uid:int,pin:string,name:string,privilege:int,card:int}>
     */
    public function getUsers(): array
    {
        $raw = $this->readTable(self::CMD_USERTEMP_RRQ);
        if (strlen($raw) < 4) return [];
        $total = (int)unpack('V', substr($raw, 0, 4))[1]; $body = substr($raw, 4);
        $n = $this->getSizes()['users'];
        $rs = ($n > 0 && $total > 0) ? intdiv($total, $n) : 72;
        if ($rs !== 72) throw new RuntimeException('This device uses a user record format (' . $rs . ' bytes) that PRIMIS cannot write yet. Add the employee on the device itself.');
        $out = [];
        for ($o = 0; $o + 72 <= strlen($body); $o += 72) {
            $u = unpack('vuid/Cpriv/a8pw/a24name/Vcard/x/a7grp/x/a24user', substr($body, $o, 72));
            $out[] = ['uid' => (int)$u['uid'], 'pin' => rtrim((string)$u['user'], "\0"), 'name' => rtrim((string)$u['name'], "\0"), 'privilege' => (int)$u['priv'], 'card' => (int)$u['card']];
        }
        return $out;
    }

    /** Create or update one user on the device (name only; fingerprints are enrolled on the terminal itself). */
    public function setUser(int $uid, string $pin, string $name): void
    {
        $name = substr((string)(@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name), 0, 24);
        $rec = pack('vCa8a24Va1a7xa24', $uid, 0, '', $name, 0, "\0", '', $pin);
        [$rc, ] = $this->cmd(self::CMD_USER_WRQ, $rec);
        if ($rc !== self::CMD_ACK_OK) throw new RuntimeException('The device refused to save user ' . $pin);
        $this->cmd(self::CMD_REFRESHDATA);
    }
}
