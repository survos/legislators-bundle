<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle\Service;

use Survos\LegislatorsBundle\Dto\Candidate;
use Survos\LegislatorsBundle\Dto\Mention;

/**
 * Links a name as a newspaper writes it ("Senator Clay", "Rep. Smith of Ohio") to members of Congress, presidents and
 * vice presidents, using the date of the text and, if known, the state it was published in.
 *
 * Deterministic: the same mention, date and file give the same candidates, and every point of a score has a reason.
 * The weights are a first guess, not yet checked against hand-linked articles.
 */
final class LegislatorResolver
{
    private const array FORM_POINTS = [
        'official_full' => 15, 'first_middle_last' => 15, 'first_last' => 15, 'nickname_last' => 15,
        'first_initial_last' => 15, 'initials_last' => 12, 'other_name' => 10, 'last' => 0, 'other_last' => -5,
    ];
    private const int MAX_CANDIDATES = 2000;

    /** @var array<string, string>|null */
    private ?array $states = null;

    public function __construct(private readonly LegislatorDatabase $db)
    {
    }

    public function parse(string $mention): Mention
    {
        return Mention::parse($mention, $this->states());
    }

    /**
     * @param ?string $place state code or name where the text was published: a small bonus for its own members
     *
     * @return array{mention: Mention, ambiguous: bool, candidates: list<Candidate>}
     */
    public function resolve(string $text, ?\DateTimeInterface $date = null, ?string $place = null, int $limit = 5): array
    {
        $mention = $this->parse($text);
        $day = \DateTimeImmutable::createFromInterface($date ?? new \DateTimeImmutable())->format('Y-m-d');
        $placeCode = null === $place ? null : ($this->states()[LegislatorDatabase::stateKey($place)] ?? null);

        $forms = $this->forms($mention);
        if ([] === $forms) {
            return ['mention' => $mention, 'ambiguous' => false, 'candidates' => []];
        }
        $ids = array_keys($forms);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $candidates = [];
        foreach ($this->db->fetchAll("SELECT p.id, p.name, p.bioguide, p.wikidata, p.birthday::VARCHAR AS birthday, ph.thumb_url
            FROM leg.person p LEFT JOIN leg.photo ph ON ph.person_id = p.id WHERE p.id IN ($marks)", $ids) as $row) {
            if (null !== $row['birthday'] && $row['birthday'] > date('Y-m-d', strtotime($day.' -21 years'))) {
                continue; // not yet of age on the date
            }
            $candidates[$row['id']] = new Candidate($row['id'], $row['name'], $row['bioguide'], $row['wikidata'], $row['thumb_url']);
        }
        $terms = [];
        foreach ($this->db->fetchAll("SELECT person_id, office, state, district, party, start_date::VARCHAR AS start, end_date::VARCHAR AS \"end\"
            FROM leg.term WHERE person_id IN ($marks) ORDER BY start_date", $ids) as $row) {
            $terms[$row['person_id']][] = $row;
        }

        foreach ($candidates as $id => $candidate) {
            [$form, $points, $why] = $forms[$id];
            $candidate->add($points, $why ?? 'name form '.$form);
            $this->scoreTerms($candidate, $terms[$id] ?? [], $mention, $day, $placeCode);
        }
        $candidates = array_values($candidates);
        usort($candidates, static fn (Candidate $a, Candidate $b): int => [$b->score, $a->name] <=> [$a->score, $b->name]);
        $ambiguous = count($candidates) > 1 && $candidates[0]->score - $candidates[1]->score < 10;

        return ['mention' => $mention, 'ambiguous' => $ambiguous, 'candidates' => array_slice($candidates, 0, $limit)];
    }

    /** @return array<string, mixed>|null a person with their terms and photo */
    public function person(string $id): ?array
    {
        $person = $this->db->fetchAll('SELECT p.id, p.name, p.bioguide, p.wikidata, p.icpsr, p.govtrack, p.birthday::VARCHAR AS birthday, p.gender,
            ph.thumb_url AS image, ph.file_page AS image_page FROM leg.person p LEFT JOIN leg.photo ph ON ph.person_id = p.id WHERE p.id = ?', [$id])[0] ?? null;
        if (null === $person) {
            return null;
        }
        $person['terms'] = $this->db->fetchAll('SELECT office, state, district, party, start_date::VARCHAR AS start, end_date::VARCHAR AS "end",
            first_congress, last_congress FROM leg.term WHERE person_id = ? ORDER BY start_date', [$id]);

        return $person;
    }

    /**
     * Person ids the name may be, with the alias form that matched and its points.
     *
     * @return array<string, array{0: string, 1: int, 2: ?string}>
     */
    private function forms(Mention $mention): array
    {
        if ('' === $mention->key) {
            return [];
        }
        $found = [];
        foreach ($this->db->fetchAll('SELECT person_id, form FROM leg.alias WHERE key = ? LIMIT '.self::MAX_CANDIDATES, [$mention->key]) as $row) {
            $found[$row['person_id']] = [$row['form'], self::FORM_POINTS[$row['form']] ?? 0, null];
        }
        // "J. Smith", "Senator Thos. Smith": no alias for the whole name, so try the surname and check the first letter.
        $words = explode(' ', $mention->key);
        if ([] === $found && count($words) > 1) {
            $surname = array_pop($words);
            $initial = $words[0][0];
            foreach ($this->db->fetchAll("SELECT a.person_id, a.form, lower(left(strip_accents(p.first_name), 1)) AS initial FROM leg.alias a
                JOIN leg.person p ON p.id = a.person_id WHERE a.key = ? AND a.form IN ('last', 'other_last') LIMIT ".self::MAX_CANDIDATES, [$surname]) as $row) {
                if ($row['initial'] === $initial) {
                    $found[$row['person_id']] = [$row['form'], 5, sprintf('surname "%s", first name starts with %s', $surname, strtoupper($initial))];
                }
            }
        }

        return $found;
    }

    /** @param list<array<string, mixed>> $terms */
    private function scoreTerms(Candidate $candidate, array $terms, Mention $mention, string $day, ?string $place): void
    {
        if ([] === $terms) {
            $candidate->add(-50, 'no terms');

            return;
        }
        $active = array_values(array_filter($terms, static fn (array $t): bool => $t['start'] <= $day && $day <= $t['end']));
        if ([] !== $active) {
            $matching = array_values(array_filter($active, static fn (array $t): bool => $t['office'] === $mention->office));
            $term = $matching[0] ?? $active[0];
            $candidate->add(40, sprintf('in office on %s', $day));
        } else {
            $term = null;
            $nearest = PHP_INT_MAX;
            foreach ($terms as $t) {
                $gap = (int) (min(abs(strtotime($day) - strtotime($t['start'])), abs(strtotime($day) - strtotime($t['end']))) / 86400);
                if ($gap < $nearest) {
                    [$nearest, $term] = [$gap, $t];
                }
            }
            $years = intdiv($nearest, 365);
            match (true) {
                $years < 2 => $candidate->add(15, 'out of office, within 2 years of a term'),
                $years < 10 => $candidate->add(5, sprintf('out of office, %d years from a term', $years)),
                $years < 30 => $candidate->add(-10, sprintf('%d years from any term', $years)),
                default => $candidate->add(-30, sprintf('%d years from any term', $years)),
            };
        }
        $candidate->term = [
            'office' => $term['office'], 'state' => $term['state'], 'district' => null === $term['district'] ? null : (int) $term['district'],
            'party' => $term['party'], 'start' => $term['start'], 'end' => $term['end'],
        ];

        if (null !== $mention->office) {
            if ($term['office'] === $mention->office) {
                $candidate->add(15, 'title fits the office');
            } elseif ([] !== array_filter($terms, static fn (array $t): bool => $t['office'] === $mention->office && $t['start'] <= $day)) {
                $candidate->add(5, 'title fits an earlier office');
            } else {
                $candidate->add(-20, 'title does not fit any office held by then');
            }
        }
        if (null !== $mention->state) {
            if ($term['state'] === $mention->state) {
                $candidate->add(25, 'state named in the text');
            } elseif ([] !== array_filter($terms, static fn (array $t): bool => $t['state'] === $mention->state)) {
                $candidate->add(10, 'served that state at another time');
            } else {
                $candidate->add(-30, 'never served the state named in the text');
            }
        }
        if (null !== $mention->party && null !== $term['party']) {
            $mention->party === strtoupper($term['party'][0])
                ? $candidate->add(8, 'party letter fits')
                : $candidate->add(-8, 'party letter does not fit');
        }
        if (null !== $place && $term['state'] === $place) {
            $candidate->add(8, 'serves the state the text was published in');
        }
    }

    /** @return array<string, string> state key => code */
    private function states(): array
    {
        if (null === $this->states) {
            $this->states = [];
            foreach ($this->db->fetchAll('SELECT code, unnest(keys) AS key FROM leg.state') as $row) {
                $this->states[$row['key']] = $row['code'];
            }
        }

        return $this->states;
    }
}
