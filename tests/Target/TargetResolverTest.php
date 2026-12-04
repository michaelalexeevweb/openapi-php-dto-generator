<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Target;

use InvalidArgumentException;
use OpenapiPhpDtoGenerator\Command\GenerateDtoCommand;
use OpenapiPhpDtoGenerator\Command\Target\Target;
use OpenapiPhpDtoGenerator\Command\Target\TargetResolver;
use PHPUnit\Framework\TestCase;

/**
 * The target comes from the CLI alone: no version is the minimum profile, an explicit one is taken as is.
 */
final class TargetResolverTest extends TestCase
{
    public function testNoVersionIsTheMinimumProfileInEveryMode(): void
    {
        foreach (GenerateDtoCommand::ATTRIBUTE_MODES as $mode) {
            $target = $this->resolve(modeOption: $mode);

            $this->assertSame($mode, $target->mode);
            $this->assertSame('8.3', $target->php->toString(), $mode);
            $this->assertNull($target->framework, $mode);
        }
    }

    public function testExplicitVersionsAreTaken(): void
    {
        $target = $this->resolve(modeOption: 'symfony:8', phpOption: '8.5');

        $this->assertSame('8.5', $target->php->toString());
        $this->assertSame('8.0', $target->framework?->toString());
    }

    /**
     * A composer.json in the working directory is not read: the same command writes the same code on any
     * machine.
     */
    public function testAComposerJsonInTheWorkingDirectoryIsIgnored(): void
    {
        $directory = sys_get_temp_dir() . '/target-resolver-test-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o755, true);
        file_put_contents($directory . '/composer.json', '{"require": {"php": "^8.5", "symfony/serializer": "^8.2"}}');
        $previous = (string)getcwd();
        chdir($directory);
        try {
            $target = $this->resolve(modeOption: 'symfony');
        } finally {
            chdir($previous);
            unlink($directory . '/composer.json');
            rmdir($directory);
        }

        $this->assertSame('8.3', $target->php->toString());
        $this->assertNull($target->framework);
    }

    public function testAnUnknownModeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option --mode must be one of: "runtime", "symfony", "laravel", "laravel-data", "yii3"');
        $this->resolve(modeOption: 'banana');
    }

    public function testRuntimeTakesNoVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('--mode=runtime takes no version');
        $this->resolve(modeOption: 'runtime:3');
    }

    public function testAVersionThatIsNotANumberIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option --mode=symfony: Version "8.2.1"');
        $this->resolve(modeOption: 'symfony:8.2.1');
    }

    public function testAnInvalidPhpVersionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option --php: Version');
        $this->resolve(modeOption: 'runtime', phpOption: 'latest');
    }

    private function resolve(string $modeOption, ?string $phpOption = null): Target
    {
        return (new TargetResolver(modes: array_values(GenerateDtoCommand::ATTRIBUTE_MODES)))->resolve(
            modeOption: $modeOption,
            phpOption: $phpOption,
        );
    }
}
