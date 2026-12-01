<?php namespace AJenbo\Imap\Tests;

use AJenbo\Imap;
use AJenbo\Imap\Exception;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;

final class ImapTest extends TestCase
{
    /** Greeting and a successful login, tag 1 */
    private const LOGGED_IN = "* OK [CAPABILITY IMAP4rev1 SASL-IR AUTH=PLAIN] Ready\r\n"
        . "1 OK [CAPABILITY IMAP4rev1] Logged in\r\n";

    /** @var resource|null The fake server's end of the connection */
    private $server;

    /** The client, kept until the test is done so it doesn't log out early */
    private ?Imap $imap = null;

    protected function tearDown(): void
    {
        $this->imap?->logout();
        $this->imap = null;
        if (is_resource($this->server)) {
            fclose($this->server);
        }
    }

    /**
     * Connect to a fake server that sends $responses, whatever the client
     * says. The client's tags count up from 1.
     *
     * @param bool $hangUp Close the connection once $responses are sent
     */
    private function connect(
        string $responses,
        string $user = 'user',
        #[\SensitiveParameter] string $password = 'pass',
        bool $hangUp = true,
        int $timeout = 5
    ): Imap {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($pair);
        [$client, $server] = $pair;
        $this->server = $server;
        fwrite($server, $responses);
        if ($hangUp) {
            // Reading past the script then fails instead of waiting for the timeout
            stream_socket_shutdown($server, STREAM_SHUT_WR);
        }

        return $this->imap = new TestImap($client, $user, $password, $timeout);
    }

    /**
     * A client that has logged in (tag 1) and selected INBOX (tag 2), the
     * next command gets tag 3.
     */
    private function connectSelected(string $responses, string $capabilities = 'IMAP4rev1'): Imap
    {
        $imap = $this->connect(
            "* OK [CAPABILITY IMAP4rev1 SASL-IR AUTH=PLAIN] Ready\r\n"
            . "1 OK [CAPABILITY " . $capabilities . "] Logged in\r\n"
            . "2 OK [READ-WRITE] Select completed\r\n"
            . $responses
        );
        $imap->select();
        $this->sent();

        return $imap;
    }

    /**
     * What the client has sent since the last call.
     */
    private function sent(): string
    {
        self::assertIsResource($this->server);
        stream_set_blocking($this->server, false);
        $sent = stream_get_contents($this->server);
        stream_set_blocking($this->server, true);
        self::assertIsString($sent);

        return $sent;
    }

    public function testLogsInWithPlainAndInitialResponse(): void
    {
        $imap = $this->connect(
            "* OK [CAPABILITY IMAP4rev1 SASL-IR LITERAL+ AUTH=PLAIN AUTH=LOGIN] Dovecot ready.\r\n"
            . "1 OK [CAPABILITY IMAP4rev1 SASL-IR IDLE MOVE UIDPLUS] Logged in\r\n",
            'anders@example.com',
            '%pass!'
        );

        self::assertSame(
            '1 AUTHENTICATE PLAIN ' . base64_encode("\0anders@example.com\0%pass!") . "\r\n",
            $this->sent()
        );
        self::assertSame(
            ['IMAP4rev1' => true, 'SASL-IR' => true, 'IDLE' => true, 'MOVE' => true, 'UIDPLUS' => true],
            $imap->capabilities
        );
    }

    public function testLogsInWithPlainWithoutInitialResponse(): void
    {
        $this->connect(
            "* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready\r\n"
            . "+ \r\n"
            . "1 OK [CAPABILITY IMAP4rev1] Logged in\r\n"
        );

        self::assertSame("1 AUTHENTICATE PLAIN\r\n" . base64_encode("\0user\0pass") . "\r\n", $this->sent());
    }

    public function testLogsInWithAuthLogin(): void
    {
        $this->connect(
            "* OK [CAPABILITY IMAP4rev1 AUTH=LOGIN] Ready\r\n"
            . "+ VXNlcm5hbWU6\r\n"
            . "+ UGFzc3dvcmQ6\r\n"
            . "1 OK [CAPABILITY IMAP4rev1] Logged in\r\n"
        );

        self::assertSame(
            "1 AUTHENTICATE LOGIN\r\n" . base64_encode('user') . "\r\n" . base64_encode('pass') . "\r\n",
            $this->sent()
        );
    }

