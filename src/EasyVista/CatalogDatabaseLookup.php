<?php

namespace App\EasyVista;

use App\EasyVista\Dto\CatalogRef;
use Psr\Log\LoggerInterface;

/**
 * Retrouve une entrée du catalogue dans la base EasyVista (lecture seule) et son CATALOG_GUID
 * (seul identifiant accepté par POST /requests) :
 *  - par son code (SD_CATALOG.CODE : colonne code de l'export, réglages code_incident_defaut / code_demande_generique) ;
 *  - service : par son intitulé (SD_CATALOG.TITLE_FR) ;
 *  - sujet d'incident : par son chemin complet (SD_CATALOG_PATH.SD_CATALOG_PATH_FR), puis par son nom.
 * Les entrées terminées (END_DATE passée) sont écartées.
 */
class CatalogDatabaseLookup
{
    public function __construct(
        private readonly EasyVistaDatabase $db,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->db->isConfigured();
    }

    public function byCode(string $code): ?CatalogRef
    {
        return $this->find('c.CODE = :value', $code);
    }

    /** $pathPrefix : seulement une entrée rangée sous ce chemin (ex. « Demande de service/DSI »), vide = partout */
    public function byTitle(string $title, string $pathPrefix = ''): ?CatalogRef
    {
        $pathPrefix = trim($pathPrefix, ' /');

        return '' === $pathPrefix
            ? $this->find('c.TITLE_FR = :value', $title)
            : $this->find('c.TITLE_FR = :value AND p.SD_CATALOG_PATH_FR LIKE :parent', $title, true, $pathPrefix.'/%');
    }

    public function byPath(string $path, string $name): ?CatalogRef
    {
        $ref = $this->find('p.SD_CATALOG_PATH_FR = :value', $path, true);
        if (null !== $ref) {
            return $ref;
        }
        // Chemin enregistré autrement (avec ou sans le nom final) : le nom, sous le même chemin parent
        $parent = substr($path, 0, (int) strrpos($path, '/'));

        return '' !== $parent ? $this->find('c.TITLE_FR = :value AND p.SD_CATALOG_PATH_FR LIKE :parent', $name, true, $parent.'%') : null;
    }

    /**
     * Toutes les entrées portant cet intitulé, terminées comprises (diagnostic).
     *
     * @return list<array{id: string, code: string, guid: string, end: string}>
     */
    public function rowsByTitle(string $title): array
    {
        $rows = $this->db->connection()->createQueryBuilder()
            ->select('c.SD_CATALOG_ID', 'c.CODE', 'c.CATALOG_GUID', 'c.END_DATE')
            ->from($this->db->table('SD_CATALOG'), 'c')
            ->where('c.TITLE_FR = :title')
            ->setParameter('title', $title)
            ->orderBy('c.SD_CATALOG_ID', 'DESC')
            ->fetchAllAssociative();

        return array_map(static function (array $r): array {
            $r = array_change_key_case($r, \CASE_UPPER);

            return ['id' => (string) $r['SD_CATALOG_ID'], 'code' => trim((string) $r['CODE']), 'guid' => (string) $r['CATALOG_GUID'], 'end' => (string) $r['END_DATE']];
        }, $rows);
    }

    private function find(string $where, string $value, bool $withPath = false, ?string $parent = null): ?CatalogRef
    {
        if (!$this->db->isConfigured()) {
            return null;
        }
        try {
            $qb = $this->db->connection()->createQueryBuilder()
                ->select('c.SD_CATALOG_ID', 'c.CODE', 'c.CATALOG_GUID')
                ->from($this->db->table('SD_CATALOG'), 'c')
                ->where($where)
                ->andWhere('c.END_DATE IS NULL OR c.END_DATE > CURRENT_TIMESTAMP')
                ->setParameter('value', $value)
                ->orderBy('c.SD_CATALOG_ID', 'DESC')
                ->setMaxResults(1);
            if ($withPath) {
                $qb->innerJoin('c', $this->db->table('SD_CATALOG_PATH'), 'p', 'p.SD_CATALOG_ID = c.SD_CATALOG_ID');
            }
            if (null !== $parent) {
                $qb->setParameter('parent', $parent);
            }
            $row = $qb->fetchAssociative();
        } catch (\Throwable $e) {
            $this->logger->error('Catalogue EasyVista illisible en base : {message}', ['message' => $e->getMessage()]);

            return null;
        }
        if (false === $row) {
            return null;
        }
        $row = array_change_key_case($row, \CASE_UPPER);
        $ref = new CatalogRef((string) ($row['CATALOG_GUID'] ?? ''), trim((string) ($row['CODE'] ?? '')));

        return $ref->hasGuid() ? $ref : null;
    }
}
