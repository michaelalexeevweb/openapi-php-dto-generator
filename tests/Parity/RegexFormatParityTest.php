<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Parity;

use OpenapiPhpDtoGenerator\Service\DtoSchemaKeywords;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use OpenapiPhpDtoGenerator\Tests\GenerationMode;
use PHPUnit\Framework\TestCase;

/**
 * `format: regex` asks whether the value compiles. PHP compiles only to match, and the check matched the value
 * against `''` with the full backtrack limit: `(a*)*` repeated twenty times spent the limit, and the limit error
 * read as "not a regex"; repeated two thousand times (10 KB) the match took memory without bound, an
 * uncatchable fatal error. Every mode copies the one check, and judges the value alike.
 */
final class RegexFormatParityTest extends TestCase
{
    use RunsPayloadsThroughModes;

    protected function setUp(): void
    {
        $this->outputDirectory = __DIR__ . '/output-regex-format';
        if (!is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->outputDirectory);
    }

    public function testACatastrophicPatternIsARegexInEveryMode(): void
    {
        $payloads = [
            json_encode(['r' => str_repeat('(a*)*', 20)]) => true,
            json_encode(['r' => str_repeat('(a*)*', 2000)]) => true,
            json_encode(['r' => '^[a-z]+$']) => true,
            json_encode(['r' => 'a(']) => false,
            json_encode(['r' => 'a)(b']) => false,
            // a backtracking verb is pattern, not a leading setting: the limits go before it
            json_encode(['r' => '(*COMMIT)abc']) => true,
            json_encode(['r' => '(*FAIL)']) => true,
            json_encode(['r' => '(*ACCEPT)']) => true,
            json_encode(['r' => '(*SKIP)a']) => true,
            json_encode(['r' => '(*THEN)a|b']) => true,
            json_encode(['r' => '(*PRUNE)a']) => true,
            json_encode(['r' => '(*MARK:m)a']) => true,
            json_encode(['r' => '(*CRLF)(*FAIL)']) => true,
            json_encode(['r' => '(*UTF)(*COMMIT)x']) => true,
            json_encode(['r' => '(*LIMIT_MATCH=9)(*COMMIT)' . str_repeat('(a*)*', 20)]) => true,
            json_encode(['r' => '(*COMMIT)a(']) => false,
            json_encode(['r' => '(*NOSUCHVERB)a']) => false,
        ];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 'T', 'version' => '1.0.0'],
            'paths' => [
                '/api/test/patterns' => [
                    'post' => [
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Probe']]]],
                        'responses' => ['204' => ['description' => 'ok']],
                    ],
                ],
            ],
            'components' => ['schemas' => ['Probe' => ['type' => 'object', 'properties' => ['r' => ['type' => 'string', 'format' => 'regex']]]]],
        ];
        foreach (GenerationMode::cases() as $mode) {
            if ($mode === GenerationMode::LaravelData) {
                continue;
            }
            $fqcn = $this->generate(spec: $spec, namespace: 'RegexFormat' . $mode->tag(), mode: $mode->value);
            foreach ($payloads as $json => $accepted) {
                $outcome = $this->payloadOutcome($mode, $fqcn, (string)$json, self::SYMFONY_REQUEST_PAYLOAD_CONTEXT);
                $this->assertSame($accepted, $outcome->isAccepted(), $mode->value . ' ' . substr((string)$json, 0, 60) . ' ' . $outcome->detail);
            }
        }
    }

    /**
     * Within a small memory limit, in a process of its own: the old check ended it in a fatal error.
     */
    public function testATenKilobyteCatastrophicPatternIsCheckedInBoundedMemory(): void
    {
        $script = sprintf(
            'require %s; $t = microtime(true); $valid = %s::isValidRegexFormat(str_repeat("(a*)*", 2000)); echo json_encode([$valid, microtime(true) - $t]);',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            '\\' . DtoSchemaKeywords::class,
        );
        $output = (string)shell_exec(sprintf('%s -d memory_limit=32M -r %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($script)));
        $result = json_decode($output, true);

        $this->assertIsArray($result, $output);
        $this->assertTrue($result[0], $output);
        $this->assertLessThan(1.0, $result[1], $output);
    }
}
