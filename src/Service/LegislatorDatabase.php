<?php

declare(strict_types=1);

namespace Survos\LegislatorsBundle\Service;

use Symfony\Component\Filesystem\Filesystem;

/**
 * The congress DuckDB file (tables `person`, `term`, `alias`, `photo`, `congress`, `state`, plus Jardinado's
 * `records`), attached read-only as `leg`.
 *
 * Bench builds it (tools/embedded-catalog/congress). `duckdb_uri` says where it is: a local path is read in place;
 * an `s3://`, `https://` or `hf://` URI is copied once into `data_dir` and read locally, or, with
 * `duckdb_cache: false`, queried remotely. With no `duckdb_uri` the file is `<data_dir>/congress.duckdb`.
 */
final class LegislatorDatabase
{
    public const string FILE = 'congress.duckdb';

    private ?\PDO $db = null;

    public function __construct(private readonly string $dataDir, private readonly ?string $uri = null, private readonly bool $cache = true)
    {
    }

    /** The file that is read. */
    public function location(): string
    {
        if (null === $this->uri) {
            return $this->localPath();
        }

        return $this->isRemote() && $this->cache ? $this->localPath() : $this->uri;
    }

    public function localPath(): string
    {
        return rtrim($this->dataDir, '/').'/'.self::FILE;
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

    /** The key of a state name or abbreviation, as in `state.keys`: "N. Y." and "NY" are both "ny". */
    public static function stateKey(string $text): string
    {
        return str_replace(' ', '', self::key($text));
    }

    /**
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
        $collection = $this->fetchAll('SELECT title, source_url, attribution FROM leg._collection')[0] ?? [];
        foreach ($this->fetchAll('SELECT filename, source_url, revision FROM leg._sources') as $source) {
            $collection['source:'.$source['filename']] = $source['source_url'];
            $collection['revision'] = $source['revision'];
        }

        return array_map(strval(...), $collection);
    }

    /** Copy the remote `duckdb_uri` into `data_dir` again, replacing the cached copy. */
    public function fetch(): string
    {
        if (null === $this->uri || !$this->isRemote()) {
            throw new \LogicException(sprintf('No remote duckdb_uri is configured; %s is read in place.', $this->location()));
        }
        $this->db = null;
        $this->download(true);

        return $this->localPath();
    }

    private function isRemote(): bool
    {
        return null !== $this->uri && 1 === preg_match('#^(s3|https?|hf)://#', $this->uri);
    }

    private function db(): \PDO
    {
        if (null !== $this->db) {
            return $this->db;
        }
        $db = self::memory();
        if ($this->isRemote() && $this->cache) {
            $this->download(false);
        } elseif ($this->isRemote()) {
            self::remote($db, (string) $this->uri);
        } elseif (!is_file($this->location())) {
            throw new \RuntimeException(sprintf('No congress database at %s: build it in bench (tools/embedded-catalog/build.sh congress) or set survos_legislators.duckdb_uri.', $this->location()));
        }
        $db->exec(sprintf('ATTACH %s AS leg (READ_ONLY)', $db->quote($this->location())));

        return $this->db = $db;
    }

    /** One writer at a time; the copy is written to `.part` and renamed, so readers never see half a file. */
    private function download(bool $force): void
    {
        $path = $this->localPath();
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
            $filesystem->remove($part);
            $db = self::memory();
            self::remote($db, (string) $this->uri);
            $db->exec(sprintf('ATTACH %s AS remote (READ_ONLY)', $db->quote((string) $this->uri)));
            $db->exec(sprintf('ATTACH %s AS local', $db->quote($part)));
            $db->exec('COPY FROM DATABASE remote TO local');
            $db->exec('DETACH local');
            unset($db);
            $filesystem->rename($part, $path, true);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function memory(): \PDO
    {
        $db = new \PDO('duckdb::memory:');
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        return $db;
    }

    private static function remote(\PDO $db, string $uri): void
    {
        $db->exec('LOAD httpfs');
        if (str_starts_with($uri, 's3://')) {
            // Credentials come from the usual AWS chain: environment, profile, instance role.
            $db->exec('CREATE OR REPLACE SECRET survos_legislators (TYPE s3, PROVIDER credential_chain)');
        }
    }
}
