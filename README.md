# survos/legislators-bundle

Every member of the US Congress since 1789, plus presidents and vice presidents, from one read-only DuckDB file,
and a resolver that links a name as a newspaper writes it ("Senator Clay", "Rep. Smith (R-Ohio)", "ex-President
Grant") to the person, using the date of the text and the state it was published in.

Deterministic, no model: the same mention, date and file give the same candidates, and every point of a score has
a reason. Use it after NER has found a person's name (media-depot's `rend:ner`), or on its own.

## The data file

`congress.duckdb` (about 14 MB) is built by Bench, which also publishes it as the Jardinado
[congress collection](https://congress.jardinado.com/):

```bash
cd ~/sites/bench && tools/embedded-catalog/build.sh congress     # var/data/embedded/congress.duckdb, about a second
```

Sources: the [unitedstates project](https://github.com/unitedstates/congress-legislators)'s current, historical and
executive files (CC0), and Wikidata for portraits and for the Wikidata ids of presidents the executive file lacks.

| Table | Rows | What |
|---|---|---|
| `person` | 12,798 | id (Bioguide id, or `govtrack-<id>` for executives never in Congress), name parts, birthday, Wikidata, ICPSR, GovTrack; `ids`, `other_names`, `family`, `leadership_roles` as VARIANT |
| `term` | 45,669 | office (`senate`, `house`, `president`, `vice_president`), state, district, class, party, dates, `first_congress`/`last_congress`; `party_affiliations` as VARIANT |
| `alias` | 55,497 | `name_key()` of each name form (last, first last, initials, nickname, official, former names) → person |
| `photo` | 10,824 | Wikimedia Commons portrait (Wikidata P18): file, 330 px thumbnail URL, file page |
| `congress` | 125 | nominal start and end of each Congress |
| `state` | 59 | states, DC and territories (including Dakota and Orleans), with the abbreviations old papers use ("Penn'a", "N. Dak.") |

`records`, `record_details`, `_collection` and the FTS tables are Jardinado's. Portraits carry their own Commons
licenses: check `photo.file_page` before reusing one (survos/wiki-bundle's `CommonsService::imageInfo()` reads license
and author).

## Configuration

```yaml
survos_legislators:
    duckdb_uri: '%kernel.project_dir%/../bench/var/data/embedded/congress.duckdb'   # local path: read in place
    # duckdb_uri: 'hf://datasets/museado/congress/congress.duckdb'                   # remote: copied once into data_dir
    # data_dir: '%kernel.project_dir%/var/legislators'
    # duckdb_cache: true
```

Requires `ext-pdo_duckdb` (2.0 or later: the file uses VARIANT columns).

## Use

```php
$result = $resolver->resolve('Senator Clay', new \DateTimeImmutable('1840-06-01'), place: 'KY');
$result['candidates'][0]->id;        // C000482, Henry Clay
$result['candidates'][0]->reasons;   // ['+0 name form last', '+40 in office on 1840-06-01', '+15 title fits the office', '+8 serves the state …']
$result['ambiguous'];                // without place: true, Clement Comer Clay of Alabama was also a senator then
```

```bash
bin/console legislators:resolve "Mr. Lincoln" --date=1848-02-01 --place=IL
bin/console legislators:resolve "Rep. Smith (R-Ohio)" --date=1950-03-01 --format=json
bin/console legislators:show C000482
bin/console legislators:info
```

With survos/command-bundle and symfony/mcp-bundle installed, `legislators:resolve` and `legislators:show` are MCP
tools (`legislator_resolve`, `legislator_show`), public and read-only.

### How a mention is scored

The mention is taken apart first: leading titles give an office hint (Senator → senate, Rep./Congressman → house,
President, Vice-President; Mr., Hon., Gen. and the like are dropped), "of Kentucky" and "(R-Ohio)" give a state and
party. The rest is looked up in `alias`; with no match, "J. Smith" falls back to surname plus first initial.

| Rule | Points |
|---|---|
| full name form matched (first last, official, nickname …) | +10 to +15 |
| in office on the date | +40 |
| out of office: within 2 years / 2–10 / 10–30 / 30+ years of a term | +15 / +5 / −10 / −30 |
| title fits the office then held / an earlier office / no office held | +15 / +5 / −20 |
| state in the text: served it then / another time / never | +25 / +10 / −30 |
| party letter fits / does not | +8 / −8 |
| serves the state the text was published in | +8 |
| under 21 on the date | dropped |

`ambiguous` is true when the top two are within 10 points. The weights are a first guess, not yet checked against
hand-linked articles.

## Tests

```bash
LEGISLATORS_DUCKDB=~/sites/bench/var/data/embedded/congress.duckdb vendor/bin/phpunit
```

Without `LEGISLATORS_DUCKDB` the resolver tests are skipped; the mention parser and boot tests still run.
