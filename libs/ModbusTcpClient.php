<?php

require_once __DIR__ . '/WPMBHUB_Text.php';

// WPMBHUB_ModbusTcpClient -- gemeinsame Modbus-TCP-Grundfunktionen, portiert
// aus MeterHub (MHUB_ModbusTcpClient, DG65/NRGMeterHub) mit WPMBHUB_-Praefix
// (Verbund-Konvention 25.07.2026: globale Klassennamen kollidieren sonst,
// wenn mehrere NRG-Stack-Module im selben PHP-Prozess laufen). Funktional
// unveraendert -- dieselbe, im Solarpark-Praxiseinsatz gehaertete Logik
// (eine Verbindung je Lesezyklus statt je Anfrage, siehe MeterHub-CLAUDE.md
// "Modbus: eine Verbindung je Zyklus").

// Warum ein eigener Socket (fsockopen) und kein I/O-Instanz-Parent (Symcon-
// Review 30.10.2026)? Ehrliche Antwort: Das ist eine Entscheidung der Herkunft,
// kein harter technischer Zwang. Der Client ist eine Portierung aus MeterHub, wo
// er sich im Solarpark bewaehrt hat. Dort bestimmt das Modul selbst, wann eine
// Verbindung entsteht und endet (eine Verbindung je Lesezyklus, danach close()),
// und jede Instanz traegt ihr Ziel (Host, Port, Unit-ID) selbst -- ohne eine
// zusaetzliche I/O-Instanz je Waermepumpe, die der Nutzer anlegen muss. Das gilt
// fuer Modbus-TCP-Ziele und fuer externe RTU/TCP-Wandler. Der saubere Symcon-Weg
// mit I/O ist bereits im Schwestermodul WPModbusHubGateway umgesetzt: es haengt
// als Kind-Instanz am Symcon-ModBus-Gateway (dessen Parent wahlweise ein Client
// Socket fuer TCP oder ein Serial Port fuer RS485 ist) und nutzt dieselben
// Registerkarten. Wer lieber eine echte I/O-Instanz haben will, nimmt dieses Modul.

class WPMBHUB_ModbusTcpClient
{
    public $host;
    public $port;
    public $unitId;
    public $lastWriteReply = '';

    public function __construct($host, $port, $unitId)
    {
        $this->host   = $host;
        $this->port   = $port;
        $this->unitId = $unitId;
    }

    public function readHolding($startReg, $count)
    {
        return $this->modbusRead(0x03, $startReg, $count);
    }

    public function readInput($startReg, $count)
    {
        return $this->modbusRead(0x04, $startReg, $count);
    }

    private $sock = null;
    private $tid = 0;
    public $connects = 0;
    public $lastError = '';

