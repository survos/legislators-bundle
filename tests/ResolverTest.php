<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Survos\LegislatorsBundle\Service\LegislatorDatabase;
use Survos\LegislatorsBundle\Service\LegislatorResolver;

/** Against a built congress.duckdb: set LEGISLATORS_DUCKDB to its path, or the test is skipped. */
final class ResolverTest extends TestCase
{
    private static ?LegislatorResolver $resolver = null;

    protected function setUp(): void
    {
        $path = getenv('LEGISLATORS_DUCKDB') ?: '';
        if (!is_file($path)) {
            self::markTestSkipped('Set LEGISLATORS_DUCKDB to a built congress.duckdb');
        }
        self::$resolver ??= new LegislatorResolver(new LegislatorDatabase(sys_get_temp_dir(), $path));
    }

    /** @return iterable<array{string, string, ?string, string}> mention, date, place, expected id */
    public static function cases(): iterable
    {
        yield ['Senator Clay of Kentucky', '1840-06-01', null, 'C000482'];   // Henry Clay, not Clement Comer Clay of Alabama
        yield ['Senator Clay', '1840-06-01', 'KY', 'C000482'];              // a Kentucky paper
        yield ['Mr. Clay of Alabama', '1855-01-10', null, 'C000480'];        // Clement Claiborne Clay Jr.
        yield ['President Lincoln', '1863-07-04', null, 'L000313'];
        yield ['Mr. Lincoln', '1848-02-01', 'IL', 'L000313'];               // the congressman, before the presidency
        yield ['ex-President Grant', '1880-05-01', null, 'govtrack-412350'];
        yield ['Rep. Chisholm', '1972-01-15', 'NY', 'C000371'];
        yield ['Senator Klobuchar', '2025-03-01', null, 'K000367'];
    }

    public function testTwoSenatorsClayIn1840AreAmbiguous(): void
    {
        $result = self::$resolver->resolve('Senator Clay', new \DateTimeImmutable('1840-06-01'));
        self::assertTrue($result['ambiguous']);
        self::assertEqualsCanonicalizing(['C000481', 'C000482'], [$result['candidates'][0]->id, $result['candidates'][1]->id]);
    }

    #[DataProvider('cases')]
    public function testResolves(string $mention, string $date, ?string $place, string $expected): void
    {
        $result = self::$resolver->resolve($mention, new \DateTimeImmutable($date), $place);
        self::assertNotEmpty($result['candidates'], $mention);
        self::assertSame($expected, $result['candidates'][0]->id, $mention.': '.implode(' | ', $result['candidates'][0]->reasons));
    }
}
