<?php
declare(strict_types=1);

namespace Sangia\Api\Harvest;

use PDO;
use Throwable;

/**
 * Tabel institutions sebagai daftar institusi kanonik berbasis ROR.
 *
 *  - Satu ROR ID = satu institusi. Institusi lain yang ternyata ber-ROR sama (mis. "Universitas
 *    Hasanuddin" dan "Hasanuddin University") digabung ke institusi pertama: semua rujukan
 *    (researchers, researcher_affiliations, publication_affiliations, research_projects)
 *    dipindahkan, nama lama disimpan sebagai alias, dan baris duplikat diberi merged_into — tidak
 *    dihapus, sehingga tautan /institutions/<kode> lama tetap bisa diarahkan ke institusi kanonik.
 *  - Nama tampilan = nama kanonik ROR (ror_display); nama dalam bahasa lain, alias, dan akronim
 *    masuk institution_aliases dan dipakai untuk mencocokkan penulisan berbeda.
 */
final class InstitutionRegistry
{
    /** @var array<string,int|null> */
    private array $nameCache = [];

    public function __construct(private PDO $pdo)
    {
        AffiliationSchema::ensure($pdo);
    }

    /** Ikuti merged_into sampai institusi kanonik. */
    public function canonical(int $id): int
    {
        $st = $this->pdo->prepare('SELECT merged_into FROM institutions WHERE id = ?');
        for ($i = 0; $i < 6; $i++) {
            $st->execute([$id]);
            $next = $st->fetchColumn();
            if ($next === false || $next === null || (int) $next === $id) {
                return $id;
            }
            $id = (int) $next;
        }
        return $id;
    }

    public function byRor(string $rorId): ?int
    {
        $st = $this->pdo->prepare('SELECT id FROM institutions WHERE ror_id = ?');
        $st->execute([$rorId]);
        $id = $st->fetchColumn();
        return $id === false ? null : $this->canonical((int) $id);
    }

    /**
     * Institusi dengan nama atau alias yang sama persis (tanpa beda huruf besar/kecil & spasi).
     * Bila negara diketahui, institusi beda negara tidak dianggap sama.
     */
    public function byName(string $name, ?string $country = null): ?int
    {
        $key = self::key($name);
        if ($key === '') {
            return null;
        }
        $cacheKey = $key . '|' . ($country ?? '');
        if (array_key_exists($cacheKey, $this->nameCache)) {
            return $this->nameCache[$cacheKey];
        }
        $found = null;
        $st = $this->pdo->prepare(
            'SELECT id, country FROM institutions WHERE LOWER(TRIM(name)) = ? ORDER BY CASE WHEN merged_into IS NULL THEN 0 ELSE 1 END, id'
        );
        $st->execute([$key]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($country === null || empty($r['country']) || strtoupper((string) $r['country']) === $country) {
                $found = $this->canonical((int) $r['id']);
                break;
            }
        }
        if ($found === null) {
            $st = $this->pdo->prepare(
                'SELECT a.institution_id, i.country FROM ' . AffiliationSchema::ALIASES . ' a
                 JOIN institutions i ON i.id = a.institution_id
                 WHERE LOWER(TRIM(a.alias)) = ? AND a.kind <> \'acronym\' ORDER BY a.institution_id'
            );
            $st->execute([$key]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($country === null || empty($r['country']) || strtoupper((string) $r['country']) === $country) {
                    $found = $this->canonical((int) $r['institution_id']);
                    break;
                }
            }
        }
        return $this->nameCache[$cacheKey] = $found;
    }

    /**
     * Institusi untuk afiliasi ber-ROR (OpenAlex/Crossref): cari menurut ROR, lalu menurut nama
     * (institusi lama tanpa ROR diberi ROR ini), selain itu dibuat baru. Nama kanonik, alias, dan
     * lokasi dilengkapi RorTask.
     */
    public function forRor(string $rorId, string $name, ?string $country): int
    {
        $id = $this->byRor($rorId);
        if ($id !== null) {
            return $id;
        }
        $byName = $name !== '' ? $this->byName($name, $country) : null;
        if ($byName !== null) {
            $st = $this->pdo->prepare('SELECT ror_id FROM institutions WHERE id = ?');
            $st->execute([$byName]);
            $current = $st->fetchColumn();
            if ($current === null || $current === false || $current === '') {
                $this->pdo->prepare('UPDATE institutions SET ror_id = ?, ror_checked_at = NULL, ror_status = NULL WHERE id = ?')
                    ->execute([$rorId, $byName]);
                return $byName;
            }
            // nama sama tetapi ROR lain: organisasi berbeda yang kebetulan senama — buat baru
        }
        $this->pdo->prepare('INSERT INTO institutions (name, country, ror_id) VALUES (?, ?, ?)')
            ->execute([mb_substr($name !== '' ? $name : $rorId, 0, 255), $country, $rorId]);
        $new = (int) $this->pdo->lastInsertId();
        $this->nameCache = [];
        return $new;
    }

