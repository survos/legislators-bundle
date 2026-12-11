<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle\Dto;

/** A person a mention may refer to, with the score and the rules that produced it. */
final class Candidate
{
    /** @var list<string> */
    public array $reasons = [];

    /**
     * $term is the term in office on the date, or the nearest one.
     *
     * @param array{office: string, state: ?string, district: ?int, party: ?string, start: string, end: string}|null $term
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $bioguide,
        public readonly ?string $wikidata,
        public readonly ?string $image,
        public int $score = 0,
        public ?array $term = null,
    ) {
    }

    public function add(int $points, string $reason): void
    {
        $this->score += $points;
        $this->reasons[] = sprintf('%+d %s', $points, $reason);
    }
}
