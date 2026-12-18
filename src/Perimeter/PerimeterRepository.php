<?php

namespace App\Perimeter;

use App\EasyVista\EasyVistaDatabase;
use App\Text\TextNormalizer;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Lecture (base EasyVista, lecture seule) des périmètres des entrées du catalogue et de la situation des agents.
 *
 *  - Périmètre d'entité : SD_CATALOG_DEPARTMENT → AM_DEPARTMENT (arbre LFT / RGT, sous-entités comprises) ;
 *  - périmètre de localisation : SD_CATALOG_LOCATION → AM_LOCATION (même principe) ;
 *  - agent : AM_EMPLOYEE (DEPARTMENT_ID, LOCATION_ID, colonnes des fonctions d'encadrement).
 *
 * Mis en cache 10 minutes.
 */
class PerimeterRepository
{
    private const TTL = 600;

    public function __construct(
        private readonly EasyVistaDatabase $db,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->db->isConfigured();
    }

    /**
     * Entrées actives du catalogue, par clé d'intitulé (TextNormalizer::key) : une liste par entrée
     * (plusieurs entrées peuvent porter le même intitulé), avec ses intervalles [LFT, RGT] d'entités et de localisations.
     * Listes vides = entrée ouverte à tous.
     * $pathPrefix (ex. « Demande de service/DSI ») : seules les entrées rangées sous ce chemin (SD_CATALOG_PATH).
     *
     * @return array<string, list<array{d: list<array{0: int, 1: int}>, l: list<array{0: int, 1: int}>}>>
     */
    public function catalogPerimeters(string $pathPrefix = ''): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $pathPrefix = trim($pathPrefix, " /");

        return $this->cache->get('calipso_perimetres_catalogue_'.md5($pathPrefix), function (ItemInterface $item) use ($pathPrefix): array {
            $item->expiresAfter(self::TTL);
            try {
                return $this->loadCatalogPerimeters($pathPrefix);
            } catch (\Throwable $e) {
                $item->expiresAfter(60);
                $this->logger->error('Périmètres du catalogue illisibles : {message}', ['message' => $e->getMessage()]);

                return [];
            }
        });
    }

    /** @param array<string, string> $functionColumns fonction → colonne de AM_EMPLOYEE */
    public function agentById(string $employeeId, array $functionColumns = []): ?AgentScope
    {
        return '' === $employeeId ? null : $this->agent('id', $employeeId, $functionColumns);
    }

    /** @param array<string, string> $functionColumns fonction → colonne de AM_EMPLOYEE */
    public function agentByEmail(string $email, array $functionColumns = []): ?AgentScope
    {
        return '' === trim($email) ? null : $this->agent('email', mb_strtolower(trim($email)), $functionColumns);
    }

    /** @param array<string, string> $functionColumns */
    private function agent(string $by, string $value, array $functionColumns): ?AgentScope
    {
        if (!$this->isAvailable()) {
            return null;
        }
        $functionColumns = array_filter($functionColumns, static fn ($c) => \is_string($c) && 1 === preg_match('/^[A-Za-z0-9_]+$/', $c));
        $key = 'calipso_agent_'.$by.'_'.md5($value.'|'.json_encode($functionColumns));
        $data = $this->cache->get($key, function (ItemInterface $item) use ($by, $value, $functionColumns): ?array {
            $item->expiresAfter(self::TTL);
            try {
                return $this->loadAgent($by, $value, $functionColumns)?->toArray();
            } catch (\Throwable $e) {
                // Colonne de fonction absente de cette instance : nouvel essai sans les fonctions
                $this->logger->error('Fiche agent illisible en base ({by}) : {message}', ['by' => $by, 'message' => $e->getMessage()]);
                try {
                    return $this->loadAgent($by, $value, [])?->toArray();
                } catch (\Throwable) {
                    $item->expiresAfter(60);

                    return null;
                }
            }
        });

        return null === $data ? null : AgentScope::fromArray($data);
    }

    /** @param array<string, string> $functionColumns */
    private function loadAgent(string $by, string $value, array $functionColumns): ?AgentScope
    {
        $c = $this->db->connection();
        $platform = $c->getDatabasePlatform();
        $qb = $c->createQueryBuilder()
            ->select('d.LFT AS D_LFT', 'l.LFT AS L_LFT', 'd.DEPARTMENT_FR AS D_LABEL')
            ->from($this->db->table('AM_EMPLOYEE'), 'e')
            ->leftJoin('e', $this->db->table('AM_DEPARTMENT'), 'd', 'd.DEPARTMENT_ID = e.DEPARTMENT_ID')
            ->leftJoin('e', $this->db->table('AM_LOCATION'), 'l', 'l.LOCATION_ID = e.LOCATION_ID')
            ->setMaxResults(1);
        $aliases = [];
        foreach (array_values($functionColumns) as $i => $column) {
            $qb->addSelect('e.'.$platform->quoteSingleIdentifier($column).' AS F'.$i);
            $aliases['F'.$i] = array_keys($functionColumns)[$i];
        }
        if ('id' === $by) {
            $qb->where('e.EMPLOYEE_ID = :v');
        } else {
            $qb->where('LOWER(e.E_MAIL) = :v');
        }
        $row = $qb->setParameter('v', $value)->fetchAssociative();
        if (false === $row) {
            return null;
        }
        $row = array_change_key_case($row, \CASE_UPPER);
        $functions = [];
        foreach ($aliases as $alias => $function) {
            if (self::truthy($row[$alias] ?? null)) {
                $functions[] = $function;
            }
        }

        return new AgentScope(
            null !== ($row['D_LFT'] ?? null) ? (int) $row['D_LFT'] : null,
            null !== ($row['L_LFT'] ?? null) ? (int) $row['L_LFT'] : null,
            $functions,
            (string) ($row['D_LABEL'] ?? ''),
        );
    }

    /** @return array<string, list<array{d: list<array{0: int, 1: int}>, l: list<array{0: int, 1: int}>}>> */
    private function loadCatalogPerimeters(string $pathPrefix): array
    {
        $c = $this->db->connection();
        $active = '(c.END_DATE IS NULL OR c.END_DATE > CURRENT_TIMESTAMP)';
        $qb = $c->createQueryBuilder()
            ->select('c.SD_CATALOG_ID AS ID', 'c.TITLE_FR AS TITLE')
            ->from($this->db->table('SD_CATALOG'), 'c')
            ->where($active);
        if ('' !== $pathPrefix) {
            $qb->innerJoin('c', $this->db->table('SD_CATALOG_PATH'), 'p', 'p.SD_CATALOG_ID = c.SD_CATALOG_ID')
                ->andWhere('p.SD_CATALOG_PATH_FR LIKE :prefix')
                ->setParameter('prefix', $pathPrefix.'/%');
        }
        $entries = $qb->fetchAllAssociative();

        $intervals = ['d' => [], 'l' => []];
        foreach (['d' => ['SD_CATALOG_DEPARTMENT', 'AM_DEPARTMENT', 'DEPARTMENT_ID'], 'l' => ['SD_CATALOG_LOCATION', 'AM_LOCATION', 'LOCATION_ID']] as $kind => [$link, $tree, $idColumn]) {
            $rows = $c->createQueryBuilder()
                ->select('p.SD_CATALOG_ID AS ID', 't.LFT AS LFT', 't.RGT AS RGT')
                ->from($this->db->table($link), 'p')
                ->innerJoin('p', $this->db->table($tree), 't', sprintf('t.%1$s = p.%1$s', $idColumn))
                // Ligne de périmètre elle-même datée
                ->where('p.END_DATE IS NULL OR p.END_DATE > CURRENT_TIMESTAMP')
                ->fetchAllAssociative();
            foreach ($rows as $r) {
                $r = array_change_key_case($r, \CASE_UPPER);
                $intervals[$kind][(string) $r['ID']][] = [(int) $r['LFT'], (int) $r['RGT']];
            }
        }

        $map = [];
        foreach ($entries as $e) {
            $e = array_change_key_case($e, \CASE_UPPER);
            $key = TextNormalizer::key((string) $e['TITLE']);
            if ('' === $key) {
                continue;
            }
            $id = (string) $e['ID'];
            $map[$key][] = ['d' => $intervals['d'][$id] ?? [], 'l' => $intervals['l'][$id] ?? []];
        }

        return $map;
    }

    private static function truthy(mixed $v): bool
    {
        if (\is_bool($v)) {
            return $v;
        }
        $v = mb_strtolower(trim((string) $v));

        return '' !== $v && !\in_array($v, ['0', 'non', 'n', 'no', 'false', 'faux'], true);
    }
}