    /**
     * Terapkan rekaman ROR ke institusi $id. Bila ROR ini sudah dimiliki institusi lain, $id
     * digabung ke institusi itu. Mengembalikan id institusi kanonik.
     */
    public function applyRor(int $id, array $org): int
    {
        $id = $this->canonical($id);
        $owner = $this->byRor($org['ror_id']);
        if ($owner !== null && $owner !== $id) {
            $this->merge($id, $owner);
            $id = $owner;
        }
        $st = $this->pdo->prepare('SELECT name FROM institutions WHERE id = ?');
        $st->execute([$id]);
        $oldName = (string) $st->fetchColumn();
        if ($oldName !== '' && self::key($oldName) !== self::key($org['name'])) {
            $this->addAlias($id, $oldName, 'name', null);
        }
        $this->pdo->prepare(
            'UPDATE institutions SET ror_id = ?, name = ?, acronym = COALESCE(acronym, ?), country = COALESCE(?, country),
                 city = COALESCE(?, city), website_url = COALESCE(website_url, ?), ror_checked_at = ?, ror_status = \'ok\'
             WHERE id = ?'
        )->execute([$org['ror_id'], $org['name'], $org['acronym'], $org['country'], $org['city'], $org['website'], date('Y-m-d H:i:s'), $id]);
        foreach ($org['aliases'] as $a) {
            $this->addAlias($id, $a['alias'], $a['kind'], $a['lang']);
        }
        if ($org['country'] !== null) {
            $this->pdo->prepare('UPDATE researchers SET country = ? WHERE institution_id = ? AND (country IS NULL OR country = \'\')')
                ->execute([$org['country'], $id]);
        }
        $this->nameCache = [];
        return $id;
    }

    /** Gabungkan institusi $dup ke $target (keduanya tetap ada; $dup.merged_into = $target). */
    public function merge(int $dup, int $target): void
    {
        $dup = $this->canonical($dup);
        $target = $this->canonical($target);
        if ($dup === $target) {
            return;
        }
        $st = $this->pdo->prepare('SELECT * FROM institutions WHERE id = ?');
        $st->execute([$dup]);
        $d = $st->fetch(PDO::FETCH_ASSOC) ?: [];

        $this->pdo->beginTransaction();
        try {
            foreach ([
                'UPDATE researchers SET institution_id = ? WHERE institution_id = ?',
                'UPDATE ' . AffiliationSchema::CURRENT . ' SET institution_id = ? WHERE institution_id = ?',
                'UPDATE ' . AffiliationSchema::AFFIL . ' SET institution_id = ? WHERE institution_id = ?',
                'UPDATE institutions SET merged_into = ? WHERE merged_into = ?',
            ] as $sql) {
                $this->pdo->prepare($sql)->execute([$target, $dup]);
            }
            $scopus = $d['scopus_affil_id'] ?? null;
            $this->pdo->prepare(
                'UPDATE institutions SET merged_into = ?, ror_status = \'merged\', ror_checked_at = ?, scopus_affil_id = NULL WHERE id = ?'
            )->execute([$target, date('Y-m-d H:i:s'), $dup]);
            $this->pdo->prepare(
                'UPDATE institutions SET acronym = COALESCE(acronym, ?), country = COALESCE(country, ?), city = COALESCE(city, ?),
                     website_url = COALESCE(website_url, ?), scopus_affil_id = COALESCE(scopus_affil_id, ?) WHERE id = ?'
            )->execute([$d['acronym'] ?? null, $d['country'] ?? null, $d['city'] ?? null, $d['website_url'] ?? null, $scopus, $target]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        // di luar transaksi: tabel ini tidak ada di setiap instalasi (PostgreSQL membatalkan transaksi bila gagal)
        $this->optional('UPDATE research_projects SET institution_id = ? WHERE institution_id = ?', [$target, $dup]);
        if (!empty($d['name'])) {
            $this->addAlias($target, (string) $d['name'], 'name', null);
        }
        $st = $this->pdo->prepare('SELECT alias, kind, lang FROM ' . AffiliationSchema::ALIASES . ' WHERE institution_id = ?');
        $st->execute([$dup]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $this->addAlias($target, (string) $a['alias'], (string) $a['kind'], $a['lang']);
        }
        $this->nameCache = [];
    }

    public function addAlias(int $id, string $alias, string $kind, ?string $lang): void
    {
        $alias = trim(mb_substr($alias, 0, 255));
        if ($alias === '') {
            return;
        }
        $st = $this->pdo->prepare('SELECT 1 FROM ' . AffiliationSchema::ALIASES . ' WHERE institution_id = ? AND LOWER(alias) = ?');
        $st->execute([$id, mb_strtolower($alias)]);
        if ($st->fetchColumn()) {
            return;
        }
        try {
            $this->pdo->prepare('INSERT INTO ' . AffiliationSchema::ALIASES . ' (institution_id, alias, kind, lang) VALUES (?, ?, ?, ?)')
                ->execute([$id, $alias, $kind, $lang]);
        } catch (Throwable) {
            // sudah ada (beda kolasi)
        }
    }

    public static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
    }

    private function optional(string $sql, array $params): void
    {
        try {
            $this->pdo->prepare($sql)->execute($params);
        } catch (Throwable) {
            // tabel tidak ada di instalasi ini
        }
    }
}
