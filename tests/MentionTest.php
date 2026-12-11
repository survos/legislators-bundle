<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Survos\LegislatorsBundle\Dto\Mention;
use Survos\LegislatorsBundle\Service\LegislatorDatabase;

final class MentionTest extends TestCase
{
    private const array STATES = ['ky' => 'KY', 'kentucky' => 'KY', 'oh' => 'OH', 'ohio' => 'OH', 'o' => 'OH', 'ny' => 'NY', 'newyork' => 'NY', 'il' => 'IL', 'illinois' => 'IL', 'ill' => 'IL'];

    /** @return iterable<array{string, string, ?string, ?string, ?string}> */
    public static function mentions(): iterable
    {
        yield ['Senator Clay of Kentucky', 'clay', 'senate', 'KY', null];
        yield ['Sen. Clay', 'clay', 'senate', null, null];
        yield ['Rep. Smith (R-Ohio)', 'smith', 'house', 'OH', 'R'];
        yield ['Congressman John Smith (D., N. Y.)', 'john smith', 'house', 'NY', 'D'];
        yield ['the late ex-President Grant', 'grant', 'president', null, null];
        yield ['Vice-President Colfax', 'colfax', 'vice_president', null, null];
        yield ['Hon. Abraham Lincoln, of Ill.', 'abraham lincoln', null, 'IL', null];
        yield ['Mr. O’Brien', 'obrien', null, null, null];
        yield ['Clay', 'clay', null, null, null];
        yield ['Bank of England', 'bank of england', null, null, null];
    }

    #[DataProvider('mentions')]
    public function testParse(string $text, string $key, ?string $office, ?string $state, ?string $party): void
    {
        $mention = Mention::parse($text, self::STATES);
        self::assertSame([$key, $office, $state, $party], [$mention->key, $mention->office, $mention->state, $mention->party], $text);
    }

    public function testKeyMatchesTheFileMacro(): void
    {
        // name_key() in tools/embedded-catalog/congress/catalog.sql
        self::assertSame('obrien jr', LegislatorDatabase::key('O’Brien, Jr.'));
        self::assertSame('jose serrano', LegislatorDatabase::key('José  Serrano'));
        self::assertSame('ny', LegislatorDatabase::stateKey('N. Y.'));
    }
}
