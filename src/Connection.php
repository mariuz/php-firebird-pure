<?php

declare(strict_types=1);

namespace FirebirdPure;

use FirebirdPure\Wire\Arc4;
use FirebirdPure\Wire\ChaCha;
use FirebirdPure\Wire\Channel;
use FirebirdPure\Wire\Srp;

/**
 * One attachment to a Firebird database, speaking the Firebird wire protocol
 * (versions 12 to 20, that is Firebird 2.5 and newer) over TCP.
 *
 * This is the low-level API the PDO-style and ibase-style wrappers are built on.
 * Transactions are plain integer handles.
 */
final class Connection
{
    // operations
    private const OP_CONNECT = 1;
    private const OP_ACCEPT = 3;
    private const OP_REJECT = 4;
    private const OP_RESPONSE = 9;
    private const OP_ATTACH = 19;
    private const OP_CREATE = 20;
    private const OP_DETACH = 21;
    private const OP_TRANSACTION = 29;
    private const OP_COMMIT = 30;
    private const OP_ROLLBACK = 31;
    private const OP_PREPARE2 = 51;
    private const OP_EXEC_IMMEDIATE = 64;
    private const OP_RECONNECT = 33;
    private const OP_INFO_TRANSACTION = 42;
    private const OP_GET_SEGMENT = 36;
    private const OP_PUT_SEGMENT = 37;
    private const OP_CANCEL_BLOB = 38;
    private const OP_CLOSE_BLOB = 39;
    private const OP_INFO_DATABASE = 40;
    private const OP_INFO_BLOB = 43;
    private const OP_COMMIT_RETAINING = 50;
    private const OP_OPEN_BLOB2 = 56;
    private const OP_GET_SLICE = 58;
    private const OP_PUT_SLICE = 59;
    private const OP_SLICE = 60;
    private const OP_CREATE_BLOB2 = 57;
    private const OP_DUMMY = 71;
    private const OP_DROP_DATABASE = 81;
    private const OP_ROLLBACK_RETAINING = 86;
    private const OP_CONT_AUTH = 92;
    /** Authentication plugins this driver implements */
    private const AUTH_PLUGINS = ['Srp256', 'Srp', 'Legacy_Auth'];
    private const OP_PING = 93;
    private const OP_ACCEPT_DATA = 94;
    private const OP_CRYPT = 96;
    private const OP_COND_ACCEPT = 98;
    private const OP_INLINE_BLOB = 114;
    private const OP_CRYPT_KEY_CALLBACK = 97;
    private const OP_CANCEL = 91;
    private const OP_QUE_EVENTS = 48;
    private const OP_CANCEL_EVENTS = 49;
    private const OP_EVENT = 52;
    private const OP_CONNECT_REQUEST = 53;
    private const OP_ABORT_AUX_CONNECTION = 95;
    private const OP_SERVICE_ATTACH = 82;
    private const OP_SERVICE_DETACH = 83;
    private const OP_SERVICE_INFO = 84;
    private const OP_SERVICE_START = 85;
    private const OP_EXIT = 2;
    private const OP_DISCONNECT = 6;

    /** Kinds for cancel(): stop the running statement; allow, refuse cancelling; close the connection. */
    public const CANCEL_DISABLE = 1;
    public const CANCEL_ENABLE = 2;
    public const CANCEL_RAISE = 3;
    public const CANCEL_ABORT = 4;

    private const CNCT_USER = 1;
    private const CNCT_HOST = 4;
    private const CNCT_USER_VERIFICATION = 6;
    private const CNCT_SPECIFIC_DATA = 7;
    private const CNCT_PLUGIN_NAME = 8;
    private const CNCT_LOGIN = 9;
    private const CNCT_PLUGIN_LIST = 10;
    private const CNCT_CLIENT_CRYPT = 11;

    private const DPB_PAGE_SIZE = 4;
    private const DPB_FORCE_WRITE = 24;
    private const DPB_USER_NAME = 28;
    private const DPB_PASSWORD_ENC = 30;
    private const DPB_LC_CTYPE = 48;
    private const DPB_OVERWRITE = 54;
    private const DPB_SQL_ROLE_NAME = 60;
    private const DPB_SQL_DIALECT = 63;
    private const DPB_SET_DB_CHARSET = 68;
    private const DPB_PROCESS_ID = 71;
    private const DPB_PROCESS_NAME = 74;
    private const DPB_SPECIFIC_AUTH_DATA = 84;
    private const DPB_AUTH_PLUGIN_LIST = 85;
    private const DPB_AUTH_PLUGIN_NAME = 86;
    private const DPB_SESSION_TIME_ZONE = 91;
    private const DPB_SET_BIND = 93;
    private const DPB_SEARCH_PATH = 105;

    public const TPB_VERSION3 = 3;
    public const TPB_CONSISTENCY = 1;
    public const TPB_CONCURRENCY = 2;
    public const TPB_WAIT = 6;
    public const TPB_NOWAIT = 7;
    public const TPB_READ = 8;
    public const TPB_WRITE = 9;
    public const TPB_READ_COMMITTED = 15;
    public const TPB_REC_VERSION = 17;
    public const TPB_NO_REC_VERSION = 18;
    public const TPB_LOCK_TIMEOUT = 21;

    /** Largest segment sent in one op_put_segment, and asked for in one op_get_segment */
    private const BLOB_SEGMENT = 65535;

    /** @internal */
    public Channel $ch;
    /** Protocol version the server accepted (10 to 20; 12 is Firebird 2.5, 10 and 11 Firebird 2.0 and 2.1) */
    public int $protocol = 0;
    /**
     * Whether the server accepted lazy send (protocol 11 and later), with which a request can name the object
     * opened by the request sent just before it, so that both travel together
     *
     * @internal
     */
    public bool $lazySend = true;
    /**
     * The database as fbclient would name it in a connection string, "host:path" or "host/port:path";
     * DistributedTransaction stores it in the description of a two-phase commit, as fbclient does.
     */
    public string $name = '';
    /** Name of the wire encryption plugin in use, or null */
    public ?string $cryptPlugin = null;
    /** Name of the authentication plugin used */
    public string $authPlugin = '';
    /** Connection character set as given to the server */
    public string $charset;
    /** Bytes per character of the connection character set */
    public int $charsetWidth = 1;

    /**
     * Replies the server still owes for requests whose result nobody waits for
     * (freeing a statement, closing a BLOB). They are read and dropped before the
     * next reply that matters.
     *
     * @internal
     */
    public int $lazy = 0;

    private string $host;
    private int $port;
    private float $ioTimeout;
    /** the second connection, on which the server sends event notifications; opened by the first listen() */
    private ?Channel $aux = null;
    private int $lastEventId = 0;
    /**
     * @internal event notifications read and not handed out yet: request id => event parameter block with the counts
     * @var array<int,string>
     */
    public array $eventNotices = [];

    /** true: attached to the service manager instead of a database, see Service */
    private bool $service = false;
    private int $dbHandle = -1;
    /** @var array{0:Srp,1:string,2:string}|null SRP state, login and password, when the login is finished during op_attach */
    private ?array $attachAuth = null;
    /** The login data of a one-step plugin goes with op_attach */
    private bool $authInDpb = false;
    /** Protocol 12 (Firebird 2.5): the password hash, sent in the DPB or SPB as isc_dpb_password_enc */
    private ?string $oldAuth = null;
    /** Authentication plugins offered to the server */
    private string $pluginList = 'Srp256,Srp';
    /** The password, kept until the login is complete, for Legacy_Auth when the server switches to it */
    private ?string $loginPassword = null;
    private ?string $serverVersion = null;
    /** @var array<int,string>|null */
    private static ?array $messages = null;
    /** True when the server agreed to wire compression */
    public bool $compressed = false;
    /** @var string|\Closure(string,int):string|null the key of an encrypted database, or what computes it */
    private string|\Closure|null $cryptKey = null;
    /** BLOBs up to this size (at most 65535 bytes, segment headers included) come along with the rows; 0: never */
    public int $inlineBlobSize = 65535;
    /**
     * BLOBs the server sent ahead of the row it is about to send: raw id => content.
     *
     * @internal
     * @var array<string,string>
     */
    public array $inlineBlobs = [];

