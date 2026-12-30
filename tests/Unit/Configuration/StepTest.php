<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Src\Configuration\Step;

final class StepTest extends TestCase
{
    /** @return iterable<string, array{non-empty-list<non-empty-string>, string}> */
    public static function steps(): iterable
    {
        yield 'plain words' => [
            [
                'exec',
                'php-cs-fixer',
                'fix',
                '--config=.php-cs-fixer.dist.php',
                'src/',
            ],
            'exec php-cs-fixer fix --config=.php-cs-fixer.dist.php src/',
        ];
        yield 'a word that holds a space' => [
            [
                'run',
                'app:greet',
                'Ada Lovelace',
            ],
            "run app:greet 'Ada Lovelace'",
        ];
        yield 'shell characters' => [
            [
                'exec',
                'phpunit',
                '--filter=*Test',
                '$HOME',
                "it's",
            ],
            "exec phpunit '--filter=*Test' '\$HOME' 'it'\\''s'",
        ];
    }

    /** @param non-empty-list<non-empty-string> $words */
    #[DataProvider('steps')]
    public function testShowsTheStepAsATypedCommandLineThatPassesTheSameWords(array $words, string $expected): void
    {
        self::assertSame($expected, (string) new Step($words));
    }
}