    public function testLoginCommandQuotesCredentials(): void
    {
        $this->connect(
            "* OK [CAPABILITY IMAP4rev1] Ready\r\n"
            . "1 OK [CAPABILITY IMAP4rev1] Logged in\r\n",
            'us"er',
            'pa\\ss %*'
        );

        self::assertSame("1 LOGIN \"us\\\"er\" \"pa\\\\ss %*\"\r\n", $this->sent());
    }

    public function testLoginCommandSendsEightBitPasswordAsLiteral(): void
    {
        $this->connect(
            "* OK [CAPABILITY IMAP4rev1] Ready\r\n"
            . "+ Ready for literal data\r\n"
            . "1 OK [CAPABILITY IMAP4rev1] Logged in\r\n",
            'user',
            'blåbær'
        );

        self::assertSame("1 LOGIN \"user\" {8}\r\nblåbær\r\n", $this->sent());
    }

    public function testLiteralPlusDoesNotWaitForTheServer(): void
    {
        $this->connect(
            "* OK [CAPABILITY IMAP4rev1 LITERAL+] Ready\r\n"
            . "1 OK [CAPABILITY IMAP4rev1] Logged in\r\n",
            'user',
            'blåbær'
        );

        self::assertSame("1 LOGIN \"user\" {8+}\r\nblåbær\r\n", $this->sent());
    }

    public function testRefusesToLogInWhenTheServerDisallowsIt(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('use ssl://');

        $this->connect("* OK [CAPABILITY IMAP4rev1 STARTTLS LOGINDISABLED] Ready\r\n");
    }

    public function testFailedLoginThrows(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('1 NO [AUTHENTICATIONFAILED] Authentication failed.');

        $this->connect(
            "* OK [CAPABILITY IMAP4rev1 SASL-IR AUTH=PLAIN] Ready\r\n"
            . "1 NO [AUTHENTICATIONFAILED] Authentication failed.\r\n"
        );
    }

    #[RequiresPhp('>= 8.2.0')]
    public function testFailedLoginKeepsThePasswordOutOfTheTrace(): void
    {
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        // Show string arguments in full, or a leaked password would be cut down to '...' and go unnoticed
        $maxLen = ini_set('zend.exception_string_param_max_len', '1000000');
        try {
            $this->connect(
                "* OK [CAPABILITY IMAP4rev1] Ready\r\n1 NO [AUTHENTICATIONFAILED] Authentication failed.\r\n",
                'user',
                'hunter2'
            );
            self::fail('The login did not fail');
        } catch (Exception $exception) {
            $trace = $exception->getTraceAsString();
            self::assertStringContainsString('SensitiveParameterValue', $trace);
            self::assertStringNotContainsString('hunter2', $trace);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
            ini_set('zend.exception_string_param_max_len', (string) $maxLen);
        }
    }

    public function testPreauthSkipsLogin(): void
    {
        $imap = $this->connect("* PREAUTH [CAPABILITY IMAP4rev1] Logged in as user\r\n");

        self::assertSame('', $this->sent());
        self::assertSame(['IMAP4rev1' => true], $imap->capabilities);
    }

    public function testThrowsIfTheServerSaysBye(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The server refused the connection: * BYE Too many connections');

        $this->connect("* BYE Too many connections\r\n");
    }

    public function testAsksForCapabilitiesWhenNotGiven(): void
    {
        $imap = $this->connect(
            "* OK Ready\r\n"
            . "* CAPABILITY IMAP4rev1 AUTH=PLAIN SASL-IR\r\n"
            . "1 OK Capability completed\r\n"
            . "2 OK Logged in\r\n"
            . "* CAPABILITY IMAP4rev1 MOVE\r\n"
            . "3 OK Capability completed\r\n"
        );

        self::assertSame(
            "1 CAPABILITY\r\n2 AUTHENTICATE PLAIN " . base64_encode("\0user\0pass") . "\r\n3 CAPABILITY\r\n",
            $this->sent()
        );
        self::assertSame(['IMAP4rev1' => true, 'MOVE' => true], $imap->capabilities);
    }

