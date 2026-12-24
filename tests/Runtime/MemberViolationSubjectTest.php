<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

use OpenapiPhpDtoGenerator\Contract\ValidationError;
use OpenapiPhpDtoGenerator\Service\DtoVerdict;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A member of a list or a stream refused by a sentence that names nothing — a building step's own words,
 * such as a file field that got no upload — is the subject of its violation itself: `param "1"`, as its
 * schema failures are `param "1".f`. Said of `body`, every refused member of the list had the same subject,
 * and which one failed was only in the message (found by the release differential against 5.3.15).
 */
final class MemberViolationSubjectTest extends TestCase
{
    public function testASentenceNamingNothingIsSaidOfTheMember(): void
    {
        $refusal = DtoVerdict::ofFailure(failure: new RuntimeException('Expected UploadedFile but got something else.'), aborted: false);
        $call = DtoVerdict::accepted()
            ->with(value: $refusal, prefix: 'element 0: ')
            ->with(value: $refusal, prefix: 'element 1: ');

        $violations = $call->exception()->violations();
        $this->assertCount(2, $violations);
        $this->assertSame(['param "0"', 'param "1"'], [$violations[0]->subject, $violations[1]->subject]);
        $this->assertSame(ValidationError::Unreadable, $violations[1]->error);
        $this->assertSame(['Expected UploadedFile but got something else'], $violations[1]->params);
    }

    public function testASentenceNamingAParameterKeepsItsSubject(): void
    {
        $refusal = DtoVerdict::ofFailure(failure: new RuntimeException('param "3" expects int, got object.'), aborted: false);
        $violations = DtoVerdict::accepted()->with(value: $refusal, prefix: 'Line 3: ')->exception()->violations();

        $this->assertSame('param "3"', $violations[0]->subject);
    }
}
