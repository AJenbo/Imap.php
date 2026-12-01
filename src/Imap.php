<?php namespace AJenbo;

use AJenbo\Imap\Exception;

/**
 * IMAP client that talks to the server over a socket, without the PHP IMAP
 * extension.
 *
 * @license GPLv2 http://www.gnu.org/licenses/gpl-2.0.html
 *
 * @phpstan-type Response array{continuation: bool, code: string, text: string, untagged: list<string>}
 * @phpstan-type Address array{name: ?string, adl: ?string, mailbox: ?string, host: ?string}
 */
class Imap
{
    /**
     * Capabilities announced by the server, e.g. ['IMAP4rev1' => true,
     * 'AUTH' => ['PLAIN' => true]].
     *
     * @var array<string, true|array<string, true>>
     */
    public array $capabilities = [];

    /** @var resource|null */
    private $socket;

    private int $tag = 0;

    private bool $selected = false;

    /** The server's last BYE, it explains why the connection was closed */
    private string $bye = '';

    /**
     * Data to send as literals in the command being built, see literal().
     *
     * @var list<string>
     */
    private array $literals = [];

    /**
     * Connect to the server and log in.
     *
     * @param string $user     a valid username
     * @param string $password a valid password
     * @param string $host     server to connect to, prefix with ssl:// for TLS (port 993)
     * @param int    $port     default is 143
     * @param int    $timeout  seconds to wait for the server before giving up
     *
     * @throws Exception
     */
    public function __construct(
        string $user,
        #[\SensitiveParameter] string $password,
        string $host,
        int $port = 143,
        int $timeout = 30
    ) {
        $this->socket = $this->openSocket($host, $port, $timeout);
        stream_set_timeout($this->socket, $timeout);

        try {
            $greeting = $this->readLine();
            if (!preg_match('/^\* (OK|PREAUTH)\b(?: \[([^\]]*)\])?/i', $greeting, $matches)) {
                throw new Exception('The server refused the connection: ' . rtrim($greeting));
            }

            if (!$this->updateCapabilities($matches[2] ?? '', [])) {
                $this->capability();
            }

            if (strtoupper($matches[1]) === 'OK') {
                $this->authenticate($user, $password);
            }
        } catch (Exception $exception) {
            // The destructor doesn't run when the constructor fails
            $this->logout();

            throw $exception;
        }
    }

    /**
     * Log out and close the connection.
     */
    public function __destruct()
    {
        $this->logout();
    }

    /**
     * Log out and close the connection, the object can't be used after this.
     *
     * @return void
     */
    public function logout(): void
    {
        if (!$this->socket) {
            return;
        }

        try {
            $this->command('LOGOUT');
        } catch (Exception $exception) {
            // Closing anyway, and some servers hang up right after their BYE
        }

        $this->disconnect();
    }

    /**
     * Open the connection to the server.
     *
     * Override this to connect in some other way, e.g. with a stream
     * context that has custom TLS settings.
     *
     * @param string $host    server to connect to
     * @param int    $port    port to connect to
     * @param int    $timeout seconds to wait for the connection
     *
     * @throws Exception
     *
     * @return resource
     */
    protected function openSocket(string $host, int $port, int $timeout)
    {
        $socket = stream_socket_client($host . ':' . $port, $errno, $errstr, $timeout);
        if (!$socket) {
            throw new Exception('Could not connect to ' . $host . ':' . $port . ': ' . $errstr . ' (' . $errno . ')');
        }

        return $socket;
    }

    /**
     * Close the connection without logging out.
     *
     * @return void
     */
    private function disconnect(): void
    {
        if ($this->socket) {
            fclose($this->socket);
        }
        $this->socket = null;
        $this->selected = false;
    }