    public function testSelect(): void
    {
        $imap = $this->connect(
            self::LOGGED_IN
            . "* FLAGS (\\Answered \\Flagged \\Deleted \\Seen \\Draft)\r\n"
            . "* OK [PERMANENTFLAGS (\\Answered \\Flagged \\Deleted \\Seen \\Draft \\*)] Flags permitted.\r\n"
            . "* 172 EXISTS\r\n"
            . "* 1 RECENT\r\n"
            . "* OK [UNSEEN 12] Message 12 is first unseen\r\n"
            . "* OK [UIDVALIDITY 3857529045] UIDs valid\r\n"
            . "* OK [UIDNEXT 4392] Predicted next UID\r\n"
            . "2 OK [READ-WRITE] SELECT completed\r\n"
            . "3 OK [READ-ONLY] EXAMINE completed\r\n"
        );
        $this->sent();

        $flags = ['\Answered' => true, '\Flagged' => true, '\Deleted' => true, '\Seen' => true, '\Draft' => true];
        self::assertSame(
            [
                'readonly'       => false,
                'flags'          => $flags,
                'permanentflags' => $flags + ['\*' => true],
                'exists'         => 172,
                'recent'         => 1,
                'unseen'         => 12,
                'uidvalidity'    => 3857529045,
                'uidnext'        => 4392,
            ],
            $imap->select('Blåbær')
        );
        self::assertSame(['readonly' => true], $imap->select('INBOX', true));
        self::assertSame("2 SELECT \"Bl&AOU-b&AOY-r\"\r\n3 EXAMINE \"INBOX\"\r\n", $this->sent());
    }

    public function testListMailboxes(): void
    {
        $imap = $this->connect(
            self::LOGGED_IN
            . "* LIST (\\HasNoChildren \\Junk) \".\" \"INBOX.Spam\"\r\n"
            . "* LIST (\\HasChildren) \".\" INBOX\r\n"
            . "* LIST (\\HasNoChildren) \".\" {14}\r\nINBOX.\"Quoted\"\r\n"
            . "* LIST (\\Noselect) NIL \"\"\r\n"
            . "* LIST () \".\" \"INBOX.Bl&AOU-b&AOY-r\"\r\n"
            . "2 OK List completed\r\n"
        );
        $this->sent();

        self::assertSame(
            [
                ['attributes' => ['\Noselect' => true], 'delimiter' => null, 'name' => ''],
                ['attributes' => ['\HasChildren' => true], 'delimiter' => '.', 'name' => 'INBOX'],
                ['attributes' => ['\HasNoChildren' => true], 'delimiter' => '.', 'name' => 'INBOX."Quoted"'],
                ['attributes' => [], 'delimiter' => '.', 'name' => 'INBOX.Blåbær'],
                ['attributes' => ['\HasNoChildren' => true, '\Junk' => true], 'delimiter' => '.', 'name' => 'INBOX.Spam'],
            ],
            $imap->listMailboxes()
        );
        self::assertSame("2 LIST \"\" \"*\"\r\n", $this->sent());
    }

    public function testStatus(): void
    {
        $imap = $this->connect(
            self::LOGGED_IN
            . "* STATUS INBOX (MESSAGES 231 UIDNEXT 44292 UNSEEN 3)\r\n"
            . "2 OK Status completed\r\n"
        );
        $this->sent();

        self::assertSame(
            ['messages' => 231, 'uidnext' => 44292, 'unseen' => 3],
            $imap->status('INBOX', 'MESSAGES UIDNEXT UNSEEN')
        );
        self::assertSame("2 STATUS \"INBOX\" (MESSAGES UIDNEXT UNSEEN)\r\n", $this->sent());
    }

    public function testSearch(): void
    {
        $imap = $this->connectSelected(
            "* SEARCH 2 84 882\r\n3 OK Search completed\r\n"
            . "* SEARCH\r\n4 OK Search completed\r\n"
            . "* SEARCH 4827 (MODSEQ 917162500)\r\n5 OK Search completed\r\n"
        );

        self::assertSame([2, 84, 882], $imap->search('FLAGGED SINCE 1-Feb-1994'));
        self::assertSame([], $imap->search('SUBJECT "blåbær"', true));
        self::assertSame([4827], $imap->search('MODSEQ 1'));
        self::assertSame(
            "3 SEARCH FLAGGED SINCE 1-Feb-1994\r\n"
            . "4 UID SEARCH CHARSET UTF-8 SUBJECT \"blåbær\"\r\n"
            . "5 SEARCH MODSEQ 1\r\n",
            $this->sent()
        );
    }

