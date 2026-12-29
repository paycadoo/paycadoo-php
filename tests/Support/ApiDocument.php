<?php

declare(strict_types=1);

namespace Paycadoo\Tests\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Symfony\Component\Yaml\Yaml;

/** The OpenAPI document of the API, read the way the tests need it. */
final class ApiDocument
{
    private const ID = 'https://api.paycadoo.com/openapi.json';

    /** @var self|null */
    private static $loaded;

    /** @var array */
    private $document;

    /** @var string */
    private $text;

    /** @var Validator */
    private $validator;

    private function __construct()
    {
        $this->text = (string) file_get_contents(__DIR__ . '/../../openapi/paycadoo-v2.yaml');
        // symfony/yaml cannot read an unquoted description with a comma inside `{ … }`.
        $this->document = Yaml::parse(
            (string) preg_replace('/description: ([^\'"{}:\n]+) \}/', "description: '$1' }", $this->text)
        );
        $this->validator = new Validator();
        $this->validator->resolver()->registerRaw(
            json_encode(['components' => $this->document['components']]),
            self::ID
        );
    }

    public static function load(): self
    {
        return self::$loaded ?? self::$loaded = new self();
    }

    public function text(): string
    {
        return $this->text;
    }

    /** @return array<string, array> operationId => `method`, `path`, `parameters`, `body`, `status`, `response` */
    public function operations(): array
    {
        $operations = [];
        foreach ($this->document['paths'] as $path => $methods) {
            foreach ($methods as $method => $operation) {
                $success = null;
                foreach ($operation['responses'] as $status => $response) {
                    if ($status >= 200 && $status < 300) {
                        $success = [(int) $status, $response['content']['application/json']['schema']];
                    }
                }
                $operations[$operation['operationId']] = [
                    'method' => strtoupper($method),
                    'path' => $path,
                    'parameters' => array_map([$this, 'parameter'], $operation['parameters'] ?? []),
                    'body' => $operation['requestBody']['content']['application/json']['schema'] ?? null,
                    'status' => $success[0],
                    'response' => $success[1],
                ];
            }
        }

        return $operations;
    }

    /**
     * What is wrong with the value, an empty text when nothing is.
     *
     * @param mixed $value decoded JSON with objects as `stdClass`
     */
    public function problems(array $schema, $value): string
    {
        $schema = json_decode(str_replace('"#\/', '"' . self::ID . '#\/', (string) json_encode($schema)));
        $error = $this->validator->validate($value, $schema)->error();

        return $error === null ? '' : (string) json_encode((new ErrorFormatter())->format($error));
    }

    private function parameter(array $parameter): array
    {
        return isset($parameter['$ref'])
            ? $this->document['components']['parameters'][basename($parameter['$ref'])]
            : $parameter;
    }
}
