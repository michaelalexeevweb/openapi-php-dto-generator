<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Contract\UnsetValue;
use OpenapiPhpDtoGenerator\Service\DtoDeserializer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests for sentinel-value (UnsetValue::UNSET) based optional parameter tracking.
 *
 * Generated DTOs use UnsetValue as the constructor default for optional fields so that
 * the deserializer can distinguish "not provided" from "provided as null".
 * The deserializer then sets the inRequest flag property to reflect which parameters
 * were actually present in the HTTP request.
 */
final class SentinelValueTrackingTest extends TestCase
{
    private DtoDeserializer $deserializer;

    protected function setUp(): void
    {
        $this->deserializer = new DtoDeserializer();
    }

    public function testOptionalUnsetValueParamNotInRequestWhenAbsent(): void
    {
        // Only 'required' is provided; 'optional' is absent from the request body.
        $request = new Request([], [], [], [], [], [], json_encode(['required' => 'hello']));
        $request->headers->set('Content-Type', 'application/json');

        $dto = $this->deserializer->deserialize($request, SentinelDto::class);

        $this->assertSame('hello', $dto->getRequired());
        $this->assertNull($dto->getOptional());
        $this->assertTrue($dto->isRequiredProvided());
        $this->assertFalse($dto->isOptionalProvided());
    }

    public function testOptionalUnsetValueParamInRequestWhenExplicitlyProvided(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode([
            'required' => 'hello',
            'optional' => 'world',
        ]));
        $request->headers->set('Content-Type', 'application/json');

        $dto = $this->deserializer->deserialize($request, SentinelDto::class);

        $this->assertSame('world', $dto->getOptional());
        $this->assertTrue($dto->isOptionalProvided());
    }

    public function testOptionalUnsetValueParamInRequestWhenProvidedAsNull(): void
    {
        // Explicit null in request body with nullable: true — field IS present, value IS null
        $request = new Request([], [], [], [], [], [], json_encode([
            'required' => 'hello',
            'optional' => null,
        ]));
        $request->headers->set('Content-Type', 'application/json');

        $dto = $this->deserializer->deserialize($request, SentinelNullableDto::class);

        $this->assertNull($dto->getOptional());
        $this->assertTrue($dto->isOptionalProvided());
    }

    public function testMultipleOptionalParamsIndependentlyTracked(): void
    {
        // Provide 'a' but not 'b'
        $request = new Request([], [], [], [], [], [], json_encode(['a' => 1]));
        $request->headers->set('Content-Type', 'application/json');

        $dto = $this->deserializer->deserialize($request, SentinelMultiDto::class);

        $this->assertTrue($dto->isAProvided());
        $this->assertFalse($dto->isBProvided());
    }
}

// DTO with one required and one optional (UnsetValue-defaulted) field
final class SentinelDto
{
    private bool $requiredProvided = false;
    private bool $optionalProvided = false;
    private ?string $optional;

    public function __construct(
        private readonly string $required,
        string|UnsetValue $optional = UnsetValue::UNSET,
    ) {
        $this->optional = $optional !== UnsetValue::UNSET ? $optional : null;
    }

    public function getRequired(): string
    {
        return $this->required;
    }

    public function getOptional(): ?string
    {
        return $this->optional;
    }

    public function isRequiredProvided(): bool
    {
        return $this->requiredProvided;
    }

    public function isOptionalProvided(): bool
    {
        return $this->optionalProvided;
    }

    /** @return array<string, array{metadata: array<string, mixed>}> */
    public static function getNormalizationMap(): array
    {
        return [
            'required' => ['metadata' => ['required' => true]],
            'optional' => ['metadata' => ['required' => false]],
        ];
    }
}

// Variant where 'optional' is nullable with nullable: true in schema
final class SentinelNullableDto
{
    use JudgedByItsOwnRules;

    private bool $requiredProvided = false;
    private bool $optionalProvided = false;
    private ?string $optional;

    public function __construct(
        private readonly string $required,
        string|UnsetValue|null $optional = UnsetValue::UNSET,
    ) {
        $this->optional = ($optional !== UnsetValue::UNSET) ? $optional : null;
    }

    public function getRequired(): string
    {
        return $this->required;
    }

    public function getOptional(): ?string
    {
        return $this->optional;
    }

    public function isRequiredProvided(): bool
    {
        return $this->requiredProvided;
    }

    public function isOptionalProvided(): bool
    {
        return $this->optionalProvided;
    }

    /** @return array<string, array<string, mixed>> */
    public static function getConstraints(): array
    {
        return [
            'optional' => ['nullable' => true],
        ];
    }

    /** @return array<string, array{metadata: array<string, mixed>}> */
    public static function getNormalizationMap(): array
    {
        return [
            'required' => ['metadata' => ['required' => true]],
            // required + nullable PHP type → schema nullable:true → null is valid
            'optional' => ['metadata' => ['required' => true]],
        ];
    }
}

final class SentinelMultiDto
{
    private bool $aProvided = false;
    private bool $bProvided = false;
    private ?int $a;
    private ?int $b;

    public function __construct(
        int|UnsetValue $a = UnsetValue::UNSET,
        int|UnsetValue $b = UnsetValue::UNSET,
    ) {
        $this->a = $a !== UnsetValue::UNSET ? $a : null;
        $this->b = $b !== UnsetValue::UNSET ? $b : null;
    }

    public function getA(): ?int
    {
        return $this->a;
    }

    public function getB(): ?int
    {
        return $this->b;
    }

    public function isAProvided(): bool
    {
        return $this->aProvided;
    }

    public function isBProvided(): bool
    {
        return $this->bProvided;
    }

    /** @return array<string, array{metadata: array<string, mixed>}> */
    public static function getNormalizationMap(): array
    {
        return [
            'a' => ['metadata' => ['required' => false]],
            'b' => ['metadata' => ['required' => false]],
        ];
    }
}