    public function testFetch(): void
    {
        $header = "From: Terry Gray <gray@cac.washington.edu>\r\nSubject: IMAP4rev1 WG mtg summary and minutes\r\n\r\n";
        // Lines in a literal that look like responses must not end the response
        $text = "* NO this is not a response\r\n3 OK and neither is this\r\n{5}\r\nhello\r\n";
        $imap = $this->connectSelected(
            '* 12 FETCH (UID 4827 FLAGS (\Seen \Flagged) INTERNALDATE "17-Jul-1996 02:44:25 -0700" RFC822.SIZE 4286'
            . ' ENVELOPE ("Wed, 17 Jul 1996 02:23:25 -0700 (PDT)" "IMAP4rev1 WG mtg summary and minutes"'
            . ' (("Terry Gray" NIL "gray" "cac.washington.edu")) (("Terry Gray" NIL "gray" "cac.washington.edu"))'
            . ' (("Terry Gray" NIL "gray" "cac.washington.edu")) ((NIL NIL "imap" "cac.washington.edu"))'
            . ' ((NIL NIL "minutes" "CNRI.Reston.VA.US")("John Klensin" NIL "KLENSIN" "MIT.EDU")) NIL NIL'
            . ' "<B27397-0100000@cac.washington.edu>")'
            . ' BODY[HEADER] {' . strlen($header) . "}\r\n" . $header
            . ' BODY[TEXT] {' . strlen($text) . "}\r\n" . $text . ")\r\n"
            // Sent on its own, e.g. another client changed flags
            . "* 3 FETCH (FLAGS (\\Seen))\r\n"
            . "3 OK Fetch completed\r\n"
        );

        $messages = $imap->fetch(
            '4827',
            '(FLAGS INTERNALDATE RFC822.SIZE ENVELOPE BODY.PEEK[HEADER] BODY.PEEK[TEXT])',
            true
        );

        self::assertSame(
            "3 UID FETCH 4827 (FLAGS INTERNALDATE RFC822.SIZE ENVELOPE BODY.PEEK[HEADER] BODY.PEEK[TEXT])\r\n",
            $this->sent()
        );
        $terry = [['name' => 'Terry Gray', 'adl' => null, 'mailbox' => 'gray', 'host' => 'cac.washington.edu']];
        self::assertSame(
            [
                4827 => [
                    'UID'          => 4827,
                    'FLAGS'        => ['\Seen' => true, '\Flagged' => true],
                    'INTERNALDATE' => '17-Jul-1996 02:44:25 -0700',
                    'RFC822.SIZE'  => 4286,
                    'ENVELOPE'     => [
                        'date'        => 'Wed, 17 Jul 1996 02:23:25 -0700 (PDT)',
                        'subject'     => 'IMAP4rev1 WG mtg summary and minutes',
                        'from'        => $terry,
                        'sender'      => $terry,
                        'reply-to'    => $terry,
                        'to'          => [['name' => null, 'adl' => null, 'mailbox' => 'imap', 'host' => 'cac.washington.edu']],
                        'cc'          => [
                            ['name' => null, 'adl' => null, 'mailbox' => 'minutes', 'host' => 'CNRI.Reston.VA.US'],
                            ['name' => 'John Klensin', 'adl' => null, 'mailbox' => 'KLENSIN', 'host' => 'MIT.EDU'],
                        ],
                        'bcc'         => [],
                        'in-reply-to' => null,
                        'message-id'  => '<B27397-0100000@cac.washington.edu>',
                    ],
                    'BODY[HEADER]' => $header,
                    'BODY[TEXT]'   => $text,
                ],
            ],
            $messages
        );
    }

    public function testFetchBySequenceNumber(): void
    {
        $imap = $this->connectSelected(
            "* 1 FETCH (UID 101 BODY[1] NIL)\r\n"
            . "* 2 FETCH (UID 102 BODY[1] \"Hi \\\"there\\\"\")\r\n"
            . "3 OK Fetch completed\r\n"
        );

        self::assertSame(
            [1 => ['UID' => 101, 'BODY[1]' => null], 2 => ['UID' => 102, 'BODY[1]' => 'Hi "there"']],
            $imap->fetch('1:2', '(UID BODY.PEEK[1])')
        );
        self::assertSame("3 FETCH 1:2 (UID BODY.PEEK[1])\r\n", $this->sent());
    }

