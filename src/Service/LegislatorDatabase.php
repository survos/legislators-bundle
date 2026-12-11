<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle\Service;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The congress lookup tables (`person`, `term`, `alias`, `photo`, `congress`, `state`, `state_key`), read-only,
 * from either `congress.duckdb` or `congress.sqlite`. Bench builds both (tools/embedded-catalog/congress) with the
 * same tables and columns, so callers run the same SQL on either; only `pdo_sqlite` or `pdo_duckdb` is needed.
 *
 * `uri` is a local path (read in place) or an `https://` or `hf://datasets/<org>/<name>/<file>` URL, downloaded
 * once into `data_dir` over plain HTTPS. With no `uri` the file is `<data_dir>/congress.duckdb` when pdo_duckdb is
 * loaded and that file exists, otherwise `<data_dir>/congress.sqlite`.
 */
final class LegislatorDatabase
{
    public const string NAME = 'congress';

    private ?\PDO $db = null;
    private readonly HttpClientInterface $http;

    public function __construct(private readonly string $dataDir, private readonly ?string $uri = null, ?HttpClientInterface $http = null)
    {
        $this->http = $http ?? HttpClient::create();
    }

    /** The local file that is read (a remote `uri` is read from its downloaded copy). */
    public function location(): string
    {
        if (null !== $this->uri && !$this->isRemote()) {
            return $this->uri;
        }
        if (null !== $this->uri) {
            return rtrim($this->dataDir, '/').'/'.basename((string) parse_url($this->uri, PHP_URL_PATH));
        }
        $duckdb = rtrim($this->dataDir, '/').'/'.self::NAME.'.duckdb';

        return extension_loaded('pdo_duckdb') && is_file($duckdb) ? $duckdb : rtrim($this->dataDir, '/').'/'.self::NAME.'.sqlite';
    }

    /** `duckdb` or `sqlite`, from the file's extension. */
    public function driver(): string
    {
        return str_ends_with($this->location(), '.duckdb') ? 'duckdb' : 'sqlite';
    }

    /**
     * The lookup key of a name, the same as the file's `name_key()` macro: lowercase, accents and apostrophes
     * dropped, every other run of non-alphanumerics one space. "O’Brien, Jr." is "obrien jr".
     */
    public static function key(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $text = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($text, \Normalizer::FORM_D));
        }
        $text = str_replace(["'", '’', '‘'], '', mb_strtolower($text));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $text));
    }

    /** The key of a state name or abbreviation, as in `state_key.key`: "N. Y." and "NY" are both "ny". */
    public static function stateKey(string $text): string
    {
        return str_replace(' ', '', self::key($text));
    }

    /**
     * Run SQL that both DuckDB and SQLite accept. Dates are `YYYY-MM-DD` strings in both files.
     *
     * @param list<scalar|null> $params
     *
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        $statement = $this->db()->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string, string> where the file came from: `_collection` and `_sources` rows */
    public function provenance(): array
    {
        $collection = $this->fetchAll('SELECT title, source_url, attribution FROM _collection')[0] ?? [];
        foreach ($this->fetchAll('SELECT filename, source_url, revision FROM _sources') as $source) {
            $collection['source:'.$source['filename']] = $source['source_url'];
            $collection['revision'] = $source['revision'];
        }

        return array_map(strval(...), $collection);
    }

    /** Download the remote `uri` into `data_dir` again, replacing the copy. */
    public function fetch(): string
    {
        if (!$this->isRemote()) {
            throw new \LogicException(sprintf('No remote uri is configured; %s is read in place.', $this->location()));
        }
        $this->db = null;
        $this->download(true);

        return $this->location();
    }

    private function isRemote(): bool
    {
        return null !== $this->uri && 1 === preg_match('#^(https?|hf)://#', $this->uri);
    }

    /** hf://datasets/<org>/<name>/<path> is the dataset file's resolve/main URL. */
    private function httpUrl(): string
    {
        $uri = (string) $this->uri;
        if (preg_match('#^hf://datasets/([^/]+/[^/]+)/(.+)$#', $uri, $m)) {
            return sprintf('https://huggingface.co/datasets/%s/resolve/main/%s', $m[1], $m[2]);
        }

        return $uri;
    }

    private function db(): \PDO
    {
        if (null !== $this->db) {
            return $this->db;
        }
        if ($this->isRemote()) {
            $this->download(false);
        }
        $path = $this->location();
        if (!is_file($path)) {
            throw new \RuntimeException(sprintf('No congress database at %s: build it in bench (tools/embedded-catalog/build.sh congress) or set survos_legislators.uri.', $path));
        }
        if ('duckdb' === $this->driver()) {
            $db = new \PDO('duckdb::memory:');
            $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $db->exec(sprintf('ATTACH %s AS congress (READ_ONLY)', $db->quote($path)));
            $db->exec('USE congress');
        } else {
            $db = new \PDO('sqlite:'.$path, null, null, [\Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY]);
            $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        }

        return $this->db = $db;
    }

    /** One downloader at a time; the file is written to `.part` and renamed, so readers never see half a file. */
    private function download(bool $force): void
    {
        $path = $this->location();
        if (!$force && is_file($path)) {
            return;
        }
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->dataDir);
        $lock = fopen($path.'.lock', 'c');
        if (false === $lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock '.$path);
        }
        try {
            if (!$force && is_file($path)) {
                return;
            }
            $part = $path.'.part';
            $out = fopen($part, 'w');
            if (false === $out) {
                throw new \RuntimeException('Cannot write '.$part);
            }
            try {
                $response = $this->http->request('GET', $this->httpUrl());
                foreach ($this->http->stream($response) as $chunk) {
                    fwrite($out, $chunk->getContent());
                }
            } finally {
                fclose($out);
            }
            $filesystem->rename($part, $path, true);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