    /**
     * Send a command and read the response.
     *
     * Placeholders made by literal() are sent as literals.
     *
     * @param string $command The command, without tag
     *
     * @throws Exception If the server answers NO or BAD
     *
     * @return Response
     */
    private function command(#[\SensitiveParameter] string $command): array
    {
        $tag = $this->nextTag();
        $literals = $this->literals;
        $this->literals = [];

        // Text and literal placeholders alternate: text, index, text, ...
        $parts = explode("\0", $tag . ' ' . $command);
        $line = (string) array_shift($parts);
        $untagged = [];
        while ($parts) {
            $index = (string) array_shift($parts);
            if (!preg_match('/^[0-9]+$/', $index) || !isset($literals[(int) $index])) {
                throw new Exception('Commands can not contain NUL characters');
            }

            $data = $literals[(int) $index];
            // Literals normally wait for the server to accept them, LITERAL+ and LITERAL- (up to 4KiB) skip that
            $wait = empty($this->capabilities['LITERAL+'])
                && (empty($this->capabilities['LITERAL-']) || strlen($data) > 4096);
            $this->write($line . '{' . strlen($data) . ($wait ? '' : '+') . "}\r\n");
            if ($wait) {
                $response = $this->readResponse($tag, true);
                if (!$response['continuation']) {
                    throw new Exception('The server completed the command before getting all of it');
                }
                $untagged = array_merge($untagged, $response['untagged']);
            }

            $line = $data . array_shift($parts);
        }
        $this->write($line . "\r\n");

        $response = $this->readResponse($tag);
        $response['untagged'] = array_merge($untagged, $response['untagged']);

        return $response;
    }

    /**
     * Get a placeholder that command() sends as a literal containing $data.
     *
     * @param string $data
     *
     * @return string
     */
    private function literal(string $data): string
    {
        $this->literals[] = $data;

        return "\0" . (count($this->literals) - 1) . "\0";
    }

    /**
     * Encode a string argument, as a quoted string or, if it contains
     * characters that a quoted string can't, as a literal.
     *
     * @param string $value
     *
     * @return string
     */
    private function string(string $value): string
    {
        if (preg_match('/[\x00\r\n\x80-\xFF]/', $value)) {
            return $this->literal($value);
        }

        return '"' . addcslashes($value, '"\\') . '"';
    }

    /**
     * Encode a mailbox name (UTF-8) for a command.
     *
     * @param string $mailbox
     *
     * @return string
     */
    private function mailbox(string $mailbox): string
    {
        return $this->string(mb_convert_encoding($mailbox, 'UTF7-IMAP', 'UTF-8'));
    }

    /**
     * @return string
     */
    private function nextTag(): string
    {
        $this->tag++;

        return (string) $this->tag;
    }

    /**
     * Send data to the server.
     *
     * @param string $data
     *
     * @throws Exception
     *
     * @return void
     */
    private function write(#[\SensitiveParameter] string $data): void
    {
        if (!$this->socket) {
            throw new Exception('Not connected');
        }

        while ($data !== '') {
            error_clear_last();
            $written = @fwrite($this->socket, $data);
            if (!$written) {
                $error = error_get_last();
                $this->disconnect();

                throw new Exception('Lost the connection to the server: ' . ($error['message'] ?? 'Unknown'));
            }
            $data = substr($data, $written);
        }
    }

    /**
     * Read responses until the tagged completion for $tag.
     *
     * @param string $tag          Tag of the command
     * @param bool   $continuation Also return if the server asks for more of the command ("+ ...")
     *
     * @throws Exception If the server answers NO or BAD
     *
     * @return Response
     */
    private function readResponse(string $tag, bool $continuation = false): array
    {
        $untagged = [];
        while (true) {
            $line = $this->readLine();

            if (str_starts_with($line, '* ')) {
                if (preg_match('/^\* BYE\b/i', $line)) {
                    $this->bye = rtrim($line);
                }
                $untagged[] = $line;

                continue;
            }

            if ($continuation && str_starts_with($line, '+')) {
                return ['continuation' => true, 'code' => '', 'text' => trim(substr($line, 1)), 'untagged' => $untagged];
            }

            $line = rtrim($line, "\r\n");
            if (!preg_match('/^' . preg_quote($tag, '/') . ' (OK|NO|BAD)\b ?(?:\[([^\]]*)\] ?)?(.*)$/is', $line, $matches)) {
                // Not the response to our command, there is no telling what state the session is in
                $this->disconnect();

                throw new Exception('Unexpected response from the server: ' . $line);
            }

            if (strtoupper($matches[1]) !== 'OK') {
                throw new Exception($line);
            }

            return ['continuation' => false, 'code' => $matches[2], 'text' => $matches[3], 'untagged' => $untagged];
        }
    }

    /**
     * Read a response line from the server, including any literals in it.
     *
     * @throws Exception
     *
     * @return string
     */
    private function readLine(): string
    {
        $socket = $this->socket ?? throw new Exception('Not connected');

        $line = '';
        $status = null;
        do {
            $chunk = @fgets($socket);
            if ($chunk === false) {
                $this->readFailed();
            }
            $line .= $chunk;
            $more = !str_ends_with($chunk, "\n");

            // Status responses and continuation requests end in text, which can't contain literals
            $status ??= (bool) preg_match('/^(?:\+|\S+ (?:OK|NO|BAD|BYE|PREAUTH)\b)/i', $line);

            // A line ending in {n} continues after n bytes of literal data
            if (!$status && preg_match('/\{([0-9]+)\}\r?\n$/', $chunk, $matches)) {
                $line .= $this->readBytes((int) $matches[1]);
                $more = true;
            }
        } while ($more);

        return $line;
    }

    /**
     * Read exactly $length bytes from the server.
     *
     * @param int $length
     *
     * @throws Exception
     *
     * @return string
     */
    private function readBytes(int $length): string
    {
        $socket = $this->socket ?? throw new Exception('Not connected');
        $data = '';
        while (($remaining = $length - strlen($data)) > 0) {
            $chunk = @fread($socket, $remaining);
            if ($chunk === false || $chunk === '') {
                $this->readFailed();
            }
            $data .= $chunk;
        }

        return $data;
    }

    /**
     * Give up on a connection that stopped sending.
     *
     * @throws Exception
     *
     * @return never
     */
    private function readFailed(): never
    {
        $timedOut = $this->socket && stream_get_meta_data($this->socket)['timed_out'];
        $this->disconnect();

        if ($timedOut) {
            throw new Exception('Timed out waiting for the server');
        }

        throw new Exception('The server closed the connection' . ($this->bye ? ': ' . $this->bye : ''));
    }

    /**
     * Take the capabilities from a response, if it has them.
     *
     * @param string       $code     Response code of the status response
     * @param list<string> $untagged Untagged responses
     *
     * @return bool True if capabilities were found
     */
    private function updateCapabilities(string $code, array $untagged): bool
    {
        $list = null;
        if (preg_match('/^CAPABILITY (.*)$/is', $code, $matches)) {
            $list = $matches[1];
        }
        foreach ($untagged as $line) {
            if (preg_match('/^\* CAPABILITY (.*)$/is', rtrim($line), $matches)) {
                $list = $matches[1];
            }
        }
        if ($list === null) {
            return false;
        }

        $this->capabilities = [];
        foreach (preg_split('/\s+/', trim($list), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $capability) {
            if (!str_contains($capability, '=')) {
                $this->capabilities[$capability] = true;

                continue;
            }

            [$name, $value] = explode('=', $capability, 2);
            $values = $this->capabilities[$name] ?? [];
            $values = is_array($values) ? $values : [];
            $values[$value] = true;
            $this->capabilities[$name] = $values;
        }

        return true;
    }

    /**
     * Ask the server for its capabilities.
     *
     * @throws Exception
     *
     * @return void
     */
    private function capability(): void
    {
        $response = $this->command('CAPABILITY');
        $this->updateCapabilities($response['code'], $response['untagged']);
    }

    /**
     * Log in with the best method the server offers.
     *
     * @param string $user
     * @param string $password
     *
     * @throws Exception
     *
     * @return void
     */
    private function authenticate(string $user, #[\SensitiveParameter] string $password): void
    {
        if (!empty($this->capabilities['AUTH']['PLAIN'])) {
            $response = $this->authenticateSasl('PLAIN', ["\0" . $user . "\0" . $password]);
        } elseif (!empty($this->capabilities['AUTH']['LOGIN'])) {
            $response = $this->authenticateSasl('LOGIN', [$user, $password]);
        } elseif (!empty($this->capabilities['LOGINDISABLED'])) {
            throw new Exception('The server does not allow logging in on an unencrypted connection, use ssl://');
        } else {
            $response = $this->command('LOGIN ' . $this->string($user) . ' ' . $this->string($password));
        }

        // Capabilities often change once logged in
        if (!$this->updateCapabilities($response['code'], $response['untagged'])) {
            $this->capability();
        }
    }

    /**
     * Log in with a SASL mechanism.
     *
     * @param string       $mechanism SASL mechanism
     * @param list<string> $responses Answers to the server's challenges, in order. With
     *                                SASL-IR the first one is sent along with the command
     *
     * @throws Exception If the login fails
     *
     * @return Response
     */
    private function authenticateSasl(string $mechanism, #[\SensitiveParameter] array $responses): array
    {
        $tag = $this->nextTag();
        $command = $tag . ' AUTHENTICATE ' . $mechanism;
        if (!empty($this->capabilities['SASL-IR'])) {
            $command .= ' ' . (base64_encode((string) array_shift($responses)) ?: '=');
        }
        $this->write($command . "\r\n");

        while (true) {
            $response = $this->readResponse($tag, true);
            if (!$response['continuation']) {
                return $response;
            }

            // Out of answers, cancel (the server then fails the command)
            $answer = array_shift($responses);
            $this->write(($answer === null ? '*' : base64_encode($answer)) . "\r\n");
        }
    }

    /**
     * Keep connection alive during a period of inactivity.
     *
     * @throws Exception
     *
     * @return void
     */
    public function noop(): void
    {
        $this->command('NOOP');
    }

    /**
     * Open a mailbox.
     *
     * @param string $mailbox  Name of mailbox to be selected
     * @param bool   $readOnly Whether to open it in read only mode (EXAMINE)
     *
     * @throws Exception
     *
     * @return array{
     *     readonly: bool,
     *     flags?: array<string, true>,
     *     permanentflags?: array<string, true>,
     *     exists?: int,
     *     recent?: int,
     *     unseen?: int,
     *     uidvalidity?: int,
     *     uidnext?: int,
     *     highestmodseq?: int,
     * } The flags in the mailbox, and other properties of it
     */
    public function select(string $mailbox = 'INBOX', bool $readOnly = false): array
    {
        // A failed SELECT leaves no mailbox selected
        $this->selected = false;
        $response = $this->command(($readOnly ? 'EXAMINE ' : 'SELECT ') . $this->mailbox($mailbox));
        $this->selected = true;

        $return = ['readonly' => stripos($response['code'], 'READ-ONLY') === 0];
        foreach ($response['untagged'] as $line) {
            if (preg_match('/^\* FLAGS \(([^)]*)\)/i', $line, $matches)) {
                $return['flags'] = $this->flagList($matches[1]);
            } elseif (preg_match('/^\* OK \[PERMANENTFLAGS \(([^)]*)\)\]/i', $line, $matches)) {
                $return['permanentflags'] = $this->flagList($matches[1]);
            } elseif (preg_match('/^\* ([0-9]+) EXISTS\b/i', $line, $matches)) {
                $return['exists'] = (int) $matches[1];
            } elseif (preg_match('/^\* ([0-9]+) RECENT\b/i', $line, $matches)) {
                $return['recent'] = (int) $matches[1];
            } elseif (preg_match('/^\* OK \[UNSEEN ([0-9]+)\]/i', $line, $matches)) {
                $return['unseen'] = (int) $matches[1];
            } elseif (preg_match('/^\* OK \[UIDVALIDITY ([0-9]+)\]/i', $line, $matches)) {
                $return['uidvalidity'] = (int) $matches[1];
            } elseif (preg_match('/^\* OK \[UIDNEXT ([0-9]+)\]/i', $line, $matches)) {
                $return['uidnext'] = (int) $matches[1];
            } elseif (preg_match('/^\* OK \[HIGHESTMODSEQ ([0-9]+)\]/i', $line, $matches)) {
                $return['highestmodseq'] = (int) $matches[1];
            }
        }

        return $return;
    }

    /**
     * Create a mailbox.
     *
     * @param string $mailbox Name of mailbox to create
     *
     * @throws Exception
     *
     * @return void
     */
    public function create(string $mailbox): void
    {
        $this->command('CREATE ' . $this->mailbox($mailbox));
    }

    /**
     * Delete mailbox.
     *
     * @param string $mailbox Name of mailbox to delete
     *
     * @throws Exception
     *
     * @return void
     */
    public function delete(string $mailbox): void
    {
        $this->command('DELETE ' . $this->mailbox($mailbox));
    }

    /**
     * Rename an existing mailbox.
     *
     * @param string $mailbox    Name of mailbox to rename
     * @param string $mailboxNew New name for mailbox
     *
     * @throws Exception
     *
     * @return void
     */
    public function rename(string $mailbox, string $mailboxNew): void
    {
        $this->command('RENAME ' . $this->mailbox($mailbox) . ' ' . $this->mailbox($mailboxNew));
    }

    /**
     * Subscribe to a mailbox.
     *
     * @param string $mailbox Name of mailbox to subscribe to
     *
     * @throws Exception
     *
     * @return void
     */
    public function subscribe(string $mailbox): void
    {
        $this->command('SUBSCRIBE ' . $this->mailbox($mailbox));
    }

    /**
     * Unsubscribe from a mailbox.
     *
     * @param string $mailbox Name of mailbox to unsubscribe from
     *
     * @throws Exception
     *
     * @return void
     */
    public function unsubscribe(string $mailbox): void
    {
        $this->command('UNSUBSCRIBE ' . $this->mailbox($mailbox));
    }

    /**
     * Query for existing mailboxes.
     *
     * @param string $mailbox Reference mailbox
     * @param string $search  Search string, * and % are wildcards (see rfc3501 6.3.8)
     * @param bool   $lsub    Whether to list subscribed mailboxes
     *
     * @throws Exception
     *
     * @return list<array{attributes: array<string, true>, delimiter: ?string, name: string}>
     *         Mailboxes sorted by name; the delimiter is null if there is no hierarchy
     */
    public function listMailboxes(string $mailbox = '', string $search = '*', bool $lsub = false): array
    {
        $type = $lsub ? 'LSUB' : 'LIST';
        $response = $this->command($type . ' ' . $this->mailbox($mailbox) . ' ' . $this->mailbox($search));

        $mailboxes = [];
        foreach ($response['untagged'] as $line) {
            if (!preg_match('/^\* ' . $type . ' /i', $line, $matches)) {
                continue;
            }

            [$attributes, $delimiter, $name] = $this->parseLine($line, strlen($matches[0])) + [[], null, ''];
            $mailboxes[] = [
                'attributes' => array_fill_keys($this->stringList($attributes), true),
                'delimiter'  => is_string($delimiter) ? $delimiter : null,
                'name'       => mb_convert_encoding($this->toString($name), 'UTF-8', 'UTF7-IMAP'),
            ];
        }

        usort($mailboxes, fn (array $a, array $b): int => strcoll($a['name'], $b['name']));

        return $mailboxes;
    }

    /**
     * Get mailbox status.
     *
     * @param string $mailbox Name of mailbox to get status from
     * @param string $item    Status items separated by space, e.g. "MESSAGES UNSEEN" (see rfc3501 6.3.10)
     *
     * @throws Exception
     *
     * @return array<string, int> The key is the item, in lower case
     */
    public function status(string $mailbox, string $item): array
    {
        $response = $this->command('STATUS ' . $this->mailbox($mailbox) . ' (' . $item . ')');

        $return = [];
        foreach ($response['untagged'] as $line) {
            if (!preg_match('/^\* STATUS /i', $line, $matches)) {
                continue;
            }

            $items = $this->parseLine($line, strlen($matches[0]))[1] ?? [];
            $items = is_array($items) ? array_values($items) : [];
            for ($i = 0; $i + 1 < count($items); $i += 2) {
                $return[strtolower($this->toString($items[$i]))] = (int) $this->toString($items[$i + 1]);
            }
        }

        return $return;
    }

    /**
     * Save an email in a specified mailbox.
     *
     * @param string $mailbox Name of mailbox to append messages to
     * @param string $message Full message header and body, line endings are converted to CRLF
     * @param string $flags   Flags separated by space
     *
     * @throws Exception
     *
     * @return ?int The UID the message got, if the server says (UIDPLUS)
     */
    public function append(string $mailbox, string $message, string $flags = ''): ?int
    {
        $message = (string) preg_replace('/\r?\n/', "\r\n", $message);
        $response = $this->command(
            'APPEND ' . $this->mailbox($mailbox) . ' (' . $flags . ') ' . $this->literal($message)
        );

        if (preg_match('/^APPENDUID [0-9]+ ([0-9]+)/i', $response['code'], $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Run housekeeping on the current mailbox.
     *
     * @throws Exception
     *
     * @return void
     */
    public function check(): void
    {
        $this->requireSelected();
        $this->command('CHECK');
    }

    /**
     * Delete messages flagged with \Deleted and close mailbox.
     *
     * @throws Exception
     *
     * @return void
     */
    public function close(): void
    {
        $this->requireSelected();
        $this->command('CLOSE');
        $this->selected = false;
    }

    /**
     * Delete messages flagged with \Deleted.
     *
     * @throws Exception
     *
     * @return list<int> Sequence numbers of the deleted messages, in the order the server reported them
     */
    public function expunge(): array
    {
        $this->requireSelected();
        $response = $this->command('EXPUNGE');

        $expunged = [];
        foreach ($response['untagged'] as $line) {
            if (preg_match('/^\* ([0-9]+) EXPUNGE\b/i', $line, $matches)) {
                $expunged[] = (int) $matches[1];
            }
        }

        return $expunged;
    }

    /**
     * Search the current mailbox for messages that match the given search criteria.
     *
     * @param string $criteria Searching criteria (see rfc3501 6.4.4), sent as is
     * @param bool   $uid      Whether to return UIDs instead of sequence numbers
     *
     * @throws Exception
     *
     * @return list<int> Matching message numbers (or UIDs)
     */
    public function search(string $criteria, bool $uid = false): array
    {
        $this->requireSelected();

        // Only name a charset when needed (servers don't have to support UTF-8), and not twice
        $charset = '';
        if (preg_match('/[\x80-\xFF]/', $criteria) && !preg_match('/^\s*CHARSET\s/i', $criteria)) {
            $charset = 'CHARSET UTF-8 ';
        }
        $response = $this->command(($uid ? 'UID ' : '') . 'SEARCH ' . $charset . $criteria);

        $ids = [];
        foreach ($response['untagged'] as $line) {
            // A character class, a repeated group runs PCRE out of stack on long lists
            if (preg_match('/^\* SEARCH([ 0-9]*)/i', $line, $matches)) {
                foreach (preg_split('/ /', $matches[1], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $id) {
                    $ids[] = (int) $id;
                }
            }
        }

        return $ids;
    }

    /**
     * Retrieves data associated with messages in the mailbox.
     *
     * Each message is an array of the returned data items, by name, e.g.
     * UID, FLAGS, INTERNALDATE, RFC822.SIZE, ENVELOPE, BODYSTRUCTURE and
     * BODY[1.2]. UID and RFC822.SIZE are ints, FLAGS is like ['\Seen' =>
     * true], ENVELOPE and BODYSTRUCTURE are described with named fields
     * (see envelope() and bodyStructure()), anything else is as sent by
     * the server, e.g. a string for BODY[...]. Updates the server sends on
     * its own about other messages are left out.
     *
     * @param string $msgSet Message(s) to fetch, e.g. "1:*" or "2,4:7"
     * @param string $data   Atom or a parenthesized list (see rfc3501 6.4.5), use BODY.PEEK[...] to not mark
     *                       messages as seen
     * @param bool   $uid    Whether $msgSet is UIDs; the result is then keyed by UID
     *
     * @throws Exception
     *
     * @return array<int, array<string, mixed>> Data items for each message, keyed by sequence number (or UID)
     */
    public function fetch(string $msgSet, string $data, bool $uid = false): array
    {
        $this->requireSelected();
        $response = $this->command(($uid ? 'UID ' : '') . 'FETCH ' . $msgSet . ' ' . $data);

        // Some servers report messages that could not be fetched like this, but still answer OK
        foreach ($response['untagged'] as $line) {
            if (preg_match('/^\* NO\b/i', $line)) {
                throw new Exception(rtrim($line));
            }
        }

        return $this->fetchResults($response['untagged'], $msgSet, $uid);
    }

    /**
     * Update message flags.
     *
     * @param string $msgSet Message(s) to update
     * @param string $action FLAGS, +FLAGS or -FLAGS to set, add or remove; add .SILENT to not get the
     *                       flags back (see rfc3501 6.4.6)
     * @param string $flags  Flags separated by space
     * @param bool   $uid    Whether $msgSet is UIDs; the result is then keyed by UID
     *
     * @throws Exception
     *
     * @return array<int, array<string, mixed>> The updated flags, in the same form as fetch()
     */
    public function store(string $msgSet, string $action, string $flags, bool $uid = false): array
    {
        $this->requireSelected();
        $response = $this->command(($uid ? 'UID ' : '') . 'STORE ' . $msgSet . ' ' . $action . ' (' . $flags . ')');

        return $this->fetchResults($response['untagged'], $msgSet, $uid);
    }

    /**
     * Copy the specified message(s) to a specified mailbox.
     *
     * @param string $msgSet  Message(s) to copy
     * @param string $mailbox Name of mailbox to copy messages to
     * @param bool   $uid     Whether $msgSet is UIDs
     *
     * @throws Exception
     *
     * @return void
     */
    public function copy(string $msgSet, string $mailbox, bool $uid = false): void
    {
        $this->requireSelected();
        $this->command(($uid ? 'UID ' : '') . 'COPY ' . $msgSet . ' ' . $this->mailbox($mailbox));
    }

    /**
     * Move the specified message(s) to a specified mailbox.
     *
     * Uses MOVE if the server supports it (rfc6851). Otherwise the messages
     * are copied, flagged \Deleted and expunged, and unless the server
     * supports UIDPLUS that expunge also removes other messages flagged
     * \Deleted.
     *
     * @param string $msgSet  Message(s) to move
     * @param string $mailbox Name of mailbox to move messages to
     * @param bool   $uid     Whether $msgSet is UIDs
     *
     * @throws Exception
     *
     * @return void
     */
    public function move(string $msgSet, string $mailbox, bool $uid = false): void
    {
        $this->requireSelected();

        if (!empty($this->capabilities['MOVE'])) {
            $this->command(($uid ? 'UID ' : '') . 'MOVE ' . $msgSet . ' ' . $this->mailbox($mailbox));

            return;
        }

        if (!$uid) {
            // Use the UIDs: the server may report expunges during COPY, which would
            // change the sequence numbers before the STORE (it can't during FETCH)
            $uids = array_filter(array_column($this->fetch($msgSet, '(UID)'), 'UID'), 'is_int');
            if (!$uids) {
                return;
            }
            $msgSet = implode(',', $uids);
        }

        $this->copy($msgSet, $mailbox, true);
        $this->store($msgSet, '+FLAGS.SILENT', '\Deleted', true);
        if (!empty($this->capabilities['UIDPLUS'])) {
            $this->command('UID EXPUNGE ' . $msgSet);

            return;
        }

        $this->expunge();
    }

    /**
     * @throws Exception
     *
     * @return void
     */
    private function requireSelected(): void
    {
        if (!$this->selected) {
            throw new Exception('Open mailbox first');
        }
    }

    /**
     * Turn the FETCH responses among $lines into data items by name.
     *
     * @param list<string> $lines  Untagged responses
     * @param string       $msgSet The messages asked for, the server may send updates on others
     * @param bool         $byUid  Whether $msgSet is UIDs, the result is then keyed by UID
     *
     * @throws Exception
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchResults(array $lines, string $msgSet, bool $byUid): array
    {
        $requested = $this->messageSetFilter($msgSet);
        $messages = [];
        foreach ($lines as $line) {
            if (!preg_match('/^\* ([0-9]+) FETCH /i', $line, $matches)) {
                continue;
            }

            $list = $this->parseLine($line, strlen($matches[0]))[0] ?? null;
            if (!is_array($list)) {
                throw new Exception('Could not parse the server response: ' . substr(rtrim($line), 0, 200));
            }

            $items = [];
            for ($i = 0; $i + 1 < count($list); $i += 2) {
                $name = strtoupper($this->toString($list[$i]));
                $items[$name] = $this->fetchItem($name, $list[$i + 1]);
            }

            $key = $byUid ? ($items['UID'] ?? null) : (int) $matches[1];
            if (!is_int($key) || !$requested($key)) {
                // An update the server sent on its own, e.g. flags changed by another client
                continue;
            }
            $messages[$key] = $items + ($messages[$key] ?? []);
        }

        return $messages;
    }

    /**
     * Make a test for whether a number is in a message set like "1,3:5,7:*".
     *
     * "*" (the last message) is taken as no limit, and a set that can't be
     * read this way (e.g. "$") matches every message.
     *
     * @param string $msgSet
     *
     * @return \Closure(int): bool
     */
    private function messageSetFilter(string $msgSet): \Closure
    {
        $numbers = [];
        $ranges = [];
        foreach (preg_match('/^[0-9*:,]+$/', $msgSet) ? explode(',', $msgSet) : ['*'] as $range) {
            if ($range === '*') {
                return fn (int $number): bool => true;
            }

            $bounds = array_map(
                fn (string $bound): int => $bound === '*' ? PHP_INT_MAX : (int) $bound,
                explode(':', $range)
            );
            if (count($bounds) === 1) {
                $numbers[$bounds[0]] = true;

                continue;
            }
            $ranges[] = [min($bounds), max($bounds)];
        }

        return function (int $number) use ($numbers, $ranges): bool {
            if (isset($numbers[$number])) {
                return true;
            }
            foreach ($ranges as [$low, $high]) {
                if ($number >= $low && $number <= $high) {
                    return true;
                }
            }

            return false;
        };
    }

    /**
     * Decode the value of a FETCH data item.
     *
     * @param string $name  Name of the data item
     * @param mixed  $value The parsed value
     *
     * @return mixed
     */
    private function fetchItem(string $name, mixed $value): mixed
    {
        switch ($name) {
            case 'UID':
            case 'RFC822.SIZE':
                return (int) $this->toString($value);
            case 'MODSEQ':
                return (int) $this->toString(is_array($value) ? ($value[0] ?? '') : $value);
            case 'FLAGS':
                return array_fill_keys($this->stringList($value), true);
            case 'ENVELOPE':
                return $this->envelope(is_array($value) ? $value : []);
            case 'BODY':
            case 'BODYSTRUCTURE':
                return $this->bodyStructure(is_array($value) ? $value : []);
        }

        return $value;
    }

    /**
     * Name the fields of an ENVELOPE.
     *
     * Addresses are lists of name, adl (source route), mailbox and host.
     * Strings are as in the message header, use mb_decode_mimeheader() to
     * decode words like =?UTF-8?Q?...?=.
     *
     * @param array<mixed> $envelope
     *
     * @return array{
     *     date: ?string,
     *     subject: ?string,
     *     from: list<Address>,
     *     sender: list<Address>,
     *     'reply-to': list<Address>,
     *     to: list<Address>,
     *     cc: list<Address>,
     *     bcc: list<Address>,
     *     'in-reply-to': ?string,
     *     'message-id': ?string,
     * }
     */
    private function envelope(array $envelope): array
    {
        $addresses = [];
        foreach ([2 => 'from', 3 => 'sender', 4 => 'reply-to', 5 => 'to', 6 => 'cc', 7 => 'bcc'] as $index => $field) {
            $addresses[$field] = [];
            foreach (is_array($envelope[$index] ?? null) ? $envelope[$index] : [] as $address) {
                $address = is_array($address) ? $address : [];
                $addresses[$field][] = [
                    'name'    => $this->nullableString($address[0] ?? null),
                    'adl'     => $this->nullableString($address[1] ?? null),
                    'mailbox' => $this->nullableString($address[2] ?? null),
                    'host'    => $this->nullableString($address[3] ?? null),
                ];
            }
        }

        return [
            'date'        => $this->nullableString($envelope[0] ?? null),
            'subject'     => $this->nullableString($envelope[1] ?? null),
            'from'        => $addresses['from'],
            'sender'      => $addresses['sender'],
            'reply-to'    => $addresses['reply-to'],
            'to'          => $addresses['to'],
            'cc'          => $addresses['cc'],
            'bcc'         => $addresses['bcc'],
            'in-reply-to' => $this->nullableString($envelope[8] ?? null),
            'message-id'  => $this->nullableString($envelope[9] ?? null),
        ];
    }

    /**
     * Name the fields of a BODYSTRUCTURE.
     *
     * Every part has a type, subtype, parameters (e.g. charset), and the
     * section to fetch it with, e.g. BODY.PEEK[1.2]. Multiparts have their
     * parts under parts; other parts have id, description, encoding and
     * size, text parts lines, and message/rfc822 parts the envelope and
     * body of the attached message.
     *
     * @param array<mixed> $part          The parsed structure
     * @param string       $section       Section number of this part. For the body of a message: the
     *                                    message's own section ('' for the message being fetched)
     * @param bool         $isMessageBody Whether this is the body of a message
     *
     * @return array<string, mixed>
     */
    private function bodyStructure(array $part, string $section = '', bool $isMessageBody = true): array
    {
        if (is_array($part[0] ?? null)) {
            // Multipart: the parts, then subtype and extension data
            $parts = [];
            $index = 0;
            while (is_array($part[$index] ?? null)) {
                $parts[] = $this->bodyStructure($part[$index], ltrim($section . '.' . ($index + 1), '.'), false);
                $index++;
            }

            return [
                'type'        => 'multipart',
                'subtype'     => strtolower($this->toString($part[$index] ?? '')),
                'parameters'  => $this->parameters($part[$index + 1] ?? null),
                'disposition' => $this->disposition($part[$index + 2] ?? null),
                'language'    => $part[$index + 3] ?? null,
                'location'    => $part[$index + 4] ?? null,
                'section'     => $section,
                'parts'       => $parts,
            ];
        }

        // A message that isn't multipart has its body as part 1
        if ($isMessageBody) {
            $section = ltrim($section . '.1', '.');
        }

        $type = strtolower($this->toString($part[0] ?? ''));
        $subtype = strtolower($this->toString($part[1] ?? ''));
        $structure = [
            'type'        => $type,
            'subtype'     => $subtype,
            'parameters'  => $this->parameters($part[2] ?? null),
            'id'          => $this->nullableString($part[3] ?? null),
            'description' => $this->nullableString($part[4] ?? null),
            'encoding'    => strtolower($this->toString($part[5] ?? '')),
            'size'        => (int) $this->toString($part[6] ?? ''),
            'section'     => $section,
        ];

        $extension = 7;
        if ($type === 'text') {
            $structure['lines'] = (int) $this->toString($part[7] ?? '');
            $extension = 8;
        } elseif ($type === 'message' && $subtype === 'rfc822') {
            $structure['envelope'] = $this->envelope(is_array($part[7] ?? null) ? $part[7] : []);
            $structure['body'] = $this->bodyStructure(is_array($part[8] ?? null) ? $part[8] : [], $section);
            $structure['lines'] = (int) $this->toString($part[9] ?? '');
            $extension = 10;
        }

        return $structure + [
            'md5'         => $this->nullableString($part[$extension] ?? null),
            'disposition' => $this->disposition($part[$extension + 1] ?? null),
            'language'    => $part[$extension + 2] ?? null,
            'location'    => $part[$extension + 3] ?? null,
        ];
    }

    /**
     * Turn a parameter list like ("CHARSET" "utf-8") into ['charset' => 'utf-8'].
     *
     * @param mixed $list
     *
     * @return array<string, string>
     */
    private function parameters(mixed $list): array
    {
        $list = is_array($list) ? array_values($list) : [];
        $parameters = [];
        for ($i = 0; $i + 1 < count($list); $i += 2) {
            $parameters[strtolower($this->toString($list[$i]))] = $this->toString($list[$i + 1]);
        }

        return $parameters;
    }

    /**
     * Name the fields of a content disposition like ("attachment" ("FILENAME" "a.pdf")).
     *
     * @param mixed $disposition
     *
     * @return ?array{type: string, parameters: array<string, string>}
     */
    private function disposition(mixed $disposition): ?array
    {
        if (!is_array($disposition)) {
            return null;
        }

        return [
            'type'       => strtolower($this->toString($disposition[0] ?? '')),
            'parameters' => $this->parameters($disposition[1] ?? null),
        ];
    }

    /**
     * Turn a space separated list of flags into ['\Seen' => true, ...].
     *
     * @param string $flags
     *
     * @return array<string, true>
     */
    private function flagList(string $flags): array
    {
        return array_fill_keys(preg_split('/\s+/', $flags, -1, PREG_SPLIT_NO_EMPTY) ?: [], true);
    }

    /**
     * Parse the data in a response line.
     *
     * Parenthesized lists become arrays, quoted strings and literals become
     * strings, NIL becomes null and other atoms (numbers, flags, BODY[...]
     * etc.) become strings.
     *
     * @param string $line   The response line, with its literals
     * @param int    $offset Where the data starts
     *
     * @throws Exception
     *
     * @return list<mixed>
     */
    private function parseLine(string $line, int $offset = 0): array
    {
        $values = [];
        while (true) {
            $offset += strspn($line, ' ', $offset);
            if (in_array($line[$offset] ?? "\n", ["\r", "\n"], true)) {
                return $values;
            }
            $values[] = $this->parseValue($line, $offset);
        }
    }

    /**
     * Parse one value at $offset of a response line and move past it.
     *
     * @param string $line   The response line, with its literals
     * @param int    $offset Where the value starts
     *
     * @throws Exception
     *
     * @return mixed
     */
    private function parseValue(string $line, int &$offset): mixed
    {
        if (($line[$offset] ?? '') === '(') {
            $offset++;
            $list = [];
            while (true) {
                $offset += strspn($line, ' ', $offset);
                if (($line[$offset] ?? '') === ')') {
                    $offset++;

                    return $list;
                }
                $list[] = $this->parseValue($line, $offset);
            }
        }

        // Possessive quantifiers, so long strings don't run PCRE out of stack
        if (preg_match('/"((?:[^"\\\\\r\n]++|\\\\.)*+)"/A', $line, $matches, 0, $offset)) {
            $offset += strlen($matches[0]);

            return preg_replace('/\\\\(.)/s', '$1', $matches[1]);
        }

        // Literal: {length} (~{length} for binary), line break, then that many bytes
        if (preg_match('/~?\{([0-9]+)\}\r?\n/A', $line, $matches, 0, $offset)) {
            $offset += strlen($matches[0]);
            $literal = substr($line, $offset, (int) $matches[1]);
            $offset += (int) $matches[1];

            return $literal;
        }

        // Atom: NIL, a number, a flag, a mailbox name, etc. Only the section of
        // BODY[...] and BINARY[...] items can contain spaces and parentheses.
        if (preg_match(
            '/(?:BODY|BINARY(?:\.SIZE)?)(?:\.PEEK)?\[[^\]]*+\](?:<[0-9.]++>)?|[^\s()"{]++/Ai',
            $line,
            $matches,
            0,
            $offset
        )) {
            $offset += strlen($matches[0]);

            return strtoupper($matches[0]) === 'NIL' ? null : $matches[0];
        }

        throw new Exception('Could not parse the server response: ' . substr(rtrim($line), $offset, 200));
    }

    /**
     * @param mixed $value A parsed value
     *
     * @return string
     */
    private function toString(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * @param mixed $value A parsed value
     *
     * @return ?string
     */
    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * The strings in a parsed list.
     *
     * @param mixed $list A parsed value
     *
     * @return list<string>
     */
    private function stringList(mixed $list): array
    {
        return array_values(array_filter(is_array($list) ? $list : [], 'is_string'));
    }
}