    public function testFetchBodyStructure(): void
    {
        // A text/plain message, and a multipart/mixed with an alternative (plain and HTML), a forwarded
        // message that is itself multipart, and a PDF whose name is a literal
        $imap = $this->connectSelected(
            '* 1 FETCH (UID 6 BODYSTRUCTURE ("TEXT" "PLAIN" ("CHARSET" "iso-8859-1") NIL NIL "QUOTED-PRINTABLE" 40 2'
            . " NIL NIL NIL NIL))\r\n"
            . '* 2 FETCH (UID 7 BODYSTRUCTURE ('
            . '(("TEXT" "PLAIN" ("CHARSET" "utf-8") NIL NIL "QUOTED-PRINTABLE" 120 4 NIL NIL NIL NIL)'
            . '("TEXT" "HTML" ("CHARSET" "utf-8") NIL NIL "BASE64" 300 5 NIL NIL NIL NIL)'
            . ' "ALTERNATIVE" ("BOUNDARY" "b2") NIL NIL NIL)'
            . '("MESSAGE" "RFC822" NIL NIL NIL "7BIT" 500 ("Mon, 7 Feb 1994" "Forwarded" NIL NIL NIL NIL NIL NIL NIL NIL)'
            . ' (("TEXT" "PLAIN" ("CHARSET" "us-ascii") NIL NIL "7BIT" 10 1 NIL NIL NIL NIL)'
            . '("IMAGE" "PNG" NIL "<img@example>" NIL "BASE64" 40 NIL NIL NIL NIL) "MIXED" ("BOUNDARY" "b3") NIL NIL NIL)'
            . ' 20 NIL NIL NIL NIL)'
            . '("APPLICATION" "PDF" ("NAME" {12}' . "\r\n" . 'file "x".pdf) NIL NIL "BASE64" 1000'
            . ' NIL ("ATTACHMENT" ("FILENAME" "a\"b.pdf")) NIL NIL)'
            . ' "MIXED" ("BOUNDARY" "b1") NIL NIL NIL))' . "\r\n"
            . "3 OK Fetch completed\r\n"
        );

        $messages = $imap->fetch('6:7', 'BODYSTRUCTURE', true);

        self::assertSame(
            [
                'type'        => 'text',
                'subtype'     => 'plain',
                'parameters'  => ['charset' => 'iso-8859-1'],
                'id'          => null,
                'description' => null,
                'encoding'    => 'quoted-printable',
                'size'        => 40,
                'section'     => '1',
                'lines'       => 2,
                'md5'         => null,
                'disposition' => null,
                'language'    => null,
                'location'    => null,
            ],
            $messages[6]['BODYSTRUCTURE']
        );

        $mixed = $messages[7]['BODYSTRUCTURE'];
        self::assertIsArray($mixed);
        self::assertSame(['multipart', 'mixed', ['boundary' => 'b1'], ''], [
            $mixed['type'],
            $mixed['subtype'],
            $mixed['parameters'],
            $mixed['section'],
        ]);
        self::assertIsArray($mixed['parts']);
        [$alternative, $forwarded, $pdf] = $mixed['parts'];
        self::assertIsArray($alternative);
        self::assertIsArray($forwarded);
        self::assertIsArray($pdf);

        self::assertSame('1', $alternative['section']);
        self::assertIsArray($alternative['parts']);
        self::assertSame(['1.1', '1.2'], array_column($alternative['parts'], 'section'));
        self::assertSame(['plain', 'html'], array_column($alternative['parts'], 'subtype'));
        self::assertSame(['quoted-printable', 'base64'], array_column($alternative['parts'], 'encoding'));

        self::assertSame(['message', 'rfc822', '2', 20], [
            $forwarded['type'],
            $forwarded['subtype'],
            $forwarded['section'],
            $forwarded['lines'],
        ]);
        self::assertIsArray($forwarded['envelope']);
        self::assertSame('Forwarded', $forwarded['envelope']['subject']);
        self::assertIsArray($forwarded['body']);
        self::assertIsArray($forwarded['body']['parts']);
        self::assertSame(['2.1', '2.2'], array_column($forwarded['body']['parts'], 'section'));
        self::assertSame([null, '<img@example>'], array_column($forwarded['body']['parts'], 'id'));

        self::assertSame(['3', ['name' => 'file "x".pdf']], [$pdf['section'], $pdf['parameters']]);
        self::assertSame(['type' => 'attachment', 'parameters' => ['filename' => 'a"b.pdf']], $pdf['disposition']);
    }

