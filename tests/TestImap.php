<?php namespace AJenbo\Imap\Tests;

use AJenbo\Imap;

/**
 * Talks over a stream it is given instead of connecting to a server.
 */
final class TestImap extends Imap
{
    /**
     * @param resource $stream
     */
    public function __construct(
        private $stream,
        string $user,
        #[\SensitiveParameter] string $password,
        int $timeout
    ) {
        parent::__construct($user, $password, 'test', 143, $timeout);
    }

    protected function openSocket(string $host, int $port, int $timeout)
    {
        return $this->stream;
    }
}
