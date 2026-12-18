<?php

namespace App\EasyVista;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Historique des demandes d'un agent, lu dans la base EasyVista (lecture seule).
 *
 * Demandes dont l'agent est le DEMANDEUR (SD_REQUEST.REQUESTOR_ID), comptées par intitulé de l'entrée du catalogue
 * choisie à la création (INITIAL_SD_CATALOG_ID : une requalification ne change pas ce que l'agent a demandé),
 * sur les MONTHS derniers mois ; erreurs de saisie et modèles écartés. Mis en cache 10 minutes.
 */
class RequestHistory
{
    public const MONTHS = 24;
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
     * Intitulés du catalogue, du plus demandé au moins demandé (à égalité : le plus récent d'abord).
     *
     * @return list<string>
     */
    public function mostRequested(string $employeeId, int $limit = 50): array
    {
        if ('' === $employeeId || !$this->isAvailable()) {
            return [];
        }

        return $this->cache->get('calipso_frequents_'.md5($employeeId.'|'.$limit), function (ItemInterface $item) use ($employeeId, $limit): array {
            $item->expiresAfter(self::TTL);
            try {
                return $this->load($employeeId, $limit);
            } catch (\Throwable $e) {
                $item->expiresAfter(60);
                $this->logger->error('Historique des demandes illisible en base : {message}', ['message' => $e->getMessage()]);

                return [];
            }
        });
    }

    /** @return list<string> */
    private function load(string $employeeId, int $limit): array
    {
        $rows = $this->db->connection()->createQueryBuilder()
            ->select('c.TITLE_FR AS TITLE', 'COUNT(*) AS N', 'MAX(r.SUBMIT_DATE_UT) AS LAST_DATE')
            ->from($this->db->table('SD_REQUEST'), 'r')
            ->innerJoin('r', $this->db->table('SD_CATALOG'), 'c', 'c.SD_CATALOG_ID = COALESCE(r.INITIAL_SD_CATALOG_ID, r.SD_CATALOG_ID)')
            ->where('r.REQUESTOR_ID = :id')
            ->andWhere('r.SUBMIT_DATE_UT >= :since')
            ->andWhere('r.IS_INPUT_ERROR IS NULL OR r.IS_INPUT_ERROR = 0')
            ->andWhere('r.IS_TEMPLATE IS NULL OR r.IS_TEMPLATE = 0')
            ->andWhere('c.TITLE_FR IS NOT NULL')
            ->groupBy('c.TITLE_FR')
            ->orderBy('N', 'DESC')
            ->addOrderBy('LAST_DATE', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('id', $employeeId)
            ->setParameter('since', (new \DateTimeImmutable(sprintf('-%d months', self::MONTHS)))->format('Y-m-d H:i:s'))
            ->fetchAllAssociative();

        return array_values(array_map(static fn (array $r) => trim((string) array_change_key_case($r, \CASE_UPPER)['TITLE']), $rows));
    }
}