    public function testFetchThrowsWhenTheServerCouldNotFetch(): void
    {
        $imap = $this->connectSelected("* NO Invalid message sequence number: 9\r\n3 OK FETCH completed\r\n");

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('* NO Invalid message sequence number: 9');

        $imap->fetch('9', 'FLAGS');
    }

    public function testStore(): void
    {
        $imap = $this->connectSelected("* 12 FETCH (FLAGS (\\Seen \\Deleted) UID 4827)\r\n3 OK Store completed\r\n");

        self::assertSame(
            [4827 => ['FLAGS' => ['\Seen' => true, '\Deleted' => true], 'UID' => 4827]],
            $imap->store('4827', '+FLAGS', '\Deleted', true)
        );
        self::assertSame("3 UID STORE 4827 +FLAGS (\\Deleted)\r\n", $this->sent());
    }

    public function testMoveUsesMoveWhenSupported(): void
    {
        $imap = $this->connectSelected("* 1 EXPUNGE\r\n3 OK Move completed\r\n", 'IMAP4rev1 MOVE');

        $imap->move('4827', 'Arkiv/Blåbær', true);

        self::assertSame("3 UID MOVE 4827 \"Arkiv/Bl&AOU-b&AOY-r\"\r\n", $this->sent());
    }

    public function testMoveFallsBackToCopyAndUidExpunge(): void
    {
        $imap = $this->connectSelected(
            "3 OK Copy completed\r\n4 OK Store completed\r\n* 1 EXPUNGE\r\n5 OK Expunge completed\r\n",
            'IMAP4rev1 UIDPLUS'
        );

        $imap->move('4827', 'Archive', true);

        self::assertSame(
            "3 UID COPY 4827 \"Archive\"\r\n4 UID STORE 4827 +FLAGS.SILENT (\\Deleted)\r\n5 UID EXPUNGE 4827\r\n",
            $this->sent()
        );
    }

    public function testMoveBySequenceNumberWithoutMoveUsesTheUids(): void
    {
        // Another session expunges message 3 during the COPY, so message 5 becomes 4
        $imap = $this->connectSelected(
            "* 5 FETCH (UID 105)\r\n* 6 FETCH (UID 106)\r\n3 OK Fetch completed\r\n"
            . "* 3 EXPUNGE\r\n4 OK Copy completed\r\n"
            . "5 OK Store completed\r\n"
            . "* 4 EXPUNGE\r\n* 4 EXPUNGE\r\n6 OK Expunge completed\r\n"
        );

        $imap->move('5:6', 'Archive');

        self::assertSame(
            "3 FETCH 5:6 (UID)\r\n"
            . "4 UID COPY 105,106 \"Archive\"\r\n"
            . "5 UID STORE 105,106 +FLAGS.SILENT (\\Deleted)\r\n"
            . "6 EXPUNGE\r\n",
            $this->sent()
        );
    }

    public function testFetchIgnoresUpdatesOnOtherMessages(): void
    {
        $imap = $this->connectSelected(
            "* 1 FETCH (FLAGS (\\Seen))\r\n* 2 FETCH (FLAGS ())\r\n* 7 FETCH (FLAGS (\\Seen))\r\n"
            . "3 OK Fetch completed\r\n"
            . "* 4 FETCH (FLAGS ())\r\n* 9 FETCH (FLAGS (\\Seen))\r\n4 OK Fetch completed\r\n"
            . "* 3 FETCH (FLAGS ())\r\n5 OK Fetch completed\r\n"
        );

        self::assertSame([1, 2], array_keys($imap->fetch('1:2', 'FLAGS')));
        self::assertSame([4, 9], array_keys($imap->fetch('2,4:*', 'FLAGS')));
        self::assertSame([3], array_keys($imap->fetch('*', 'FLAGS')));
    }

    public function testSearchWithManyResults(): void
    {
        $ids = range(1, 20000);
        $imap = $this->connectSelected('* SEARCH ' . implode(' ', $ids) . "\r\n3 OK Search completed\r\n");

        self::assertSame($ids, $imap->search('ALL'));
    }

    public function testSearchKeepsTheCharsetGiven(): void
    {
        $imap = $this->connectSelected("* SEARCH 1\r\n3 OK Search completed\r\n");

        $imap->search('CHARSET UTF-8 SUBJECT "blåbær"');

        self::assertSame("3 SEARCH CHARSET UTF-8 SUBJECT \"blåbær\"\r\n", $this->sent());
    }

