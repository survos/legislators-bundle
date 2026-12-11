<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle\Dto;

use Survos\LegislatorsBundle\Service\LegislatorDatabase;

/**
 * A name as a text writes it, taken apart: "Senator Clay of Kentucky", "Rep. Smith (R-Ohio)", "ex-President Grant".
 * Titles give an office hint, "of <state>" and party-state tags give a state and party hint; what is left is the name.
 */
final readonly class Mention
{
    /** Leading words and the office they imply; null for honorifics that say nothing about the office. */
    private const array TITLES = [
        'vice president elect' => 'vice_president', 'vice president' => 'vice_president', 'vice pres' => 'vice_president',
        'president elect' => 'president', 'president' => 'president', 'pres' => 'president',
        'senator elect' => 'senate', 'senator' => 'senate', 'sen' => 'senate', 'senators' => 'senate',
        'representative' => 'house', 'rep' => 'house', 'repr' => 'house', 'congressman' => 'house', 'congresswoman' => 'house',
        'congressman elect' => 'house', 'member of congress' => 'house', 'delegate' => 'house', 'speaker' => 'house',
        'hon' => null, 'honorable' => null, 'the' => null, 'mr' => null, 'mrs' => null, 'miss' => null, 'ms' => null,
        'dr' => null, 'gen' => null, 'general' => null, 'col' => null, 'colonel' => null, 'maj' => null, 'major' => null,
        'capt' => null, 'captain' => null, 'judge' => null, 'gov' => null, 'governor' => null, 'ex' => null,
        'former' => null, 'late' => null, 'the late' => null,
    ];

    private const array PARTIES = ['R' => 'R', 'D' => 'D', 'I' => 'I', 'W' => 'W', 'F' => 'F', 'P' => 'P'];

    public function __construct(
        public string $text,
        public string $name,
        public string $key,
        public ?string $office = null,
        public ?string $state = null,
        public ?string $party = null,
    ) {
    }

    /** @param array<string, string> $states state key ({@see LegislatorDatabase::stateKey()}) => state code */
    public static function parse(string $text, array $states): self
    {
        $rest = trim((string) preg_replace('/\s+/u', ' ', str_replace(['’', '‘'], "'", $text)));
        $rest = (string) preg_replace('/\b(ex|vice)-/iu', '$1 ', $rest); // "ex-President", "Vice-President": separate title words
        $state = $party = $office = null;

        // "(R-Ohio)", "(D., Ky.)", "(Whig, N.Y.)", "R-OH"
        if (preg_match('/\(\s*([A-Z])[a-z]*\.?\s*[-–,]\s*([^)]+)\)/u', $rest, $m) || preg_match('/\b([RDIW])[-–]([A-Z][A-Za-z.]+)\b/u', $rest, $m)) {
            $code = $states[LegislatorDatabase::stateKey($m[2])] ?? null;
            if (null !== $code) {
                $state = $code;
                $party = self::PARTIES[$m[1]] ?? null;
                $rest = trim(str_replace($m[0], '', $rest));
            }
        }
        // "... of Kentucky", "... of N. Y."
        if (null === $state && preg_match('/^(.+?)\s+of\s+(.+)$/iu', $rest, $m)) {
            $code = $states[LegislatorDatabase::stateKey($m[2])] ?? null;
            if (null !== $code) {
                [$state, $rest] = [$code, $m[1]];
            }
        }
        // Leading titles, longest first: "the late ex-Senator Clay" -> senate, "clay"
        $titles = self::TITLES;
        uksort($titles, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        do {
            $found = false;
            $key = LegislatorDatabase::key($rest);
            foreach ($titles as $title => $implied) {
                if (str_starts_with($key.' ', $title.' ') && str_contains($key, ' ')) {
                    $office ??= $implied;
                    $rest = self::dropWords($rest, substr_count($title, ' ') + 1, $title);
                    $found = true;
                    break;
                }
            }
        } while ($found);
        $rest = trim($rest, ' ,.;:');

        return new self($text, $rest, LegislatorDatabase::key($rest), $office, $state, $party);
    }

    /** Drop the leading words of $text that make up $title ("Vice-President" is one word but two title words). */
    private static function dropWords(string $text, int $count, string $title): string
    {
        $words = preg_split('/[\s]+/u', $text) ?: [];
        $taken = '';
        while ([] !== $words && LegislatorDatabase::key($taken) !== $title && strlen(LegislatorDatabase::key($taken)) < strlen($title)) {
            $taken .= ' '.array_shift($words);
        }

        return implode(' ', $words);
    }
}