    public function close(): void
    {
        if ($this->sock) {
            @fclose($this->sock);
        }
        $this->sock = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function connect(): bool
    {
        if ($this->sock) {
            return true;
        }
        $s = @fsockopen($this->host, $this->port, $errno, $errstr, 3.0);
        if ($s === false) {
            $this->lastError = 'connect';
            return false;
        }
        stream_set_timeout($s, 3);
        $this->sock = $s;
        $this->connects++;
        return true;
    }

    private function transact(string $pdu): ?string
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $reused = $this->sock !== null;
            if (!$this->connect()) {
                return null;
            }
            $resp = $this->exchange($pdu);
            if ($resp !== null) {
                $this->lastError = '';
                return $resp;
            }
            $this->close();
            if (!$reused || !in_array($this->lastError, ['write', 'eof'], true)) {
                return null;
            }
        }
        return null;
    }

    private function exchange(string $pdu): ?string
    {
        $this->tid = ($this->tid % 65535) + 1;
        $tid = $this->tid;
        $frame = pack('nnn', $tid, 0, strlen($pdu) + 1) . chr($this->unitId) . $pdu;
        if (@fwrite($this->sock, $frame) !== strlen($frame)) {
            $this->lastError = 'write';
            return null;
        }
        $deadline = microtime(true) + 3.0;
        while (true) {
            $head = $this->readExact(7, $deadline);
            if ($head === null) {
                return null;
            }
            $h = unpack('ntid/npid/nlen', $head);
            if ($h['len'] < 2 || $h['len'] > 260) {
                $this->lastError = 'frame';
                return null;
            }
            $body = $this->readExact($h['len'] - 1, $deadline);
            if ($body === null) {
                return null;
            }
            if ($h['tid'] === $tid) {
                return $body;
            }
        }
    }

    private function readExact(int $n, float $deadline): ?string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            if (microtime(true) >= $deadline) {
                $this->lastError = 'timeout';
                return null;
            }
            $chunk = @fread($this->sock, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = @stream_get_meta_data($this->sock);
                $this->lastError = !empty($meta['timed_out']) ? 'timeout' : 'eof';
                return null;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private function modbusRead($fc, $startReg, $count)
    {
        $pdu = $this->transact(pack('Cnn', $fc, $startReg, $count));
        if ($pdu === null || strlen($pdu) < 2) {
            return null;
        }
        $rfc = ord($pdu[0]);
        if ($rfc & 0x80) {
            // Ausnahmeantwort des Geraets (z. B. 0x02 = Adresse nicht vorhanden): das Geraet
            // antwortet also, nur nicht auf dieses Register.
            $this->lastError = WPMBHUB_Text::t('Modbus exception 0x%02X', ord($pdu[1]));
            return null;
        }
        if ($rfc !== $fc) {
            $this->lastError = WPMBHUB_Text::t('unexpected function code 0x%02X', $rfc);
            return null;
        }

        $byteCount = ord($pdu[1]);
        $data      = substr($pdu, 2, $byteCount);

        $regs = [];
        for ($i = 0; $i < $count && ($i * 2 + 1) < strlen($data); $i++) {
            $regs[$i] = (ord($data[$i * 2]) << 8) | ord($data[$i * 2 + 1]);
        }
        return $regs;
    }

    /**
     * Schreibt ein einzelnes Holding-Register (Function 6, Antwort ist das Echo der Anfrage).
     * true nur, wenn das Geraet Adresse und Wert unveraendert zurueckmeldet.
     */
    public function writeHolding($reg, $value): bool
    {
        $value = (int)$value & 0xFFFF;
        $pdu = $this->transact(pack('Cnn', 6, (int)$reg, $value));
        // Fuer das Schreibprotokoll: die Antwort des Geraets unveraendert, hexadezimal.
        $this->lastWriteReply = $pdu === null ? '' : strtoupper(implode(' ', str_split(bin2hex($pdu), 2)));
        if ($pdu === null || strlen($pdu) < 2) {
            return false;
        }
        $rfc = ord($pdu[0]);
        if ($rfc & 0x80) {
            $this->lastError = WPMBHUB_Text::t('Modbus exception 0x%02X', ord($pdu[1]));
            return false;
        }
        if ($rfc !== 6 || strlen($pdu) < 5) {
            $this->lastError = WPMBHUB_Text::t('unexpected function code 0x%02X', $rfc);
            return false;
        }
        $echo = unpack('nreg/nval', substr($pdu, 1, 4));
        if ($echo['reg'] !== (int)$reg || $echo['val'] !== $value) {
            $this->lastError = WPMBHUB_Text::t('the device answered with a different value');
            return false;
        }
        return true;
    }

    public function u16($regs, $offset)
    {
        return isset($regs[$offset]) ? ($regs[$offset] & 0xFFFF) : 0;
    }

    public function s16($regs, $offset)
    {
        $v = $this->u16($regs, $offset);
        return $v > 32767 ? $v - 65536 : $v;
    }

    public function u32($regs, $offset)
    {
        return (($this->u16($regs, $offset) << 16) | $this->u16($regs, $offset + 1));
    }

    public function s32($regs, $offset)
    {
        $v = $this->u32($regs, $offset);
        return $v > 2147483647 ? $v - 4294967296 : $v;
    }

    // 32-Bit-IEEE754-Float ueber 2 Register -- WORTREIHENFOLGE VERTAUSCHT
    // (Low-Word zuerst, dann High-Word), nicht big-endian wie u32()/s32().
    // Bislang nur fuer IDM (Navigatorregelung 2.0) gebraucht: deren offizielle
    // Modbus-TCP-PDF dokumentiert Reg_L (Bit 15..0) vor Reg_H (Bit 31..16).
    public function floatLE($regs, $offset)
    {
        $raw = ($this->u16($regs, $offset + 1) << 16) | $this->u16($regs, $offset);
        return unpack('G', pack('N', $raw))[1];
    }
}
