<?php

namespace App\EasyVista;

use App\Catalog\Model\IncidentSubject;
use App\EasyVista\Dto\CatalogRef;
use App\EasyVista\Exception\CatalogCodeNotFoundException;
use App\Text\TextNormalizer;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Retrouve le CATALOG_GUID d'un sujet d'incident ou d'un service : POST /requests ne reçoit que Catalog_GUID,
 * EasyVista ne retrouvant pas l'entrée du catalogue par Catalog_Code.
 *
 * Un code connu (colonne code de l'export CSV, réglages code_incident_defaut / code_demande_generique) sert
 * seulement à retrouver le GUID. Ordre de recherche :
 *  1. base EasyVista en lecture seule, si EASYVISTA_DATABASE_URL est renseignée : par le code, puis par le
 *     chemin (incident) ou l'intitulé (service) ;
 *  2. table data/catalog-codes.json produite par « php bin/console calipso:catalogue:sync-codes » ;
 *  3. API (GET /catalog-requests), mise en cache 24 h.
 */
class CatalogCodeResolver
{
    /** @var array{titles: array<string, string>, paths: array<string, string>}|null */
    private ?array $codes = null;

    /** @param array<string, mixed> $easyvistaOptions */
    public function __construct(
        private readonly EasyVistaClientInterface $client,
        private readonly CacheInterface $cache,
        private readonly string $codesFile,
        private readonly array $easyvistaOptions,
        private readonly ?CatalogDatabaseLookup $database = null,
    ) {
    }

    public function incidentPrefix(): string
    {
        return (string) ($this->easyvistaOptions['prefixe_incidents'] ?? 'Incidents/IT');
    }

    /** @throws CatalogCodeNotFoundException */
    public function forIncident(?IncidentSubject $subject): CatalogRef
    {
        if (null === $subject) {
            $default = (string) ($this->easyvistaOptions['code_incident_defaut'] ?? '');

            return $this->lookup('Sujet par défaut', $this->incidentPrefix().'/Sujet par défaut', '' !== $default ? $default : null);
        }

        return $this->lookup($subject->name, $subject->catalogPath($this->incidentPrefix()));
    }

    /** @throws CatalogCodeNotFoundException */
    public function forService(string $title, ?string $knownCode = null): CatalogRef
    {
        if ('Demande générique' === $title && '' !== (string) ($this->easyvistaOptions['code_demande_generique'] ?? '')) {
            $knownCode = (string) $this->easyvistaOptions['code_demande_generique'];
        }

        return $this->lookup($title, null, null !== $knownCode && '' !== $knownCode ? $knownCode : null, 'Demande générique' === $title ? '' : $this->requestPath());
    }

    /** Chemin du catalogue des demandes gérées (réglage chemin_demandes, ex. « Demande de service/DSI ») */
    public function requestPath(): string
    {
        return trim((string) ($this->easyvistaOptions['chemin_demandes'] ?? ''), ' /');
    }

    private function lookup(string $title, ?string $path, ?string $code = null, string $requestPath = ''): CatalogRef
    {
        // 1. Base EasyVista : la source la plus sûre (un service : l'entrée rangée sous le chemin géré)
        if ($this->database?->isAvailable()) {
            $ref = null !== $code ? $this->database->byCode($code) : null;
            $ref ??= null !== $path ? $this->database->byPath($path, $title) : $this->database->byTitle($title, $requestPath);
            if (null !== $ref) {
                return $ref;
            }
        }

        // 2. Table de synchronisation : GUID (ancien format : code, qui sert alors à chercher le GUID)
        $codes = $this->codes();
        $stored = null !== $path ? ($codes['paths'][TextNormalizer::key($path)] ?? null) : ($codes['titles'][TextNormalizer::key($title)] ?? null);
        if (null !== $stored && '' !== $stored) {
            if (CatalogRef::looksLikeGuid($stored)) {
                return new CatalogRef($stored, (string) $code);
            }
            $code ??= $stored;
        }

        // 3. API : par le code, puis par le chemin ou l'intitulé
        $ref = (null !== $code ? $this->fromApi($title, $path, $code) : null) ?? $this->fromApi($title, $path, null);
        if (null !== $ref) {
            return $ref;
        }

        throw new CatalogCodeNotFoundException(sprintf(
            'GUID introuvable dans le catalogue EasyVista pour « %s »%s.',
            $path ?? $title,
            $this->database?->isAvailable() ? '' : ' (renseigner EASYVISTA_DATABASE_URL permet de le lire dans la base EasyVista)',
        ));
    }

    private function fromApi(string $title, ?string $path, ?string $code): ?CatalogRef
    {
        $cacheKey = 'calipso_guid_'.($this->client->isMock() ? 'mock_' : 'api_').md5(($code ?? '').'|'.($path ?? '').'|'.$title);
        /** @var array{0: string, 1: string} $found */
        $found = $this->cache->get($cacheKey, function (ItemInterface $item) use ($title, $path, $code): array {
            $ref = $this->client->findCatalogEntry($title, $path, $code);
            $item->expiresAfter(null === $ref ? 300 : 86400);

            return null === $ref ? ['', ''] : [$ref->guid, $ref->code];
        });

        return '' !== $found[0] ? new CatalogRef($found[0], $found[1]) : null;
    }

    /** @return array{titles: array<string, string>, paths: array<string, string>} */
    private function codes(): array
    {
        if (null === $this->codes) {
            $this->codes = ['titles' => [], 'paths' => []];
            if (is_file($this->codesFile)) {
                $data = json_decode((string) file_get_contents($this->codesFile), true);
                if (\is_array($data)) {
                    $this->codes['titles'] = (array) ($data['titles'] ?? []);
                    $this->codes['paths'] = (array) ($data['paths'] ?? []);
                }
            }
        }

        return $this->codes;
    }
}
