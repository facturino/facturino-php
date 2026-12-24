<?php

declare(strict_types=1);

namespace Facturino\Tests;

/**
 * A loopback peer that answers a fixed sequence of responses, one per request,
 * and records every request it receives (method, path, query, headers, body).
 *
 * The last response is repeated once the sequence is exhausted. It binds
 * 127.0.0.1 only, so no call ever leaves the machine. Used where a test needs
 * more than one canned answer: pagination across pages, and retries.
 */
final class SequenceServer
{
    private string $baseUrl;

    private string $captureFile;

    private ?int $pid = null;

    /**
     * @param list<array{status: int, body: string, headers?: array<string, string>}> $responses
     */
    public function __construct(array $responses)
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new \RuntimeException('cannot allocate a port: ' . $error);
        }
        $this->baseUrl = 'http://' . stream_socket_get_name($socket, false);
        $this->captureFile = tempnam(sys_get_temp_dir(), 'fac-sequence-');

        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('cannot fork the loopback server');
        }
        if ($pid === 0) {
            $limit = count($responses) + 4;
            for ($index = 0; $index < $limit; $index++) {
                $connection = @stream_socket_accept($socket, 8);
                if ($connection === false) {
                    break;
                }
                $request = self::readRequest($connection);
                file_put_contents($this->captureFile, json_encode($request) . "\n", FILE_APPEND);
                $response = $responses[min($index, count($responses) - 1)];
                $extra = '';
                foreach ($response['headers'] ?? [] as $name => $value) {
                    $extra .= $name . ': ' . $value . "\r\n";
                }
                $body = $response['body'];
                fwrite($connection, 'HTTP/1.1 ' . $response['status'] . " Response\r\n"
                    . "Content-Type: application/json\r\nConnection: close\r\n"
                    . 'Content-Length: ' . strlen($body) . "\r\n" . $extra . "\r\n" . $body);
                fclose($connection);
            }
            fclose($socket);
            exit(0);
        }
        fclose($socket);
        $this->pid = $pid;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /** @return list<array<string, mixed>> every request received so far */
    public function requests(): array
    {
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->captureFile))));

        return array_map(static fn (string $line): array => json_decode($line, true), $lines);
    }

    public function stop(): void
    {
        if ($this->pid !== null) {
            posix_kill($this->pid, SIGTERM);
            pcntl_waitpid($this->pid, $status);
            $this->pid = null;
        }
        @unlink($this->captureFile);
    }

    /**
     * @param resource $connection
     * @return array<string, mixed>
     */
    private static function readRequest($connection): array
    {
        $requestLine = (string) fgets($connection);
        [$method, $target] = array_pad(explode(' ', trim($requestLine)), 2, '');
        $headers = [];
        while (($line = fgets($connection)) !== false && trim($line) !== '') {
            [$name, $value] = explode(':', $line, 2);
            $headers[ucwords(strtolower(trim($name)), '-')] = trim($value);
        }
        $length = (int) ($headers['Content-Length'] ?? 0);
        $body = '';
        while ($length > 0 && !feof($connection)) {
            $chunk = fread($connection, $length);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
            $length -= strlen($chunk);
        }

        return [
            'method' => $method,
            'path' => parse_url($target, PHP_URL_PATH),
            'query' => parse_url($target, PHP_URL_QUERY),
            'headers' => $headers,
            'body' => $body,
        ];
    }
}
