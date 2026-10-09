<?php

declare(strict_types=1);

namespace App\Tests\OpenApi;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks a real response against docs/openapi.json: documented status, media type, required headers and body schema.
 */
final class OpenApiResponseValidator
{
    public const string SPECIFICATION = __DIR__.'/../../docs/openapi.json';

    // Identifier under which the specification is registered, so that its internal $ref resolve
    private const string SPECIFICATION_ID = 'https://api.example/openapi.json';

    private static ?self $instance = null;

    /** @var array<array-key, mixed> */
    private readonly array $specification;
    private readonly Validator $validator;

    private function __construct()
    {
        $json = (string) file_get_contents(self::SPECIFICATION);
        $this->specification = self::map(json_decode($json, true, flags: \JSON_THROW_ON_ERROR));

        // Opis works on the object form of the JSON document
        $this->validator = new Validator();
        $this->validator->resolver()?->registerRaw($json, self::SPECIFICATION_ID);
    }

    // Parsed and compiled once per process
    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * @return list<string>|null the errors, or null when the request is not a documented operation
     */
    public function validate(Request $request, Response $response): ?array
    {
        $pathTemplate = $this->findPathTemplate($request->getPathInfo());
        $method = strtolower($request->getMethod());
        if (null === $pathTemplate || !isset(self::map(self::map($this->specification['paths'])[$pathTemplate])[$method])) {
            return null;
        }

        $label = \sprintf('%s %s → %d', $request->getMethod(), $pathTemplate, $response->getStatusCode());
        $responses = self::map(self::map(self::map(self::map($this->specification['paths'])[$pathTemplate])[$method])['responses']);
        $status = (string) $response->getStatusCode();
        if (!isset($responses[$status])) {
            return [$label.': status not documented'];
        }

        [$definition, $pointer] = $this->resolveResponse($responses[$status], '/paths/'.self::escape($pathTemplate).'/'.$method.'/responses/'.$status);

        return array_map(
            static fn (string $error): string => $label.': '.$error,
            [...$this->validateHeaders($definition, $response), ...$this->validateBody($definition, $pointer, $response)],
        );
    }

    /**
     * Validates every example of the specification against the schema it illustrates.
     *
     * @return list<string>
     */
    public function validateExamples(): array
    {
        $errors = [];
        foreach (self::map($this->specification['paths']) as $pathTemplate => $operations) {
            foreach (self::map($operations) as $method => $operation) {
                foreach (self::map(self::map($operation)['responses']) as $status => $response) {
                    [$definition, $pointer] = $this->resolveResponse($response, '/paths/'.self::escape((string) $pathTemplate).'/'.$method.'/responses/'.$status);
                    foreach (self::map($definition['content'] ?? []) as $mediaType => $content) {
                        $content = self::map($content);
                        $examples = \array_key_exists('example', $content) ? ['example' => $content['example']] : [];
                        foreach (self::map($content['examples'] ?? []) as $name => $example) {
                            $examples[$name] = self::map($example)['value'];
                        }
                        foreach ($examples as $name => $example) {
                            foreach ($this->validateSchema($example, $pointer.'/content/'.self::escape((string) $mediaType).'/schema') as $error) {
                                $errors[] = \sprintf('%s %s → %s, example %s: %s', strtoupper($method), $pathTemplate, $status, $name, $error);
                            }
                        }
                    }
                }
            }
        }

        return $errors;
    }

    private function findPathTemplate(string $path): ?string
    {
        $segments = explode('/', $path);
        foreach (array_keys(self::map($this->specification['paths'])) as $template) {
            $template = (string) $template;
            $templateSegments = explode('/', $template);
            if (\count($templateSegments) !== \count($segments)) {
                continue;
            }
            foreach ($templateSegments as $i => $templateSegment) {
                // A {parameter} matches any segment: its format is part of what is checked, not of the lookup
                if ($templateSegment !== $segments[$i] && !('' !== $segments[$i] && str_starts_with($templateSegment, '{'))) {
                    continue 2;
                }
            }

            return $template;
        }

        return null;
    }

    /**
     * Follows a reference to a reusable response (#/components/responses/…).
     *
     * @return array{array<array-key, mixed>, string} the response definition and its JSON pointer
     */
    private function resolveResponse(mixed $response, string $pointer): array
    {
        $response = self::map($response);
        if (!isset($response['$ref'])) {
            return [$response, $pointer];
        }

        $pointer = substr(self::string($response['$ref']), 1);
        $node = $this->specification;
        foreach (\array_slice(explode('/', $pointer), 1) as $token) {
            $node = self::map($node[str_replace(['~1', '~0'], ['/', '~'], $token)]);
        }

        return [$node, $pointer];
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return list<string>
     */
    private function validateHeaders(array $definition, Response $response): array
    {
        $errors = [];
        foreach (self::map($definition['headers'] ?? []) as $name => $header) {
            if (true === (self::map($header)['required'] ?? false) && !$response->headers->has($name)) {
                $errors[] = 'missing required header '.$name;
            }
        }

        return $errors;
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return list<string>
     */
    private function validateBody(array $definition, string $pointer, Response $response): array
    {
        $content = (string) $response->getContent();
        if (!isset($definition['content'])) {
            return '' === $content ? [] : ['body not documented'];
        }

        $mediaType = trim(explode(';', (string) $response->headers->get('Content-Type'))[0]);
        if (!isset(self::map($definition['content'])[$mediaType])) {
            return [\sprintf('media type "%s" not documented', $mediaType)];
        }

        try {
            $body = json_decode($content, false, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['body is not JSON'];
        }

        return $this->validateSchema($body, $pointer.'/content/'.self::escape($mediaType).'/schema');
    }

    /**
     * @return list<string>
     */
    private function validateSchema(mixed $data, string $schemaPointer): array
    {
        // Opis expects JSON objects as stdClass, not as associative arrays
        $data = json_decode((string) json_encode($data), false, flags: \JSON_THROW_ON_ERROR);
        // RFC 6901, section 6: in a URI fragment, the pointer is percent-encoded ({antennaId})
        $fragment = implode('/', array_map(rawurlencode(...), explode('/', $schemaPointer)));
        $error = $this->validator->validate($data, self::SPECIFICATION_ID.'#'.$fragment)->error();
        if (null === $error) {
            return [];
        }

        $errors = [];
        foreach ((new ErrorFormatter())->format($error, false) as $path => $message) {
            $errors[] = $path.' '.self::string($message);
        }

        return $errors;
    }

    // RFC 6901: "~" and "/" are escaped in a JSON pointer token
    private static function escape(string $token): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $token);
    }

    /**
     * @return array<array-key, mixed> a JSON object or array; numeric keys ("200") are integers in PHP
     */
    private static function map(mixed $value): array
    {
        \assert(\is_array($value));

        return $value;
    }

    private static function string(mixed $value): string
    {
        \assert(\is_string($value));

        return $value;
    }
}
