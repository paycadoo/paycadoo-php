<?php

declare(strict_types=1);

namespace Paycadoo\Tests\Support;

use Paycadoo\Http\HttpClient;
use Paycadoo\Http\Request;
use Paycadoo\Http\Response;

/** Answers from a script instead of the network; the last answer repeats. */
final class FakeHttpClient implements HttpClient
{
    /** @var Request[] */
    public $requests = [];

    /** @var array<int, Response|\Throwable|callable> */
    private $answers;

    /** @param Response|\Throwable|callable ...$answers */
    public function __construct(...$answers)
    {
        $this->answers = $answers;
    }

    /** @param mixed $body */
    public static function json($body, int $status = 200, array $headers = []): Response
    {
        return new Response($status, $headers, (string) json_encode($body));
    }

    public static function error(int $status, string $code, array $extra = [], array $headers = []): Response
    {
        return self::json(['code' => $code, 'message' => 'Refused'] + $extra, $status, $headers);
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        $answer = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
        if (is_callable($answer)) {
            $answer = $answer($request);
        }
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer;
    }

    public function last(): Request
    {
        return $this->requests[count($this->requests) - 1];
    }

    /** @return mixed */
    public function lastBody()
    {
        return json_decode((string) $this->last()->getBody(), true);
    }
}
