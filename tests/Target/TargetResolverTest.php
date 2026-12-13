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

    /**
     * The generated code is written for PHP 8.3 at the lowest (typed class constants, `#[Override]`), so a
     * lower `--php` would write files that PHP cannot parse.
     */
    public function testAPhpBelowTheFloorIsRefused(): void
    {
        foreach (['8.2', '8', '7.4'] as $php) {
            try {
                $this->resolve(modeOption: 'runtime', phpOption: $php);
                $this->fail('--php=' . $php . ' was accepted');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString(
                    needle: sprintf('--php=%s is below the oldest PHP the generated code supports (8.3)', $php),
                    haystack: $exception->getMessage(),
                );
            }
        }
    }

    public function testThePhpFloorAndAboveAreTaken(): void
    {
        foreach (['8.3', '8.4', '8.5', '9'] as $php) {
            $this->assertTrue($this->resolve(modeOption: 'symfony', phpOption: $php)->php->isAtLeast(Target::minimum('symfony')->php), $php);
        }
    }

    /**
     * Below a mode's floor the output would still be the floor's, which relies on what that framework
     * version added (an attribute, a validator rule, a data-object feature) — so it is refused, not quietly
     * written for a framework it does not run on.
     */
    public function testAFrameworkBelowItsFloorIsRefused(): void
    {
        $cases = [
            'symfony:7.1' => 'symfony the generated code supports (7.4)',
            'symfony:6' => 'symfony the generated code supports (7.4)',
            'laravel:10' => 'laravel the generated code supports (11.1)',
            'laravel:11.0' => 'laravel the generated code supports (11.1)',
            'laravel-data:3' => 'laravel-data the generated code supports (4.23)',
            'laravel-data:4.22' => 'laravel-data the generated code supports (4.23)',
        ];
        foreach ($cases as $modeOption => $floor) {
            try {
                $this->resolve(modeOption: $modeOption);
                $this->fail('--mode=' . $modeOption . ' was accepted');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString(
                    needle: sprintf('--mode=%s is below the oldest %s', $modeOption, $floor),
                    haystack: $exception->getMessage(),
                );
            }
        }
    }

    public function testEachFrameworkFloorAndAboveAreTaken(): void
    {
        foreach (['symfony:7.4', 'symfony:8', 'laravel:11.1', 'laravel:12', 'laravel-data:4.23', 'laravel-data:5'] as $modeOption) {
            $this->assertNotNull($this->resolve(modeOption: $modeOption)->framework, $modeOption);
        }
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
