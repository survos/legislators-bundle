<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle\Command;

use Survos\CommandBundle\Attribute\AsAgentTool;
use Survos\LegislatorsBundle\Dto\Candidate;
use Survos\LegislatorsBundle\Service\LegislatorDatabase;
use Survos\LegislatorsBundle\Service\LegislatorResolver;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** #[AsAgentTool] only takes effect when survos/command-bundle and symfony/mcp-bundle are installed. */
final readonly class LegislatorsCommands
{
    public function __construct(private LegislatorDatabase $db, private LegislatorResolver $resolver)
    {
    }

    #[AsCommand('legislators:resolve', 'Link a name as a text writes it ("Senator Clay of Kentucky") to members of Congress, presidents and vice presidents')]
    #[AsAgentTool('legislator_resolve', readOnly: true, public: true, description: <<<'TEXT'
        Find which member of the US Congress (1789 to today), president or vice president a name in a text refers to.
        Give the name as written, titles included ("Senator Clay", "Rep. Smith (R-Ohio)", "ex-President Grant",
        "Mr. Lincoln of Illinois"), and the date of the text: who held office then decides most matches. Optionally
        give the state the text was published in. Returns ranked candidates with Bioguide and Wikidata ids, the term
        in office on that date (or the nearest), a portrait URL when Wikidata has one, and the reasons behind each
        score. "ambiguous" is true when the top two are close: say so rather than picking one.
        TEXT)]
    public function resolve(
        SymfonyStyle $io,
        #[Argument('The name as written, with any title, state or party tag')] string $mention,
        #[Option('Date of the text, YYYY-MM-DD (default: today)')] ?string $date = null,
        #[Option('State the text was published in (code or name)')] ?string $place = null,
        #[Option('How many candidates')] int $limit = 5,
        #[Option('Output format: text or json')] string $format = 'text',
    ): int {
        $result = $this->resolver->resolve($mention, null === $date ? null : new \DateTimeImmutable($date), $place, $limit);
        $m = $result['mention'];
        if ('json' === $format) {
            $this->json($io, [
                'mention' => ['name' => $m->name, 'key' => $m->key, 'office' => $m->office, 'state' => $m->state, 'party' => $m->party],
                'ambiguous' => $result['ambiguous'],
                'candidates' => array_map(static fn (Candidate $c): array => get_object_vars($c), $result['candidates']),
            ]);

            return Command::SUCCESS;
        }
        $io->writeln(sprintf('<info>%s</info> → name "%s"%s%s%s', $mention, $m->name,
            $m->office ? ', office '.$m->office : '', $m->state ? ', state '.$m->state : '', $m->party ? ', party '.$m->party : ''));
        if ([] === $result['candidates']) {
            $io->warning('No candidates.');

            return Command::SUCCESS;
        }
        $io->table(['score', 'id', 'name', 'term', 'reasons'], array_map(static fn (Candidate $c): array => [
            $c->score, $c->id, $c->name,
            null === $c->term ? '' : sprintf('%s %s%s %s, %s–%s', $c->term['office'], $c->term['state'] ?? '', null === $c->term['district'] ? '' : '-'.$c->term['district'],
                $c->term['party'] ?? '', substr($c->term['start'], 0, 4), substr($c->term['end'], 0, 4)),
            implode("\n", $c->reasons),
        ], $result['candidates']));
        if ($result['ambiguous']) {
            $io->note('Ambiguous: the top two scores are within 10 points.');
        }

        return Command::SUCCESS;
    }

    #[AsCommand('legislators:show', 'Show a person: identifiers, portrait and every term')]
    #[AsAgentTool('legislator_show', readOnly: true, public: true, description: 'Read one member of Congress, president or vice president by id (Bioguide id such as C000482, or govtrack-<id> for executives who never sat in Congress): identifiers, portrait and every term with Congress numbers.')]
    public function show(
        SymfonyStyle $io,
        #[Argument('Bioguide id, or govtrack-<id>')] string $id,
        #[Option('Output format: text or json')] string $format = 'text',
    ): int {
        $person = $this->resolver->person($id);
        if (null === $person) {
            $io->error('Unknown id '.$id);

            return Command::FAILURE;
        }
        if ('json' === $format) {
            $this->json($io, $person);

            return Command::SUCCESS;
        }
        $terms = $person['terms'];
        unset($person['terms']);
        $io->definitionList(...array_map(static fn (string $k, mixed $v): array => [$k => (string) $v], array_keys($person), $person));
        $io->table(['office', 'state', 'district', 'party', 'start', 'end', 'congress'], array_map(static fn (array $t): array => [
            $t['office'], $t['state'], $t['district'], $t['party'], $t['start'], $t['end'],
            $t['first_congress'] === $t['last_congress'] ? $t['first_congress'] : $t['first_congress'].'–'.$t['last_congress'],
        ], $terms));

        return Command::SUCCESS;
    }

    #[AsCommand('legislators:fetch', 'Download the configured remote uri into data_dir again, replacing the copy')]
    public function fetch(SymfonyStyle $io): int
    {
        $io->success('Fetched '.$this->db->fetch());

        return Command::SUCCESS;
    }

    #[AsCommand('legislators:info', 'Where the congress file is and what it was built from')]
    public function info(SymfonyStyle $io): int
    {
        $counts = $this->db->fetchAll('SELECT (SELECT count(*) FROM person) AS people, (SELECT count(*) FROM term) AS terms,
            (SELECT count(*) FROM alias) AS aliases, (SELECT count(*) FROM photo) AS photos')[0];
        $io->definitionList(['file' => $this->db->location()], ['driver' => $this->db->driver()], ...array_map(static fn (string $k, mixed $v): array => [$k => (string) $v],
            array_keys($counts + $this->db->provenance()), $counts + $this->db->provenance()));

        return Command::SUCCESS;
    }

    /** @param array<mixed> $data */
    private function json(SymfonyStyle $io, array $data): void
    {
        $io->writeln(json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }
}