    public function testLongQuotedStrings(): void
    {
        $subject = str_repeat('Long subject \\"quoted\\" ', 1000);
        $imap = $this->connectSelected(
            '* 1 FETCH (UID 5 ENVELOPE (NIL "' . $subject . '" NIL NIL NIL NIL NIL NIL NIL NIL))' . "\r\n"
            . "3 OK Fetch completed\r\n"
        );

        $envelope = $imap->fetch('5', 'ENVELOPE', true)[5]['ENVELOPE'];

        self::assertIsArray($envelope);
        self::assertSame(str_replace('\\"', '"', $subject), $envelope['subject']);
    }

    public function testAtomsCanContainBrackets(): void
    {
        $imap = $this->connectSelected(
            "* LIST () \".\" Old[2019\r\n3 OK List completed\r\n"
            . "* 1 FETCH (FLAGS (\$a[b \\Seen) UID 5 BODY[HEADER.FIELDS (SUBJECT)] {13}\r\nSubject: Hi\r\n)\r\n"
            . "4 OK Fetch completed\r\n"
        );

        self::assertSame('Old[2019', $imap->listMailboxes()[0]['name']);
        self::assertSame(
            [5 => ['FLAGS' => ['$a[b' => true, '\Seen' => true], 'UID' => 5, 'BODY[HEADER.FIELDS (SUBJECT)]' => "Subject: Hi\r\n"]],
            $imap->fetch('5', '(FLAGS BODY.PEEK[HEADER.FIELDS (SUBJECT)])', true)
        );
    }

    public function testBinaryLiterals(): void
    {
        $imap = $this->connectSelected(
            "* 1 FETCH (UID 5 BINARY[2] ~{5}\r\nAB\0CD FLAGS (\\Seen))\r\n3 OK Fetch completed\r\n"
        );

        self::assertSame(
            [5 => ['UID' => 5, 'BINARY[2]' => "AB\0CD", 'FLAGS' => ['\Seen' => true]]],
            $imap->fetch('5', '(BINARY.PEEK[2] FLAGS)', true)
        );
    }

    public function testStatusTextThatLooksLikeALiteral(): void
    {
        $imap = $this->connectSelected(
            "3 NO [NONEXISTENT] Mailbox doesn't exist: Foo{5}\r\n4 OK Noop completed\r\n"
        );

        try {
            $imap->select('Foo{5}');
            self::fail('select() did not throw');
        } catch (Exception $exception) {
            self::assertSame("3 NO [NONEXISTENT] Mailbox doesn't exist: Foo{5}", $exception->getMessage());
        }
        $imap->noop();

        self::assertSame("3 SELECT \"Foo{5}\"\r\n4 NOOP\r\n", $this->sent());
    }

    public function testAppendWaitsForTheServerBeforeSendingTheMessage(): void
    {
        $imap = $this->connect(
            self::LOGGED_IN
            . "+ Ready for literal data\r\n"
            . "2 OK [APPENDUID 38505 3955] APPEND completed\r\n"
        );
        $this->sent();

        self::assertSame(3955, $imap->append('Sent', "Subject: Hi\n\nHello\n", '\Seen'));

        $message = "Subject: Hi\r\n\r\nHello\r\n";
        self::assertSame(
            "2 APPEND \"Sent\" (\\Seen) {" . strlen($message) . "}\r\n" . $message . "\r\n",
            $this->sent()
        );
    }

    public function testAppendWithLiteralPlus(): void
    {
        $imap = $this->connect(
            "* OK [CAPABILITY IMAP4rev1 SASL-IR AUTH=PLAIN] Ready\r\n"
            . "1 OK [CAPABILITY IMAP4rev1 LITERAL+] Logged in\r\n"
            . "2 OK APPEND completed\r\n"
        );
        $this->sent();

        $message = "Subject: Hi\r\n\r\nHello\r\n";
        self::assertNull($imap->append('Sent', $message));
        self::assertSame(
            "2 APPEND \"Sent\" () {" . strlen($message) . "+}\r\n" . $message . "\r\n",
            $this->sent()
        );
    }

    public function testExpunge(): void
    {
        $imap = $this->connectSelected("* 3 EXPUNGE\r\n* 3 EXPUNGE\r\n* 5 EXPUNGE\r\n3 OK Expunge completed\r\n");

        self::assertSame([3, 3, 5], $imap->expunge());
        self::assertSame("3 EXPUNGE\r\n", $this->sent());
    }

