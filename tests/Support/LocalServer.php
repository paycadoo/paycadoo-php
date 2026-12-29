<?php

declare(strict_types=1);

namespace Paycadoo\Tests\Support;

/** PHP's own web server in a separate process, see `tests/Server/router.php`. */
final class LocalServer
{
    /** @var string */
    private $address;

    /** @var string */
    private $log;

    /** @var resource */
    private $process;

    public function __construct()
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'paycadoo');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $null = ['file', '/dev/null', 'w'];
        $this->process = proc_open(
            [PHP_BINARY, '-S', $this->address, __DIR__ . '/../Server/router.php'],
            [1 => $null, 2 => $null],
            $pipes,
            null,
            ['REQUEST_LOG' => $this->log]
        );
        for ($i = 0; $i < 100; $i++) {
            $connection = @stream_socket_client("tcp://{$this->address}", $code, $message, 1);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(50000);
        }
        $this->stop();
        throw new \RuntimeException('The test server did not start');
    }

    public function endpoint(): string
    {
        return "http://{$this->address}";
    }

    /** @return array[] every request so far, also one the client gave up on */
    public function requests(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->endpoint() . '/requests')));

        return array_map(static function (string $line): array {
            return json_decode($line, true);
        }, array_values($lines));
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        unlink($this->log);
    }
}