    /**
     * Connect and attach to (or create) a database.
     *
     * Options:
     *  - host (default "localhost"), port (default 3050), database (path or alias on the server)
     *  - user, password, role
     *  - charset (default "UTF8")
     *  - wireCrypt: true (default: encrypt when the server offers a plugin we have; the session is in
     *    clear when it does not, see $cryptPlugin), "required" (fail when it does not), false (never)
     *  - cryptPlugin: force "ChaCha64", "ChaCha" or "Arc4"; fails when the server does not offer it
     *  - wireCompression: true to ask for zlib compression (default false; needs ext-zlib). See $compressed
     *  - inlineBlobSize: largest BLOB the server may send along with a row (default and maximum 65535 bytes,
     *    0 to switch it off); needs protocol 19
     *  - maxProtocol: highest protocol version to offer, 10 to 20 (default). Protocols 10 to 12 (Firebird 2.0 to
     *    2.5) are always offered too, up to maxProtocol; with them the login is Legacy_Auth, which has to be in
     *    authPlugin
     *  - authPlugin: "Srp256" (default), "Srp" or "Legacy_Auth", or a list such as "Srp256,Srp,Legacy_Auth": the
     *    first is tried first, the server may choose any other of the list. One Srp name alone offers Srp256 and Srp
     *  - timeout: seconds for connecting and for every read (default: none)
     *  - statementTimeout: milliseconds any statement may run before the server stops it (Firebird 4+),
     *    see setStatementTimeout(); Statement::$timeout sets it for one statement
     *  - idleTimeout: seconds without a request after which the server ends the connection (Firebird 4+),
     *    see setIdleTimeout()
     *  - create: true to create the database instead of attaching; pageSize (default 8192); databaseCharset, the
     *    default character set of the new database (default: charset; '' leaves it to the server: NONE)
     *  - timeZone: session time zone (Firebird 4+)
     *  - cryptKey: for an encrypted database whose key the server asks the client for: the key as a string, or a
     *    callable(string $data, int $maxLength): string that is given what the server's plugin sends and returns the
     *    answer. Without it the answer is empty, as with fbclient when no callback is set
     *  - nativeTypes: false (default) asks a Firebird 4+ server to send DECFLOAT as VARCHAR and the
     *    WITH TIME ZONE types together with their offset; true leaves them as they are (DECFLOAT then
     *    comes as raw bytes, and local times are computed with PHP's time zone database)
     *
     * @param array<string,mixed> $options
     */
    public function __construct(array $options)
    {
        $host = (string) ($options['host'] ?? 'localhost');
        $port = (int) ($options['port'] ?? 3050);
        $database = (string) ($options['database'] ?? '');
        $this->name = $host . ($port !== 3050 ? "/$port" : '') . ':' . $database;
        $user = (string) ($options['user'] ?? '');
        $password = (string) ($options['password'] ?? '');
        $this->charset = strtoupper((string) ($options['charset'] ?? 'UTF8')) ?: 'NONE';
        $this->charsetWidth = self::charsetWidthByName($this->charset);
        $wireCrypt = (bool) ($options['wireCrypt'] ?? true);
        $forcePlugin = $options['cryptPlugin'] ?? null;
        if (!$wireCrypt && $forcePlugin !== null) {
            throw new \InvalidArgumentException('cryptPlugin makes no sense with wireCrypt switched off');
        }
        $plugins = preg_split('/[\s,;]+/', (string) ($options['authPlugin'] ?? 'Srp256'), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($plugins as $p) {
            if (!\in_array($p, self::AUTH_PLUGINS, true)) {
                throw new \InvalidArgumentException("Unsupported authentication plugin '$p' (Srp256, Srp and Legacy_Auth are implemented)");
            }
        }
        if (!$plugins) {
            throw new \InvalidArgumentException('No authentication plugin given');
        }
        $authPlugin = $plugins[0];
        $this->pluginList = \count($plugins) === 1 && $authPlugin !== 'Legacy_Auth' ? 'Srp256,Srp' : implode(',', array_unique($plugins));
        if ($database === '') {
            throw new \InvalidArgumentException('No database given');
        }

        $this->inlineBlobSize = max(0, min(65535, (int) ($options['inlineBlobSize'] ?? 65535)));
        $maxProtocol = (int) ($options['maxProtocol'] ?? 20);
        if ($maxProtocol < 10 || $maxProtocol > 20) {
            throw new \InvalidArgumentException('maxProtocol must be between 10 and 20');
        }
        $compress = !empty($options['wireCompression']);
        if ($compress && !\function_exists('inflate_init')) {
            throw new \RuntimeException('Wire compression needs the zlib extension');
        }

        $key = $options['cryptKey'] ?? null;
        if ($key !== null && !\is_string($key) && !\is_callable($key)) {
            throw new \InvalidArgumentException('cryptKey must be a string or a callable');
        }
        $this->cryptKey = \is_callable($key) ? \Closure::fromCallable($key) : $key;
        $this->host = $host;
        $this->port = $port;
        $this->ioTimeout = (float) ($options['timeout'] ?? 0);
        $this->ch = new Channel($host, $port, $this->ioTimeout);
        try {
            $authData = $this->handshake($database, $user, $password, $authPlugin, $wireCrypt, $forcePlugin, $maxProtocol, $compress);
            // checked before anything but the login has been sent
            if ($this->cryptPlugin === null && ($forcePlugin !== null || ($options['wireCrypt'] ?? null) === 'required')) {
                throw new FirebirdException('Wire encryption was required, but the server does not offer it', [335545064], -902, '28000');
            }
            if (!empty($options['service'])) {
                $this->service = true;
                $this->attachService($database, $user, $authData, (string) ($options['role'] ?? ''));
                return;
            }
            $this->attach($database, $user, $authData, $options);
            if (!empty($options['statementTimeout'])) {
                $this->setStatementTimeout((int) $options['statementTimeout']);
            }
            if (!empty($options['idleTimeout'])) {
                $this->setIdleTimeout((int) $options['idleTimeout']);
            }
        } catch (\Throwable $e) {
            $this->ch->close();
            throw $e;
        }
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (\Throwable $e) {
        }
    }

    // ------------------------------------------------------------------ connect

    private static function xdrBytes(string $s): string
    {
        $n = \strlen($s);
        return pack('N', $n) . $s . str_repeat("\0", (4 - $n) & 3);
    }

    private function handshake(string $database, string $user, string $password, string $authPlugin, bool $wireCrypt, ?string $forcePlugin, int $maxProtocol, bool $compress): ?string
    {
        $ch = $this->ch;
        // not made when only Legacy_Auth is offered: it needs gmp or bcmath, and the login does not
        $srp = $this->pluginList === 'Legacy_Auth' ? null : new Srp();
        $pluginList = $this->pluginList;
        $this->loginPassword = $password;

        $param = static fn (int $k, string $v): string => \chr($k) . \chr(\strlen($v)) . $v;
        $specific = $authPlugin === 'Legacy_Auth' ? self::legacyHash($password) : $srp->publicKeyHex();
        $uid = $param(self::CNCT_LOGIN, $user)
            . $param(self::CNCT_PLUGIN_NAME, $authPlugin)
            . $param(self::CNCT_PLUGIN_LIST, $pluginList);
        $i = 0;
        foreach (str_split($specific, 254) as $part) {
            $uid .= \chr(self::CNCT_SPECIFIC_DATA) . \chr(\strlen($part) + 1) . \chr($i++) . $part;
        }
        $uid .= $param(self::CNCT_CLIENT_CRYPT, $wireCrypt ? "\x01\0\0\0" : "\0\0\0\0")
            . $param(self::CNCT_USER, substr((string) (getenv('USER') ?: getenv('USERNAME') ?: 'php'), 0, 255))
            . $param(self::CNCT_HOST, substr((string) (gethostname() ?: 'localhost'), 0, 255))
            . $param(self::CNCT_USER_VERIFICATION, '');

        // 10 to 12: Firebird 2.0 to 2.5, which know neither compression nor the plugins
        $versions = range(10, $maxProtocol);
        $packet = pack('N4', self::OP_CONNECT, self::OP_ATTACH, 3, 1)
            . self::xdrBytes($database)
            . pack('N', \count($versions))
            . self::xdrBytes($uid);
        foreach ($versions as $w => $v) {
            // version, architecture (generic), minimum type, maximum type (5: lazy send, from protocol 11 on;
            // 3: batch send; 0x100: compression), weight
            $type = $v < 11 ? 3 : ($compress && $v >= 13 ? 0x105 : 5);
            // 10 is the protocol of InterBase 6, without the flag (0xFFFF8000, a negative short) that marks the Firebird ones
            $packet .= ($v < 11 ? pack('N', $v) : "\xFF\xFF" . pack('n', 0x8000 | $v)) . pack('N4', 1, 0, $type, ($w + 1) * 2);
        }
        $ch->write($packet);

        do {
            $op = $ch->readInt();
        } while ($op === self::OP_DUMMY);
        if ($op === self::OP_REJECT) {
            throw new FirebirdException('Connection rejected by remote interface', [335544421], -923, '08004');
        }
        if ($op === self::OP_RESPONSE) {
            $this->parseResponse();
            throw new FirebirdException('Unexpected reply to op_connect');
        }
        if ($op !== self::OP_ACCEPT && $op !== self::OP_ACCEPT_DATA && $op !== self::OP_COND_ACCEPT) {
            throw new FirebirdException("Unexpected reply to op_connect: operation $op");
        }
        $this->protocol = $ch->readInt() & 0xFF;
        $ch->readInt(); // architecture
        $acceptType = $ch->readInt();
        $this->lazySend = ($acceptType & 0xFF) >= 5;
        if ($op === self::OP_ACCEPT && $this->protocol < 13) {
            // Firebird 2.5 and older: no plugins; the hash of the password goes with the attach
            if (!\in_array('Legacy_Auth', explode(',', $pluginList), true)) {
                throw new FirebirdException(
                    'The server is Firebird 2.5 or older, which only knows Legacy_Auth; add it to authPlugin, for example "Srp256,Legacy_Auth"',
                    [335545106],
                    -902,
                    '28000'
                );
            }
            $this->authPlugin = 'Legacy_Auth';
            $this->oldAuth = self::legacyHash($password);
            return null;
        }
        if ($op === self::OP_ACCEPT) {
            throw new FirebirdException('The server did not start SRP authentication (protocol ' . $this->protocol . ')');
        }

        $data = $ch->readBuffer();
        $plugin = $ch->readBuffer();
        $isAuthenticated = $ch->readInt();
        $ch->readBuffer(); // keys
        if ($acceptType & 0x100) {
            // everything after this packet is compressed, in both directions
            $ch->startCompression();
            $this->compressed = true;
        }

        $authData = '';
        $sessionKey = '';
        if ($isAuthenticated === 0) {
            if (!\in_array($plugin, explode(',', $pluginList), true)) {
                throw new FirebirdException(
                    "The server asks for authentication plugin '$plugin'; this connection offers $pluginList",
                    [335545106],
                    -902,
                    '28000'
                );
            }
            if (\strlen($user) > 2 && $user[0] === '"' && substr($user, -1) === '"') {
                $login = str_replace('""', '"', substr($user, 1, -1));
            } else {
                $login = strtoupper($user);
            }
            if ($plugin === 'Legacy_Auth') {
                // one step: the hash of the password. Without a session key there is no wire encryption.
                $this->authPlugin = $plugin;
                $authData = self::legacyHash($password);
                if ($op === self::OP_ACCEPT_DATA) {
                    // the login is completed by op_attach
                    $this->authInDpb = true;
                    return $authData;
                }
                $data = 'x'; // nothing more to ask for: the hash goes with op_cont_auth below
            }
            if ($data === '' && $op === self::OP_ACCEPT_DATA) {
                // another plugin than the one we started with, and no encryption: the login continues in op_attach
                $this->authPlugin = $plugin;
                $this->attachAuth = [$srp, $login, $password];
                return $srp->publicKeyHex();
            }
            if ($data === '') {
                // the server chose another plugin than the one we started with
                $ch->write(pack('N', self::OP_CONT_AUTH)
                    . self::xdrBytes($srp->publicKeyHex()) . self::xdrBytes($plugin)
                    . self::xdrBytes($pluginList) . self::xdrBytes(''));
                $op2 = $ch->readInt();
                if ($op2 === self::OP_RESPONSE) {
                    $this->parseResponse();
                }
                if ($op2 !== self::OP_CONT_AUTH) {
                    throw new FirebirdException("Unexpected reply during authentication: operation $op2");
                }
                $data = $ch->readBuffer();
                $plugin2 = $ch->readBuffer();
                $ch->readBuffer();
                $ch->readBuffer();
                if ($plugin2 === 'Legacy_Auth' && \in_array($plugin2, explode(',', $pluginList), true)) {
                    // the Srp login failed and the server goes on with Legacy_Auth
                    $plugin = $plugin2;
                    $authData = self::legacyHash($password);
                    $data = 'x';
                }
            }
            if ($data === '') {
                throw new FirebirdException('Your user name and password are not defined. Ask your database administrator to set up a Firebird login.', [335544472], -902, '28000');
            }
            if ($plugin !== 'Legacy_Auth') {
                [$proof, $sessionKey] = $srp->proof($login, $password, $data, $plugin === 'Srp256' ? 'sha256' : 'sha1');
                $authData = bin2hex($proof);
            }
        }
        // when the login was complete with op_connect the server names no plugin: it was the first one
        $this->authPlugin = $plugin !== '' ? $plugin : $authPlugin;

        if ($op === self::OP_COND_ACCEPT) {
            $ch->write(pack('N', self::OP_CONT_AUTH)
                . self::xdrBytes($authData) . self::xdrBytes($plugin)
                . self::xdrBytes($pluginList) . self::xdrBytes(''));
            $op2 = $this->legacyFallback($ch->readInt());
            if ($op2 !== self::OP_RESPONSE) {
                throw new FirebirdException('Your user name and password are not defined. Ask your database administrator to set up a Firebird login.', [335544472], -902, '28000');
            }
            [, , $buf] = $this->parseResponse();
            if ($wireCrypt && $sessionKey !== '') {
                [$name, $nonce] = self::chooseCrypt($buf, $forcePlugin);
                if ($name !== null) {
                    // op_crypt itself goes out in clear; everything after it is encrypted
                    $ch->write(pack('N', self::OP_CRYPT) . self::xdrBytes($name) . self::xdrBytes('Symmetric'));
                    $ch->flush();
                    if ($name === 'Arc4') {
                        $ch->setCiphers(new Arc4($sessionKey), new Arc4($sessionKey));
                    } else {
                        $key = hash('sha256', $sessionKey, true);
                        $ch->setCiphers(new ChaCha($key, $nonce), new ChaCha($key, $nonce));
                    }
                    $this->cryptPlugin = $name;
                    $this->response();
                    return null;
                }
            }
        }
        return $authData === '' ? null : $authData;
    }

    /** @return array{0:?string,1:?string} plugin name and its nonce */
    private static function chooseCrypt(string $buf, ?string $force): array
    {
        $plugins = [];
        $nonces = [];
        $n = \strlen($buf);
        for ($i = 0; $i + 2 <= $n;) {
            $tag = \ord($buf[$i]);
            $ln = \ord($buf[$i + 1]);
            $v = substr($buf, $i + 2, $ln);
            $i += 2 + $ln;
            if ($tag === 1) {
                $plugins = preg_split('/[\s,;]+/', trim($v), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            } elseif ($tag === 3) {
                $z = strpos($v, "\0");
                if ($z !== false) {
                    $nonces[substr($v, 0, $z)] = substr($v, $z + 1);
                }
            }
        }
        $haveOpenssl = \function_exists('openssl_encrypt');
        foreach ($force !== null ? [$force] : ['ChaCha64', 'ChaCha', 'Arc4'] as $name) {
            if (!\in_array($name, $plugins, true)) {
                continue;
            }
            if ($name === 'Arc4') {
                return [$name, null];
            }
            if ($haveOpenssl && isset($nonces[$name])) {
                return [$name, $nonces[$name]];
            }
        }
        if ($force !== null) {
            throw new FirebirdException("The server does not offer wire encryption plugin '$force' (it offers: " . implode(', ', $plugins) . ')');
        }
        return [null, null];
    }

    /** @param array<string,mixed> $options */
    private function attach(string $database, string $user, ?string $authData, array $options): void
    {
        // version 2 parameter block: 4-byte lengths, needed for the public key; otherwise the usual version 1
        $wide = $this->attachAuth !== null;
        $item = static function (int $k, string $v) use ($wide): string {
            if ($wide) {
                return \chr($k) . pack('V', \strlen($v)) . $v;
            }
            if (\strlen($v) > 255) {
                throw new \InvalidArgumentException('A connection parameter is longer than 255 bytes');
            }
            return \chr($k) . \chr(\strlen($v)) . $v;
        };
        $create = !empty($options['create']);
        $dpb = $wide ? "\x02" : "\x01";
        $dbCharset = (string) ($options['databaseCharset'] ?? $this->charset);
        if ($create && $dbCharset !== '') {
            $dpb .= $item(self::DPB_SET_DB_CHARSET, $dbCharset);
        }
        $dpb .= $item(self::DPB_LC_CTYPE, $this->charset) . $item(self::DPB_USER_NAME, $user);
        if ($this->oldAuth !== null) {
            $dpb .= $item(self::DPB_PASSWORD_ENC, $this->oldAuth);
        }
        if (($options['role'] ?? '') !== '') {
            $dpb .= $item(self::DPB_SQL_ROLE_NAME, (string) $options['role']);
        }
        if ($this->protocol >= 11) {
            // new in Firebird 2.1
            $dpb .= $item(self::DPB_PROCESS_ID, pack('V', getmypid() ?: 0))
                . $item(self::DPB_PROCESS_NAME, substr((string) ($_SERVER['argv'][0] ?? \PHP_SAPI), -255));
        }
        if ($authData !== null) {
            $dpb .= $item(self::DPB_SPECIFIC_AUTH_DATA, $authData);
        }
        if ($this->attachAuth !== null || $this->authInDpb) {
            $dpb .= $item(self::DPB_AUTH_PLUGIN_NAME, $this->authPlugin) . $item(self::DPB_AUTH_PLUGIN_LIST, $this->pluginList);
        }
        if ($this->protocol >= 16) {
            if (($options['timeZone'] ?? '') !== '') {
                $dpb .= $item(self::DPB_SESSION_TIME_ZONE, (string) $options['timeZone']);
            }
            if (empty($options['nativeTypes'])) {
                $dpb .= $item(self::DPB_SET_BIND, 'decfloat to varchar;time zone to extended');
            }
        }
        if (($options['searchPath'] ?? '') !== '') {
            // Firebird 6: the schemas that unqualified names are looked up in, like SET SEARCH_PATH TO
            $dpb .= $item(self::DPB_SEARCH_PATH, (string) $options['searchPath']);
        }
        if ($create) {
            $dpb .= $item(self::DPB_SQL_DIALECT, pack('V', 3))
                . $item(self::DPB_FORCE_WRITE, pack('V', 1))
                . $item(self::DPB_OVERWRITE, pack('V', 0))
                . $item(self::DPB_PAGE_SIZE, pack('V', (int) ($options['pageSize'] ?? 8192)));
        }
        $this->ch->write(pack('N2', $create ? self::OP_CREATE : self::OP_ATTACH, 0)
            . self::xdrBytes($database) . self::xdrBytes($dpb));
        $this->finishAttach();
    }

    private function attachService(string $name, string $user, ?string $authData, string $role): void
    {
        // version 3 has 4-byte lengths, needed for the public key; the usual one starts with its version twice
        $wide = $this->attachAuth !== null;
        $item = static function (int $k, string $v) use ($wide): string {
            if (!$wide && \strlen($v) > 255) {
                throw new \InvalidArgumentException('A connection parameter is longer than 255 bytes');
            }
            return \chr($k) . ($wide ? pack('V', \strlen($v)) : \chr(\strlen($v))) . $v;
        };
        // user name, process id, process name, "text is UTF-8", role, login data, plugin name and list
        $spb = ($wide ? "\x03" : "\x02\x02") . $item(self::DPB_USER_NAME, $user)
            . ($this->oldAuth !== null ? $item(self::DPB_PASSWORD_ENC, $this->oldAuth) : '')
            . $item(110, pack('V', getmypid() ?: 0))
            . $item(112, substr((string) ($_SERVER['argv'][0] ?? \PHP_SAPI), -255))
            . $item(118, '')
            . ($role !== '' ? $item(self::DPB_SQL_ROLE_NAME, $role) : '')
            . ($authData !== null ? $item(111, $authData) : '');
        if ($wide || $this->authInDpb) {
            $spb .= $item(116, $this->authPlugin) . $item(117, $this->pluginList);
        }
        $this->ch->write(pack('N2', self::OP_SERVICE_ATTACH, 0) . self::xdrBytes($name) . self::xdrBytes($spb));
        $this->finishAttach();
    }

    /** Finish the login, when it goes on during the attach, and read the handle. */
    private function finishAttach(): void
    {
        if ($this->attachAuth !== null) {
            [$srp, $login, $password] = $this->attachAuth;
            $this->attachAuth = null;
            $op = $this->nextOp();
            if ($op === self::OP_RESPONSE) {
                $this->parseResponse(); // throws the server's error
            }
            if ($op !== self::OP_CONT_AUTH) {
                throw new FirebirdException("Unexpected reply during authentication: operation $op");
            }
            $data = $this->ch->readBuffer();
            $plugin = $this->ch->readBuffer();
            $this->ch->readBuffer(); // plugin list
            $this->ch->readBuffer(); // keys
            if ($plugin === 'Legacy_Auth' && \in_array($plugin, explode(',', $this->pluginList), true)) {
                $this->authPlugin = $plugin;
                $answer = self::legacyHash($password);
            } else {
                if ($data === '') {
                    throw new FirebirdException('Your user name and password are not defined. Ask your database administrator to set up a Firebird login.', [335544472], -902, '28000');
                }
                [$proof] = $srp->proof($login, $password, $data, $this->authPlugin === 'Srp256' ? 'sha256' : 'sha1');
                $answer = bin2hex($proof);
            }
            $this->ch->write(pack('N', self::OP_CONT_AUTH) . self::xdrBytes($answer)
                . self::xdrBytes($this->authPlugin) . self::xdrBytes($this->pluginList) . self::xdrBytes(''));
        }
        try {
            // the server may switch to Legacy_Auth when the Srp login failed
            $op = $this->legacyFallback($this->nextOp());
            if ($op !== self::OP_RESPONSE) {
                $this->ch->close();
                throw new FirebirdException("Protocol error: expected a response, got operation $op");
            }
            [$this->dbHandle] = $this->parseResponse();
        } finally {
            $this->authInDpb = false;
            $this->oldAuth = null;
            $this->loginPassword = null;
        }
    }

    /**
     * Legacy_Auth sends the traditional DES crypt() of the password with the salt "9z", without the salt,
     * as fbclient does. Only the first 8 characters of the password count.
     */
    private static function legacyHash(string $password): string
    {
        return substr(crypt($password, '9z'), 2);
    }

    /**
     * When Srp fails and the connection offers Legacy_Auth, the server may switch to it with op_cont_auth:
     * answer with the hash and return the operation that follows.
     */
    private function legacyFallback(int $op): int
    {
        if ($op !== self::OP_CONT_AUTH || !\in_array('Legacy_Auth', explode(',', $this->pluginList), true)) {
            return $op;
        }
        $this->ch->readBuffer(); // data
        $plugin = $this->ch->readBuffer();
        $this->ch->readBuffer(); // plugin list
        $this->ch->readBuffer(); // keys
        if ($plugin !== 'Legacy_Auth') {
            throw new FirebirdException("Unexpected reply during authentication: plugin $plugin");
        }
        $this->authPlugin = $plugin;
        $this->ch->write(pack('N', self::OP_CONT_AUTH) . self::xdrBytes(self::legacyHash((string) $this->loginPassword))
            . self::xdrBytes($plugin) . self::xdrBytes($this->pluginList) . self::xdrBytes(''));
        return $this->ch->readInt();
    }

    private static function charsetWidthByName(string $name): int
    {
        switch ($name) {
            case 'UTF8':
            case 'GB18030':
                return 4;
            case 'UNICODE_FSS':
                return 3;
            case 'SJIS_0208':
            case 'EUCJ_0208':
            case 'KSC_5601':
            case 'BIG_5':
            case 'GB_2312':
            case 'GBK':
            case 'CP943C':
                return 2;
        }
        return 1;
    }

    /** Bytes per character of a character set id (the low byte of a text column's sub type). */
    public static function charsetWidthById(int $id): int
    {
        switch ($id & 0xFF) {
            case 4:  // UTF8
            case 69: // GB18030
                return 4;
            case 3:  // UNICODE_FSS
                return 3;
            case 5:  // SJIS_0208
            case 6:  // EUCJ_0208
            case 44: // KSC_5601
            case 56: // BIG_5
            case 57: // GB_2312
            case 67: // GBK
            case 68: // CP943C
                return 2;
        }
        return 1;
    }

    /** The ids of the multi-byte character sets by name. */
    private const MULTIBYTE_IDS = [
        'UNICODE_FSS' => 3, 'UTF8' => 4, 'SJIS_0208' => 5, 'EUCJ_0208' => 6, 'KSC_5601' => 44, 'BIG_5' => 56,
        'GB_2312' => 57, 'GBK' => 67, 'CP943C' => 68, 'GB18030' => 69,
    ];

    /** The number of characters in a string of a character set, given by id (or by name). */
    public static function charCount(string $v, int|string $charset): int
    {
        $id = \is_string($charset) ? (self::MULTIBYTE_IDS[$charset] ?? 0) : $charset & 0xFF;
        switch ($id) {
            case 3:
            case 4:
                // bytes that are not UTF-8 continuation bytes
                return \strlen(preg_replace('/[\x80-\xBF]+/', '', $v) ?? $v);
            case 5:  // SJIS_0208
            case 68: // CP943C
                $re = '/[\x81-\x9F\xE0-\xFC][\x00-\xFF]|[\x00-\xFF]/s';
                break;
            case 6:  // EUCJ_0208
                $re = '/\x8F[\x00-\xFF]{2}|[\x8E\xA1-\xFE][\x00-\xFF]|[\x00-\xFF]/s';
                break;
            case 69: // GB18030: two or four bytes
                $re = '/[\x81-\xFE][\x30-\x39][\x81-\xFE][\x30-\x39]|[\x81-\xFE][\x00-\xFF]|[\x00-\xFF]/s';
                break;
            case 44: // KSC_5601
            case 56: // BIG_5
            case 57: // GB_2312
            case 67: // GBK
                $re = '/[\x81-\xFE][\x00-\xFF]|[\x00-\xFF]/s';
                break;
            default:
                return \strlen($v);
        }
        return (int) preg_match_all($re, $v);
    }

    /** @var string[]|null */
    private static ?array $zones = null;

    /** The name of a Firebird time zone id: a region name, or an offset such as "+02:00". */
    public static function timeZoneName(int $id): string
    {
        if ($id <= 2878) {
            $m = $id - 1439;
            return sprintf('%s%02d:%02d', $m < 0 ? '-' : '+', intdiv(abs($m), 60), abs($m) % 60);
        }
        self::$zones ??= require __DIR__ . '/Wire/timezones.php';
        return self::$zones[65535 - $id] ?? "TZ#$id";
    }

    // ------------------------------------------------------------------ replies

    /**
     * The next operation code that is not a keep-alive and not an owed reply.
     *
     * @internal
     */
    /** The server's database encryption plugin asks for the key: answer with the cryptKey option. */
    private function answerKeyCallback(): void
    {
        $ch = $this->ch;
        $data = $ch->readBuffer();
        // the size of the answer the plugin expects: sent from protocol 14 on, and during the handshake
        $withLength = $this->protocol >= 14 || $this->protocol === 0;
        $max = $withLength ? (int) $ch->readInt() : 0;
        if ($max > 0x7FFFFFFF) {
            $max -= 0x100000000; // a negative short
        }
        if ($max <= 0) {
            $max = 1;
        }
        $key = $this->cryptKey;
        $answer = $key instanceof \Closure ? (string) $key($data, $max) : (string) $key;
        $ch->write(pack('N', self::OP_CRYPT_KEY_CALLBACK) . self::xdrBytes(substr($answer, 0, $max)) . ($withLength ? pack('N', 0) : ''));
        $ch->flush();
    }

    public function nextOp(): int
    {
        $ch = $this->ch;
        while (true) {
            $op = $ch->readInt();
            if ($op === self::OP_DUMMY) {
                continue;
            }
            if ($op === self::OP_INLINE_BLOB) {
                $ch->readInt(); // transaction
                $id = $ch->readBytes(8);
                $ch->readBuffer(); // the reply to isc_blob_info
                $this->inlineBlobs[$id] = self::joinSegments($ch->readBuffer());
                continue;
            }
            if ($op === self::OP_CRYPT_KEY_CALLBACK) {
                $this->answerKeyCallback();
                continue;
            }
            if ($op === self::OP_RESPONSE && $this->lazy > 0) {
                $this->lazy--;
                try {
                    $this->parseResponse();
                } catch (FirebirdException $e) {
                    // nobody waits for this one
                }
                continue;
            }
            return $op;
        }
    }

    /**
     * Read a generic reply.
     *
     * @internal
     * @return array{0:int,1:string,2:string} object handle, 8-byte object id, data buffer
     */
    public function response(): array
    {
        $op = $this->nextOp();
        if ($op !== self::OP_RESPONSE) {
            $this->ch->close();
            throw new FirebirdException("Protocol error: expected a response, got operation $op");
        }
        return $this->parseResponse();
    }

    /**
     * Parse the body of an op_response; throws when its status vector holds an error.
     *
     * @internal
     * @return array{0:int,1:string,2:string}
     */
    public function parseResponse(): array
    {
        $ch = $this->ch;
        if ($ch->pos + 16 > \strlen($ch->buf)) {
            $ch->fill(16);
        }
        $handle = unpack('N', $ch->buf, $ch->pos)[1];
        $oid = substr($ch->buf, $ch->pos + 4, 8);
        $len = unpack('N', $ch->buf, $ch->pos + 12)[1];
        $ch->pos += 16;
        $buf = $len > 0 ? $ch->readBytes($len) : '';

        // status vector
        $arg = $ch->readInt();
        if ($arg === 1) {
            // fast path: isc_arg_gds, 0, isc_arg_end
            $code = $ch->readInt();
            $arg = $ch->readInt();
            if ($code === 0 && $arg === 0) {
                return [$handle, $oid, $buf];
            }
            return $this->parseStatus($handle, $oid, $buf, $code, $arg);
        }
        if ($arg === 0) {
            return [$handle, $oid, $buf];
        }
        return $this->parseStatus($handle, $oid, $buf, null, $arg);
    }

    /**
     * Read a status vector that stands alone; null when it holds no error.
     *
     * @internal
     */
    public function readStatus(): ?FirebirdException
    {
        try {
            $this->parseStatus(0, '', '', null, $this->ch->readInt());
        } catch (FirebirdException $e) {
            if (!$this->isOpen()) {
                throw $e;
            }
            return $e;
        }
        return null;
    }

    /** @return array{0:int,1:string,2:string} */
    private function parseStatus(int $handle, string $oid, string $buf, ?int $firstCode, int $arg): array
    {
        $ch = $this->ch;
        if (self::$messages === null) {
            self::$messages = require __DIR__ . '/Wire/messages.php';
        }
        $codes = [];
        $lines = [];
        $sqlCode = null;
        $sqlState = null;
        $current = null;   // message being filled in
        $nArg = 0;
        $isWarning = false;
        $lastCode = 0;
        $start = function (int $code, bool $warning) use (&$codes, &$lines, &$current, &$nArg, &$isWarning, &$lastCode): void {
            if ($current !== null && !$isWarning) {
                $lines[] = $current;
            }
            $current = null;
            $nArg = 0;
            $isWarning = $warning;
            $lastCode = $code;
            if ($code !== 0) {
                if (!$warning) {
                    $codes[] = $code;
                }
                $m = self::$messages[$code] ?? "Firebird error $code";
                $current = \is_array($m) ? $m[2] : $m;
            }
        };
        if ($firstCode !== null) {
            $start($firstCode, false);
        }
        while ($arg !== 0) {
            switch ($arg) {
                case 1:  // isc_arg_gds
                    $start($ch->readInt(), false);
                    break;
                case 18: // isc_arg_warning
                    $start($ch->readInt(), true);
                    break;
                case 4:  // isc_arg_number
                    $num = $ch->readInt();
                    if ($lastCode === 335544436) {
                        $sqlCode = $num;
                    }
                    $nArg++;
                    if ($current !== null) {
                        $current = str_replace('@' . $nArg, (string) $num, $current);
                    }
                    break;
                case 2:  // isc_arg_string
                case 3:  // isc_arg_cstring
                    $s = $ch->readBuffer();
                    $nArg++;
                    if ($current !== null) {
                        if ($s !== '' && $s[0] === '"' && substr($s, -1) === '"') {
                            // Firebird 6 sends names already quoted; the texts quote them for older servers
                            $current = str_replace('"@' . $nArg . '"', $s, $current);
                        }
                        $current = str_replace('@' . $nArg, $s, $current);
                    }
                    break;
                case 5:  // isc_arg_interpreted
                    $s = $ch->readBuffer();
                    if (!$isWarning) {
                        $lines[] = $current ?? $s;
                        if ($current !== null) {
                            $lines[] = $s;
                        }
                        $current = null;
                    }
                    break;
                case 19: // isc_arg_sql_state
                    $sqlState = $ch->readBuffer();
                    break;
                default:
                    $ch->readInt();
            }
            $arg = $ch->readInt();
        }
        if ($current !== null && !$isWarning) {
            $lines[] = $current;
        }
        if (!$codes) {
            return [$handle, $oid, $buf];
        }
        // SQLCODE and SQLSTATE the way the Firebird client library derives them from the error codes
        if ($sqlCode === null) {
            foreach ($codes as $code) {
                $m = self::$messages[$code] ?? null;
                if (\is_array($m) && $m[0] !== -999) {
                    $sqlCode = $m[0];
                    break;
                }
            }
        }
        if ($sqlState === null) {
            foreach ($codes as $code) {
                $m = self::$messages[$code] ?? null;
                if ($code === 335544382 || $code === 335544436 || !\is_array($m) || $m[1] === '00000') {
                    continue; // isc_random, isc_sqlerr, no state
                }
                $sqlState = $m[1];
                if ($sqlState !== '22000' && $sqlState !== '42000' && $sqlState !== 'HY000') {
                    break;
                }
            }
        }
        throw new FirebirdException(implode("\n", $lines), $codes, $sqlCode ?? -999, $sqlState ?? 'HY000');
    }

    // ------------------------------------------------------------------ attachment

    public function isOpen(): bool
    {
        return $this->dbHandle !== -1 && $this->ch->isOpen();
    }

    /** @internal */
    public function dbHandle(): int
    {
        if ($this->dbHandle === -1 || !$this->ch->isOpen()) {
            throw new FirebirdException('invalid database handle (no active connection)', [335544324], -904, '08003');
        }
        return $this->dbHandle;
    }

    /** Detach from the database and close the socket. Open transactions are rolled back by the server. */
    public function close(): void
    {
        if ($this->dbHandle !== -1 && $this->ch->isOpen()) {
            $h = $this->dbHandle;
            $this->dbHandle = -1;
            try {
                $this->ch->write(pack('N2', $this->service ? self::OP_SERVICE_DETACH : self::OP_DETACH, $h));
                $this->response();
            } catch (FirebirdException $e) {
            }
        }
        $this->dbHandle = -1;
        $this->ch->close();
        $this->aux?->close();
        $this->aux = null;
    }

    /** Drop the database this connection is attached to, and close the connection. */
    public function dropDatabase(): void
    {
        $this->ch->write(pack('N2', self::OP_DROP_DATABASE, $this->dbHandle()));
        try {
            $this->response();
        } finally {
            $this->dbHandle = -1;
            $this->ch->close();
            $this->aux?->close();
            $this->aux = null;
        }
    }

    /**
     * Stop what the server is doing for this connection (protocol 12 and later: Firebird 2.5 and later). The statement that runs fails with GDS code 335544794 ("operation was cancelled");
     * the connection and its transactions stay usable.
     *
     * PHP runs one thing at a time, so call it from a signal handler while a statement runs, for example
     * after pcntl_async_signals(true) and pcntl_signal(SIGALRM, fn () => $connection->cancel()) with
     * pcntl_alarm(), or on SIGINT. With async signals on, the driver waits for the server's answer in a way
     * that lets the handler run.
     *
     * CANCEL_DISABLE and CANCEL_ENABLE make the server refuse and accept cancel requests again;
     * CANCEL_ABORT closes the socket at once, as the Firebird client library does.
     */
    public function cancel(int $kind = self::CANCEL_RAISE): void
    {
        if ($kind === self::CANCEL_ABORT) {
            $this->dbHandle = -1;
            $this->ch->close();
            $this->aux?->close();
            $this->aux = null;
            return;
        }
        if ($kind < self::CANCEL_DISABLE || $kind > self::CANCEL_RAISE) {
            throw new \InvalidArgumentException("Unknown cancel kind $kind");
        }
        if ($this->protocol < 12) {
            throw new FirebirdException('Cancelling needs Firebird 2.5 or later', [335544378], -901, '0A000');
        }
        $this->ch->sendUrgent(pack('N2', self::OP_CANCEL, $kind));
    }

    /**
     * Limit every statement of this connection to $milliseconds (0: no limit), with SET STATEMENT TIMEOUT.
     * A statement that runs longer fails with GDS code 335545128 ("Attachment level timeout expired").
     * Statement::$timeout sets a limit for one statement. Firebird 4 and later.
     */
    public function setStatementTimeout(int $milliseconds): void
    {
        if ($this->protocol < 16) {
            throw new FirebirdException('Statement timeouts need Firebird 4 or later', [335544378], -901, '0A000');
        }
        if ($milliseconds < 0 || $milliseconds > 0xFFFFFFFF) {
            throw new \InvalidArgumentException('The timeout must be between 0 and 4294967295 milliseconds');
        }
        $tr = $this->startTransaction();
        try {
            $this->executeImmediate($tr, "SET STATEMENT TIMEOUT $milliseconds MILLISECOND");
        } finally {
            $this->commit($tr);
        }
    }

    /**
     * Let the server end this connection when it gets no request for $seconds (0: no limit), with SET SESSION
     * IDLE TIMEOUT. An open transaction is rolled back. The next request then fails with GDS codes 335544856 and
     * 335545131 ("Idle timeout expired"), and a new Connection is needed. Firebird 4 and later.
     */
    public function setIdleTimeout(int $seconds): void
    {
        if ($this->protocol < 16) {
            throw new FirebirdException('Idle timeouts need Firebird 4 or later', [335544378], -901, '0A000');
        }
        if ($seconds < 0 || $seconds > 0x7FFFFFFF) {
            throw new \InvalidArgumentException('The timeout must be between 0 and 2147483647 seconds');
        }
        $tr = $this->startTransaction();
        try {
            $this->executeImmediate($tr, "SET SESSION IDLE TIMEOUT $seconds SECOND");
        } finally {
            $this->commit($tr);
        }
    }

    // ------------------------------------------------------------------ services

    /** @internal see Service::start() */
    public function serviceStart(string $spb): void
    {
        $this->ch->write(pack('N3', self::OP_SERVICE_START, $this->dbHandle(), 0) . self::xdrBytes($spb));
        $this->response();
    }

    /** @internal see Service::query() */
    public function serviceInfo(string $send, string $items, int $bufferLength): string
    {
        $this->ch->write(pack('N3', self::OP_SERVICE_INFO, $this->dbHandle(), 0) . self::xdrBytes($send)
            . self::xdrBytes($items) . pack('N', min($bufferLength, $this->bufferSize())));
        return $this->response()[2];
    }

    // ------------------------------------------------------------------ events

    /**
     * Listen for POST_EVENT notifications with these names (at most 15 per set; more sets may be open).
     * See Events::wait(). The first call opens a second TCP connection to the server, to the port the
     * server names (RemoteAuxPort in firebird.conf, random by default), so a firewall must let it through.
     *
     * @param list<string> $names
     */
    public function listen(array $names): Events
    {
        return new Events($this, $names);
    }

    /** @internal */
    public function newEventId(): int
    {
        return ++$this->lastEventId;
    }

    /** @internal ask the server to notify about the events in $epb (an event parameter block) under request id $id */
    public function queEvents(string $epb, int $id): void
    {
        if ($this->aux === null) {
            $this->ch->write(pack('N4', self::OP_CONNECT_REQUEST, 1, $this->dbHandle(), 0));
            [, , $address] = $this->response();
            if (\strlen($address) < 4) {
                throw new FirebirdException('The server did not name a port for event notifications', [335544727], -902, '08006');
            }
            // a sockaddr: the port is big-endian at offset 2 for both IPv4 and IPv6. Like the Firebird client,
            // connect to the host of the main connection, not to the address the server reports (NAT).
            $port = unpack('n', $address, 2)[1];
            try {
                $this->aux = new Channel($this->host, $port, $this->ioTimeout);
            } catch (FirebirdException $e) {
                // The server waits for the second connection and would not answer anything else meanwhile. It sent its
                // reply before it began to wait; an abort that comes in between is lost, so give it a moment.
                usleep(50000);
                $this->ch->sendUrgent(pack('N', self::OP_ABORT_AUX_CONNECTION));
                throw $e;
            }
        }
        $this->ch->write(pack('N2', self::OP_QUE_EVENTS, $this->dbHandle()) . self::xdrBytes($epb) . pack('N3', 0, 0, $id));
        $this->response();
    }

    /** @internal */
    public function cancelEvents(int $id): void
    {
        unset($this->eventNotices[$id]);
        if ($this->dbHandle === -1 || !$this->ch->isOpen()) {
            return;
        }
        $this->ch->write(pack('N3', self::OP_CANCEL_EVENTS, $this->dbHandle, $id));
        $this->response();
    }

    /**
     * @internal Read the notifications that have arrived into $eventNotices, waiting up to $seconds for the
     * first one (null: as long as it takes, 0: not at all). Returns whether any was read.
     */
    public function readEvents(?float $seconds): bool
    {
        $aux = $this->aux;
        if ($aux === null || !$aux->waitReadable($seconds)) {
            return false;
        }
        $got = false;
        do {
            $op = $aux->readInt();
            if ($op === self::OP_DUMMY) {
                continue;
            }
            if ($op !== self::OP_EVENT) {
                $aux->close();
                $this->aux = null;
                throw new FirebirdException($op === self::OP_EXIT || $op === self::OP_DISCONNECT
                    ? 'The server closed the connection for event notifications'
                    : "Protocol error: expected an event notification, got operation $op", [335544726], -902, '08006');
            }
            $aux->readInt(); // database
            $epb = $aux->readBuffer();
            $aux->readInt(); // ast
            $aux->readInt(); // argument
            $id = $aux->readInt();
            $this->eventNotices[$id] = $epb;
            $got = true;
        } while ($aux->waitReadable(0));
        return $got;
    }

    public function ping(): bool
    {
        try {
            if ($this->protocol < 13) {
                // no op_ping before Firebird 3: ask for an empty piece of database information
                $this->databaseInfo("\x01");
            } else {
                $this->ch->write(pack('N', self::OP_PING));
                $this->response();
            }
            return true;
        } catch (FirebirdException $e) {
            return false;
        }
    }

    /** The server version string, e.g. "LI-V5.0.4.1812 Firebird 5.0". */
    public function serverVersion(): string
    {
        if ($this->serverVersion === null) {
            $buf = $this->databaseInfo("\x67"); // isc_info_firebird_version
            $this->serverVersion = '';
            if ($buf !== '' && \ord($buf[0]) === 0x67) {
                $count = \ord($buf[3]);
                $p = 4;
                $parts = [];
                for ($i = 0; $i < $count; $i++) {
                    $ln = \ord($buf[$p]);
                    $parts[] = substr($buf, $p + 1, $ln);
                    $p += 1 + $ln;
                }
                $this->serverVersion = $parts[0] ?? '';
            }
        }
        return $this->serverVersion;
    }

    /** Raw isc_database_info call. */
    public function databaseInfo(string $items, int $bufferLength = 1024): string
    {
        $this->ch->write(pack('N3', self::OP_INFO_DATABASE, $this->dbHandle(), 0)
            . self::xdrBytes($items) . pack('N', min($bufferLength, $this->bufferSize())));
        return $this->response()[2];
    }

    // ------------------------------------------------------------------ transactions

    /**
     * Start a transaction.
     *
     * @param string|null $tpb transaction parameter buffer; default: read-write, snapshot (concurrency), wait
     * @return int transaction handle
     */
    public function startTransaction(?string $tpb = null): int
    {
        $tpb ??= \chr(self::TPB_VERSION3) . \chr(self::TPB_WRITE) . \chr(self::TPB_CONCURRENCY) . \chr(self::TPB_WAIT);
        $this->ch->write(pack('N2', self::OP_TRANSACTION, $this->dbHandle()) . self::xdrBytes($tpb));
        return $this->response()[0];
    }

    public function commit(int $tr): void
    {
        $this->ch->write(pack('N2', self::OP_COMMIT, $tr));
        $this->response();
    }

    public function rollback(int $tr): void
    {
        $this->ch->write(pack('N2', self::OP_ROLLBACK, $tr));
        $this->response();
    }

    public function commitRetaining(int $tr): void
    {
        $this->ch->write(pack('N2', self::OP_COMMIT_RETAINING, $tr));
        $this->response();
    }

    public function rollbackRetaining(int $tr): void
    {
        $this->ch->write(pack('N2', self::OP_ROLLBACK_RETAINING, $tr));
        $this->response();
    }

    /**
     * The first phase of a two-phase commit (isc_prepare_transaction2). Afterwards the transaction can only be
     * committed or rolled back; if the connection is lost before that, it stays in limbo. $message is stored
     * with it in RDB$TRANSACTIONS. DistributedTransaction does this for transactions over several databases.
     */
    public function prepareTransaction(int $tr, string $message = ''): void
    {
        $this->ch->write(pack('N2', self::OP_PREPARE2, $tr) . self::xdrBytes($message));
        $this->response();
    }

    /** Raw isc_transaction_info call. */
    public function transactionInfo(int $tr, string $items, int $bufferLength = 1024): string
    {
        $this->ch->write(pack('N3', self::OP_INFO_TRANSACTION, $tr, 0) . self::xdrBytes($items) . pack('N', min($bufferLength, $this->bufferSize())));
        return $this->response()[2];
    }

    /** The number the server gave the transaction (isc_info_tra_id), as in CURRENT_TRANSACTION. */
    public function transactionId(int $tr): int
    {
        return self::infoInts($this->transactionInfo($tr, ""), 4)[0] ?? 0;
    }

    /**
     * The ids of the transactions in limbo in this database: prepared in a two-phase commit, then neither
     * committed nor rolled back. Finish one with reconnectTransaction(), or with Service::recoverLimbo().
     *
     * @return list<int>
     */
    public function limboTransactions(): array
    {
        return self::infoInts($this->databaseInfo("\x10\x01", 32767), 0x10); // isc_info_limbo
    }

    /**
     * Take over a transaction in limbo (isc_reconnect_transaction), to commit or roll it back. The server
     * refuses a transaction that is not in limbo.
     *
     * @return int transaction handle
     */
    public function reconnectTransaction(int $id): int
    {
        $bytes = $id > 0x7FFFFFFF ? pack('P', $id) : pack('V', $id);
        $this->ch->write(pack('N2', self::OP_RECONNECT, $this->dbHandle()) . self::xdrBytes($bytes));
        return $this->response()[0];
    }

    /**
     * The integer values of the info items with tag $tag, in a reply of database or transaction info.
     *
     * @return list<int>
     */
    private static function infoInts(string $buf, int $tag): array
    {
        $values = [];
        for ($p = 0, $n = \strlen($buf); $p + 3 <= $n;) {
            $t = \ord($buf[$p]);
            if ($t === 1) {
                break;
            }
            if ($t === 2) {
                throw new FirebirdException('The info reply did not fit in its buffer', [], -902);
            }
            $len = unpack('v', $buf, $p + 1)[1];
            if ($t === $tag) {
                $v = 0;
                for ($i = $len - 1; $i >= 0; $i--) {
                    $v = ($v << 8) | \ord($buf[$p + 3 + $i]);
                }
                $values[] = $v;
            }
            $p += 3 + $len;
        }
        return $values;
    }

    // ------------------------------------------------------------------ statements

    /**
     * Prepare a statement in a transaction.
     *
     * @param int $flags 0, or Statement::PREPARE_REQUIRE_SEMICOLON (needs protocol 20, Firebird 6)
     */
    public function prepare(int $tr, string $sql, int $flags = 0): Statement
    {
        return new Statement($this, $tr, $sql, $flags);
    }

    /**
     * Prepare a statement to run once for each of many rows, sent together (Firebird 4 and later).
     *
     * Options:
     *  - multiError (bool, default false): go on after a row that fails; the errors are in the result
     *  - recordCounts (bool, default true): report the number of records each row changed
     *  - detailedErrors (int, default 64, at most 256): number of failed rows whose error message is kept
     *  - bufferSize (int, default 268435456, which is also the most): bytes the server may use for the rows,
     *    and again for the BLOBs. A text parameter takes its full declared length in it.
     *
     * @param array<string,mixed> $options
     */
    public function batch(int $tr, string $sql, array $options = []): Batch
    {
        return new Batch($this, $tr, $sql, $options);
    }

    /**
     * Run an SQL script in a transaction, the way isql does with SET AUTOTERM ON: no SET TERM is
     * needed around PSQL bodies. At each semicolon outside strings and comments the text so far is
     * prepared with Statement::PREPARE_REQUIRE_SEMICOLON; when the server answers "Unexpected end of
     * command" the statement goes on, otherwise it is executed (result sets are not read). Text after
     * the last semicolon is run as a statement of its own. Each statement runs before the next one is
     * looked at, so a statement may use what the ones before it created.
     *
     * isql commands (SET TERM, SHOW, INPUT and so on) are not understood. Transaction statements
     * (COMMIT, ROLLBACK, SET TRANSACTION) act on the server and leave $tr unusable; leave them out
     * and commit $tr yourself.
     *
     * Needs protocol 20 (Firebird 6 or later).
     *
     * @return list<string> the statements that were run, each with its semicolon
     */
    public function executeScript(int $tr, string $script): array
    {
        if ($this->protocol < 20) {
            throw new FirebirdException('Scripts without SET TERM need Firebird 6 or later', [335544378], -901, '0A000');
        }
        $done = [];
        $start = 0;
        $n = \strlen($script);
        foreach (self::semicolons($script) as $end) {
            $text = substr($script, $start, $end + 1 - $start);
            if (self::onlyComments(substr($text, 0, -1))) {
                $start = $end + 1;
                continue;
            }
            try {
                $st = new Statement($this, $tr, $text, Statement::PREPARE_REQUIRE_SEMICOLON);
            } catch (FirebirdException $e) {
                if (\in_array(335544851, $e->gdsCodes, true)) {
                    continue; // the semicolon is inside the statement
                }
                throw $e;
            }
            try {
                $st->execute($tr);
            } finally {
                $st->free();
            }
            $done[] = $text;
            $start = $end + 1;
        }
        $text = substr($script, $start);
        if ($start < $n && !self::onlyComments($text)) {
            $this->executeImmediate($tr, $text);
            $done[] = $text;
        }
        return $done;
    }

    /**
     * Offsets of the semicolons outside 'strings', "identifiers", Q'{strings}' and comments.
     *
     * @return \Generator<int>
     */
    private static function semicolons(string $s): \Generator
    {
        $n = \strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === ';') {
                yield $i;
            } elseif ($c === '-' && ($s[$i + 1] ?? '') === '-') {
                $j = strpos($s, "\n", $i);
                $i = $j === false ? $n : $j;
            } elseif ($c === '/' && ($s[$i + 1] ?? '') === '*') {
                $j = strpos($s, '*/', $i + 2);
                $i = $j === false ? $n : $j + 1;
            } elseif (($c === 'q' || $c === 'Q') && ($s[$i + 1] ?? '') === "'" && $i + 2 < $n
                && ($i === 0 || !preg_match('/[A-Za-z0-9_$]/', $s[$i - 1]))) {
                $open = $s[$i + 2];
                $close = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$open] ?? $open;
                $j = strpos($s, $close . "'", $i + 3);
                $i = $j === false ? $n : $j + 1;
            } elseif ($c === "'" || $c === '"') {
                // a doubled quote ends the string and starts it again, which comes to the same
                $j = strpos($s, $c, $i + 1);
                $i = $j === false ? $n : $j;
            }
        }
    }

    /** Whether the text holds nothing but white space and comments. */
    private static function onlyComments(string $s): bool
    {
        return trim((string) preg_replace('~--[^\n]*|/\*.*?(\*/|$)~s', '', $s)) === '';
    }

    /** Prepare and execute a statement that returns no rows; the statement is freed. */
    public function executeImmediate(int $tr, string $sql): void
    {
        $st = new Statement($this, $tr, $sql);
        try {
            $st->execute($tr);
        } finally {
            $st->free();
        }
    }

    /**
     * Run a statement without parameters or results in one message (op_exec_immediate), without preparing it
     * first. Unlike executeImmediate(), this is how fbclient sends CREATE DATABASE to a database it has just created.
     *
     * @internal
     */
    public function executeImmediateDirect(int $tr, string $sql): void
    {
        $this->ch->write(pack('N4', self::OP_EXEC_IMMEDIATE, $tr, 0, 3) . self::xdrBytes($sql) . self::xdrBytes('')
            . pack('N', 0) . ($this->protocol >= 20 ? pack('N', 0) : ''));
        $this->response();
    }

    // ------------------------------------------------------------------ arrays

    /**
     * Read elements of an array.
     *
     * @internal
     * @param string $sdl which elements, and in which format
     * @param int $count number of elements
     * @param int $size bytes of one element in the memory of the server
     * @param int $wire bytes of one element on the wire; 0: strings, each with its length
     * @return string|list<string> the bytes of the elements, or the strings. Elements at the end of the array
     *                             that were never stored are missing
     */
    public function getSlice(int $tr, string $id, string $sdl, int $count, int $size, int $wire): string|array
    {
        $ch = $this->ch;
        $ch->write(pack('N2', self::OP_GET_SLICE, $tr) . $id . pack('N', self::sliceLength($count, $size)) . self::xdrBytes($sdl) . "\0\0\0\0\0\0\0\0");
        $op = $this->nextOp();
        if ($op !== self::OP_SLICE) {
            if ($op === self::OP_RESPONSE) {
                $this->parseResponse();
            }
            $ch->close();
            throw new FirebirdException("Protocol error: unexpected operation $op after op_get_slice");
        }
        $ch->readInt();
        $n = intdiv($ch->readInt(), $size);
        if ($wire > 0) {
            return $n > 0 ? $ch->readBytes($n * $wire) : '';
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $ch->readBuffer();
        }
        return $out;
    }

    /**
     * Store the elements of a new array; returns its 8-byte id.
     *
     * @internal
     * @param int $length bytes of all elements in the memory of the server
     * @param string $data the elements as they go over the wire
     */
    public function putSlice(int $tr, string $sdl, int $length, string $data): string
    {
        $length = self::sliceLength($length, 1);
        $this->ch->write(pack('N2', self::OP_PUT_SLICE, $tr) . "\0\0\0\0\0\0\0\0" . pack('N', $length) . self::xdrBytes($sdl)
            . pack('N2', 0, $length) . $data);
        return $this->response()[1];
    }

    private static function sliceLength(int $count, int $size): int
    {
        if ($count * $size > 0x7FFFFFFF) {
            throw new FirebirdException('The array is larger than 2 GB in the format needed to transfer it', [335544378], -901, '0A000');
        }
        return $count * $size;
    }

    // ------------------------------------------------------------------ BLOBs

    /**
     * Largest buffer to ask the server to fill: Firebird 2.5 sends lengths above 32767 as negative numbers.
     */
    public function bufferSize(): int
    {
        return $this->protocol < 13 ? 32767 : self::BLOB_SEGMENT;
    }

    /** Read a whole BLOB. */
    public function readBlob(int $tr, string $blobId): string
    {
        $ch = $this->ch;
        if (!$this->lazySend) {
            // Firebird 2.0: one request at a time
            $ch->write(pack('N3', self::OP_OPEN_BLOB2, 0, $tr) . $blobId);
            [$handle] = $this->response();
            $ch->write(pack('N4', self::OP_GET_SEGMENT, $handle, $this->bufferSize(), 0));
        } else {
            // open and the first read travel together; 0xFFFF means "the object just opened"
            $ch->write(pack('N3', self::OP_OPEN_BLOB2, 0, $tr) . $blobId
                . pack('N4', self::OP_GET_SEGMENT, 0xFFFF, $this->bufferSize(), 0));
            try {
                [$handle] = $this->response();
            } catch (FirebirdException $e) {
                $this->lazy++;
                throw $e;
            }
        }
        $data = '';
        while (true) {
            [$state, , $buf] = $this->response();
            $data .= self::joinSegments($buf);
            if ($state === 2) {
                break;
            }
            $ch->write(pack('N4', self::OP_GET_SEGMENT, $handle, $this->bufferSize(), 0));
        }
        $ch->write(pack('N2', self::OP_CLOSE_BLOB, $handle));
        $this->lazy++;
        return $data;
    }

    /** Create a BLOB from a string; returns its 8-byte id, to be used as a parameter in the same transaction. */
    public function writeBlob(int $tr, string $data): string
    {
        $handle = $this->createBlob($tr, $blobId);
        $this->putBlob($handle, $data);
        $this->closeBlob($handle);
        return $blobId;
    }

    /**
     * Start a new BLOB.
     *
     * @param-out string $blobId
     * @return int BLOB handle
     */
    public function createBlob(int $tr, ?string &$blobId): int
    {
        $this->ch->write(pack('N5', self::OP_CREATE_BLOB2, 0, $tr, 0, 0));
        [$handle, $blobId] = $this->response();
        return $handle;
    }

    /** Open an existing BLOB for reading; returns its handle. */
    public function openBlob(int $tr, string $blobId): int
    {
        $this->ch->write(pack('N3', self::OP_OPEN_BLOB2, 0, $tr) . $blobId);
        return $this->response()[0];
    }

    /** Append data to a BLOB being created. */
    public function putBlob(int $handle, string $data): void
    {
        $ch = $this->ch;
        $len = \strlen($data);
        $count = 0;
        for ($p = 0; $p < $len; $p += $this->bufferSize()) {
            $ln = min($this->bufferSize(), $len - $p);
            $ch->write(pack('N4', self::OP_PUT_SEGMENT, $handle, $ln, $ln)
                . ($ln === $len ? $data : substr($data, $p, $ln)) . str_repeat("\0", (4 - $ln) & 3));
            $count++;
            if ($count % 16 === 0) {
                $ch->flush();
            }
        }
        $error = null;
        for (; $count > 0; $count--) {
            try {
                $this->response();
            } catch (FirebirdException $e) {
                $error ??= $e;
            }
        }
        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * Read up to $length bytes from an open BLOB.
     *
     * @param-out bool $eof true when the BLOB has no more data
     */
    public function getBlob(int $handle, int $length, ?bool &$eof = null): string
    {
        $length = max(1, min($length, $this->bufferSize() - 2));
        $this->ch->write(pack('N4', self::OP_GET_SEGMENT, $handle, $length + 2, 0));
        [$state, , $buf] = $this->response();
        $eof = $state === 2;
        return self::joinSegments($buf);
    }

    /** Segments, each with a 2-byte length in front, to the plain content. */
    private static function joinSegments(string $buf): string
    {
        $n = \strlen($buf);
        if ($n < 2) {
            return '';
        }
        if ((\ord($buf[0]) | (\ord($buf[1]) << 8)) + 2 === $n) {
            return substr($buf, 2);
        }
        $data = '';
        for ($p = 0; $p + 2 <= $n;) {
            $ln = \ord($buf[$p]) | (\ord($buf[$p + 1]) << 8);
            $data .= substr($buf, $p + 2, $ln);
            $p += 2 + $ln;
        }
        return $data;
    }

    public function closeBlob(int $handle): void
    {
        $this->ch->write(pack('N2', self::OP_CLOSE_BLOB, $handle));
        $this->response();
    }

    public function cancelBlob(int $handle): void
    {
        $this->ch->write(pack('N2', self::OP_CANCEL_BLOB, $handle));
        $this->response();
    }

    /**
     * Total length, number of segments, largest segment and type (0 segmented, 1 stream) of an open BLOB.
     *
     * @return array{length:int,segments:int,maxSegment:int,stream:bool}
     */
    public function blobInfo(int $handle): array
    {
        // isc_info_blob_num_segments 4, max_segment 5, total_length 6, type 7
        $this->ch->write(pack('N3', self::OP_INFO_BLOB, $handle, 0) . self::xdrBytes("\x04\x05\x06\x07") . pack('N', 64));
        $buf = $this->response()[2];
        $out = ['length' => 0, 'segments' => 0, 'maxSegment' => 0, 'stream' => false];
        $n = \strlen($buf);
        for ($p = 0; $p + 3 <= $n;) {
            $item = \ord($buf[$p]);
            if ($item === 1) {
                break;
            }
            $ln = \ord($buf[$p + 1]) | (\ord($buf[$p + 2]) << 8);
            $v = 0;
            for ($i = $ln - 1; $i >= 0; $i--) {
                $v = ($v << 8) | \ord($buf[$p + 3 + $i]);
            }
            $p += 3 + $ln;
            switch ($item) {
                case 4: $out['segments'] = $v; break;
                case 5: $out['maxSegment'] = $v; break;
                case 6: $out['length'] = $v; break;
                case 7: $out['stream'] = $v === 1; break;
            }
        }
        return $out;
    }
}