    public function testMailboxNamesAreEncodedAndQuoted(): void
    {
        $imap = $this->connectSelected("3 OK\r\n4 OK\r\n5 OK\r\n6 OK\r\n7 OK\r\n");

        $imap->create('Blåbær "grød"');
        $imap->rename('Blåbær "grød"', 'Back\\slash');
        $imap->subscribe('Back\\slash');
        $imap->unsubscribe('Back\\slash');
        // Works with a mailbox selected
        $imap->delete('Back\\slash');

        self::assertSame(
            "3 CREATE \"Bl&AOU-b&AOY-r \\\"gr&APg-d\\\"\"\r\n"
            . "4 RENAME \"Bl&AOU-b&AOY-r \\\"gr&APg-d\\\"\" \"Back\\\\slash\"\r\n"
            . "5 SUBSCRIBE \"Back\\\\slash\"\r\n"
            . "6 UNSUBSCRIBE \"Back\\\\slash\"\r\n"
            . "7 DELETE \"Back\\\\slash\"\r\n",
            $this->sent()
        );
    }

    public function testCommandsThatNeedAMailboxThrowWithoutOne(): void
    {
        $imap = $this->connect(self::LOGGED_IN);
        $this->sent();

        $calls = [
            'check'   => fn () => $imap->check(),
            'close'   => fn () => $imap->close(),
            'expunge' => fn () => $imap->expunge(),
            'search'  => fn () => $imap->search('ALL'),
            'fetch'   => fn () => $imap->fetch('1', 'FLAGS'),
            'store'   => fn () => $imap->store('1', '+FLAGS', '\Seen'),
            'copy'    => fn () => $imap->copy('1', 'Archive'),
            'move'    => fn () => $imap->move('1', 'Archive'),
        ];
        foreach ($calls as $name => $call) {
            try {
                $call();
                self::fail($name . '() did not throw');
            } catch (Exception $exception) {
                self::assertSame('Open mailbox first', $exception->getMessage());
            }
        }
        self::assertSame('', $this->sent());
    }

    public function testErrorResponsesThrowAndTheConnectionStillWorks(): void
    {
        $imap = $this->connectSelected("3 NO [TRYCREATE] Mailbox doesn't exist: Nope\r\n4 OK Noop completed\r\n");

        try {
            $imap->copy('1', 'Nope');
            self::fail('copy() did not throw');
        } catch (Exception $exception) {
            self::assertSame("3 NO [TRYCREATE] Mailbox doesn't exist: Nope", $exception->getMessage());
        }
        $imap->noop();

        self::assertSame("3 COPY 1 \"Nope\"\r\n4 NOOP\r\n", $this->sent());
    }

    public function testConnectionLostMidResponseThrows(): void
    {
        $imap = $this->connectSelected("* 1 FETCH (UID 7 BODY[] {100}\r\nonly part of it");

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The server closed the connection');

        $imap->fetch('7', 'BODY.PEEK[]', true);
    }

    public function testExplainsWhyTheServerHungUp(): void
    {
        $imap = $this->connectSelected("* BYE Autologout; idle for too long\r\n");

        try {
            $imap->noop();
            self::fail('noop() did not throw');
        } catch (Exception $exception) {
            self::assertSame(
                'The server closed the connection: * BYE Autologout; idle for too long',
                $exception->getMessage()
            );
        }

        $this->expectExceptionMessage('Not connected');
        $imap->noop();
    }

    public function testTimesOut(): void
    {
        $imap = $this->connect(self::LOGGED_IN, hangUp: false, timeout: 1);

        $this->expectExceptionMessage('Timed out waiting for the server');

        $imap->noop();
    }

    public function testLogout(): void
    {
        $imap = $this->connect(self::LOGGED_IN . "* BYE Logging out\r\n2 OK Logout completed\r\n");
        $this->sent();

        $imap->logout();
        self::assertSame("2 LOGOUT\r\n", $this->sent());

        $this->expectExceptionMessage('Not connected');
        $imap->noop();
    }

    public function testRejectsNulInCommands(): void
    {
        $imap = $this->connectSelected('');

        $this->expectExceptionMessage('Commands can not contain NUL characters');

        $imap->search("SUBJECT \"\0\"");
    }
}
