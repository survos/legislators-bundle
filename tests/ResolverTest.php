<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Survos\LegislatorsBundle\Service\LegislatorDatabase;
use Survos\LegislatorsBundle\Service\LegislatorResolver;

/**
 * Against built files: LEGISLATORS_DUCKDB (congress.duckdb) and LEGISLATORS_SQLITE (congress.sqlite). Every case runs
 * on each file that is set, so the shared SQL is checked on both drivers; with neither set the tests are skipped.
 */
final class ResolverTest extends TestCase
{
    /** @var array<string, LegislatorResolver> */
    private static array $resolvers = [];

    /** @return array<string, LegislatorResolver> */
    private static function resolvers(): array
    {
        foreach (['duckdb' => getenv('LEGISLATORS_DUCKDB'), 'sqlite' => getenv('LEGISLATORS_SQLITE')] as $driver => $path) {
            if (is_string($path) && is_file($path) && ('sqlite' === $driver || extension_loaded('pdo_duckdb'))) {
                self::$resolvers[$driver] ??= new LegislatorResolver(new LegislatorDatabase(sys_get_temp_dir(), $path));
            }
        }
        if ([] === self::$resolvers) {
            self::markTestSkipped('Set LEGISLATORS_DUCKDB and/or LEGISLATORS_SQLITE to built congress files');
        }

        return self::$resolvers;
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
        foreach (self::resolvers() as $driver => $resolver) {
            $result = $resolver->resolve('Senator Clay', new \DateTimeImmutable('1840-06-01'));
            self::assertTrue($result['ambiguous'], $driver);
            self::assertEqualsCanonicalizing(['C000481', 'C000482'], [$result['candidates'][0]->id, $result['candidates'][1]->id], $driver);
        }
    }

    #[DataProvider('cases')]
    public function testResolves(string $mention, string $date, ?string $place, string $expected): void
    {
        foreach (self::resolvers() as $driver => $resolver) {
            $result = $resolver->resolve($mention, new \DateTimeImmutable($date), $place);
            self::assertNotEmpty($result['candidates'], $driver.': '.$mention);
            self::assertSame($expected, $result['candidates'][0]->id, $driver.': '.$mention.': '.implode(' | ', $result['candidates'][0]->reasons));
        }
    }

    public function testSameCandidatesOnBothDrivers(): void
    {
        $resolvers = self::resolvers();
        if (2 !== count($resolvers)) {
            self::markTestSkipped('Needs both files');
        }
        foreach (['Senator Smith', 'J. Q. Adams', 'Mr. Lincoln of Ill.', 'Vice-President Colfax'] as $mention) {
            $ids = array_map(static fn (LegislatorResolver $r): array => array_map(
                static fn ($c): string => $c->id.':'.$c->score, $r->resolve($mention, new \DateTimeImmutable('1870-03-01'), null, 10)['candidates']), $resolvers);
            self::assertSame($ids['duckdb'], $ids['sqlite'], $mention);
        }
    }
}
