<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use OpenapiPhpDtoGenerator\Service\DtoStreamReader;
use OpenapiPhpDtoGenerator\Tests\Fuzz\SoakHarness;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

/**
 * A body that opens with the UTF-8 byte order mark — what an editor or a Windows tool saves — is read as the
 * JSON after it (RFC 8259 §8.1 lets a reader ignore the mark), for a JSON body, a collection and a stream of
 * either kind. Up to 5.4 each was refused as `Syntax error`, a stream at its first line. The mark anywhere
 * else is no JSON, and stays refused.
 */
final class ByteOrderMarkBodyTest extends TestCase
{
    private const string MARK = "\xEF\xBB\xBF";

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/byte-order-mark-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        SoakHarness::deleteRecursively($this->directory);
    }

    public function testABodyOpeningWithTheMarkIsReadAsTheJsonAfterIt(): void
    {
        (new GenerateDtoCommand())->generateFromArray(
            openApi: [
                'openapi' => '3.1.0',
                'info' => ['title' => 'T', 'version' => '1.0.0'],
                'paths' => [],
                'components' => ['schemas' => ['Widget' => ['type' => 'object', 'required' => ['size'], 'properties' => ['size' => ['type' => 'integer']]]]],
            ],
            outputDirectory: $this->directory,
            namespace: 'ByteOrderMarkProbe',
        );
        require_once $this->directory . '/Widget.php';
        $deserializer = new DtoDeserializer();

        $widget = $deserializer->deserialize(self::request(self::MARK . '{"size":3}', 'application/json'), 'ByteOrderMarkProbe\Widget');
        $this->assertTrue(method_exists($widget, 'getSize'));
        $this->assertSame(3, $widget->getSize());
        $this->assertSame([1, 2], $deserializer->deserializeCollection(self::request(self::MARK . '[1,2]', 'application/json'), 'int'));
        $this->assertSame([1 => 1, 2 => 2], iterator_to_array($deserializer->deserializeStream(self::request(self::MARK . "1\n2\n", 'application/x-ndjson'), 'int')));
        $this->assertSame([1 => 1, 2 => 2], iterator_to_array($deserializer->deserializeStream(self::request(self::MARK . "\x1E1\n\x1E2\n", 'application/json-seq'), 'int')));

        try {
            $deserializer->deserializeCollection(self::request('[1,' . self::MARK . '2]', 'application/json'), 'int');
            $this->fail('the mark inside the body is no JSON');
        } catch (RuntimeException $refused) {
            $this->assertSame('Json is not valid: Syntax error', $refused->getMessage());
        }
    }

    /**
     * A stream hands its body over in blocks: a mark split over the first ones is still the mark.
     */
    public function testAMarkSplitOverTheFirstBlocksOfAStreamIsDropped(): void
    {
        $blocks = ["\xEF", "\xBB", "\xBF1\n", '2'];
        $this->assertSame([1 => 1, 2 => 2], iterator_to_array(DtoStreamReader::values(blocks: $blocks, contentType: 'application/x-ndjson')));
        $this->assertSame([1 => 'é'], iterator_to_array(DtoStreamReader::values(blocks: ['"é"'], contentType: 'application/x-ndjson')));
        $this->assertSame([], iterator_to_array(DtoStreamReader::values(blocks: [self::MARK], contentType: 'application/x-ndjson')));
    }

    private static function request(string $body, string $contentType): Request
    {
        return Request::create(uri: '/', method: 'POST', server: ['CONTENT_TYPE' => $contentType], content: $body);
    }
}
