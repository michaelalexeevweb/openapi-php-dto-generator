<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use OpenapiPhpDtoGenerator\Tests\LaravelData\LaravelDataContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A string format is judged by the kernel (`DtoSchemaKeywords`) wherever it stands — a property, an `anyOf` branch,
 * a list item — in every mode. Symfony judged a `hostname` inside an `anyOf` branch with `Assert\Hostname`, which
 * refused `r3---sn-abc.googlevideo.com` and the A-label `xn--ls8h.la` and took `example.com.`: the kernel's RFC 1123
 * reading (`--` allowed, A-labels unchecked, a trailing dot refused) the other way round (5.4.0).
 */
final class KernelFormatParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    protected function setUp(): void
    {
        LaravelDataContainer::boot();
        $this->outputDirectory = __DIR__ . '/output-kernel-format';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    /**
     * @param list<string> $values
     */
    #[DataProvider('formats')]
    public function testEveryModeJudgesTheFormatByTheKernelWhereverItStands(string $format, array $values): void
    {
        $string = ['type' => 'string', 'format' => $format];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/formats' => [
                    'post' => [
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]]],
                        'responses' => ['204' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => [
                'plain' => $string,
                'branch' => ['anyOf' => [$string, ['type' => 'integer']]],
                'item' => ['type' => 'array', 'items' => $string],
            ]]]],
        ];
        $generated = [];
        foreach (GenerationMode::cases() as $mode) {
            $generated[$mode->value] = $this->generate(spec: $spec, namespace: 'KernelFormat' . ucfirst(str_replace('-', '', $format)) . $mode->tag(), mode: $mode->value);
        }
        foreach ($values as $value) {
            $expected = DtoSchemaKeywords::isValidStringFormat($value, $format);
            foreach (['plain' => $value, 'branch' => $value, 'item' => [$value]] as $where => $sent) {
                $json = (string)json_encode([$where => $sent]);
                foreach (GenerationMode::cases() as $mode) {
                    $outcome = $this->payloadOutcome($mode, $generated[$mode->value], $json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                    $this->assertSame($expected, $outcome->isAccepted(), sprintf('%s: %s %s %s %s', $mode->value, $format, $where, json_encode($value), $outcome->detail));
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function formats(): iterable
    {
        yield 'hostname' => ['hostname', ['r3---sn-abc.googlevideo.com', 'xn--ls8h.la', 'example.com.', 'abc', '-a.com', 'a..b']];
        yield 'email' => ['email', ['a@example.com', 'a.@example.com', 'a..b@example.com', 'plain', 'a@b', 'user@[127.0.0.1]', '"q r"@example.com', "a@example.com\n", 'ü@example.com']];
        yield 'idn-email' => ['idn-email', ['ü@exämple.com', 'a@example.com', 'plain']];
        yield 'ipv4' => ['ipv4', ['1.2.3.4', '01.2.3.4', '256.1.1.1', '1.2.3', "1.2.3.4\n", '0.0.0.0']];
        yield 'ipv6' => ['ipv6', ['::1', '1::2::3', 'fe80::1%eth0', '::ffff:1.2.3.4', "::1\n", '[::1]']];
        yield 'uuid' => ['uuid', ['123e4567-e89b-12d3-a456-426614174000', '123E4567-E89B-12D3-A456-426614174000', 'not-a-uuid', "123e4567-e89b-12d3-a456-426614174000\n", '00000000-0000-0000-0000-000000000000', '123e4567-e89b-12d3-a456-42661417400g']];
        yield 'uri' => ['uri', ['https://example.com/a?b#c', 'urn:isbn:0451450523', 'relative/path', 'http://exa mple.com']];
    }
}
