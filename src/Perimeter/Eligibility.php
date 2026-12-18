<?php

namespace App\Perimeter;

use App\Catalog\Model\AccessResource;
use App\Security\PortalUser;
use App\Service\Beneficiary;
use App\Text\TextNormalizer;

/**
 * Qui peut demander quoi.
 *
 *  - Seules les demandes de service rangées sous le chemin « chemin_demandes » du catalogue EasyVista
 *    (ex. Demande de service/DSI) sont proposées, quand la base EasyVista est lue.
 *  - Périmètres d'EasyVista (entité, localisation) de chaque demande de service, appliqués au BÉNÉFICIAIRE :
 *    l'entrée est proposée si l'entité (ou la localisation) du bénéficiaire est l'une de celles du périmètre ou en
 *    dépend. Sans périmètre, l'entrée est ouverte à tous. Entité ET localisation si les deux sont renseignées.
 *  - Demandes réservées à des fonctions d'encadrement (réglage « services_reserves »), appliquées au DEMANDEUR.
 *
 * Sans base EasyVista (EASYVISTA_DATABASE_URL vide), les périmètres ne sont pas appliqués et les demandes
 * réservées ne sont pas proposées (la fonction de l'agent ne peut pas être vérifiée).
 *
 * Les demandes sont créées par le compte de l'API : EasyVista n'applique pas ces règles, Calipso les vérifie
 * pour l'affichage ET à l'envoi.
 */
class Eligibility
{
    public const FUNCTIONS = [
        'chef_unite' => 'chef·fe d\'unité',
        'chef_service' => 'chef·fe de service',
        'sous_directeur' => 'sous-directeur·rice',
        'directeur_adjoint' => 'directeur·rice adjoint·e',
        'directeur' => 'directeur·rice',
        'directeur_general' => 'directeur·rice général·e',
    ];

    /** @var array<string, ?AgentScope> situations déjà lues pendant la requête */
    private array $scopes = [];

    /** @param array<string, mixed> $easyvistaOptions */
    public function __construct(
        private readonly PerimeterRepository $repository,
        private readonly array $easyvistaOptions,
    ) {
    }

    public function perimetersEnabled(): bool
    {
        return (bool) ($this->easyvistaOptions['perimetres'] ?? true) && $this->repository->isAvailable();
    }

    public function scopeOf(PortalUser $user): ?AgentScope
    {
        $id = $user->employee->id;

        return \array_key_exists('id:'.$id, $this->scopes)
            ? $this->scopes['id:'.$id]
            : $this->scopes['id:'.$id] = $this->repository->agentById($id, $this->functionColumns());
    }

    public function scopeOfEmail(string $email): ?AgentScope
    {
        $k = 'mail:'.mb_strtolower(trim($email));

        return \array_key_exists($k, $this->scopes)
            ? $this->scopes[$k]
            : $this->scopes[$k] = $this->repository->agentByEmail($email, $this->functionColumns());
    }

    /** Chemin du catalogue des demandes gérées par Calipso (vide : tout le catalogue) */
    public function catalogPath(): string
    {
        return trim((string) ($this->easyvistaOptions['chemin_demandes'] ?? ''), ' /');
    }

    /**
     * La demande est-elle rangée sous le chemin géré par Calipso ? Sans base EasyVista (ou base illisible),
     * le contrôle n'est pas fait : le catalogue de Calipso (data/catalogue.json) est alors seul juge.
     */
    public function inCatalog(string $title): bool
    {
        if ('Demande générique' === $title || '' === $this->catalogPath() || !$this->repository->isAvailable()) {
            return true;
        }
        $entries = $this->entries();

        return [] === $entries || isset($entries[TextNormalizer::key($title)]);
    }

    /** L'agent connecté peut-il faire cette demande pour lui-même ? (listes, catalogue, orientation) */
    public function allows(PortalUser $user, string $title, ?string $resourceName = null): bool
    {
        if ('Demande générique' === $title) {
            return true;
        }
        if (!$this->inCatalog($title)) {
            return false;
        }
        $scope = null;
        $reserved = $this->reservedFor($title, $resourceName);
        if ([] !== $reserved) {
            $scope = $this->scopeOf($user);
            if (null === $scope || !$scope->hasAnyFunction($reserved)) {
                return false;
            }
        }
        if (!$this->isRestricted($title)) {
            return true;
        }

        return $this->inPerimeter($scope ?? $this->scopeOf($user), $title);
    }

    public function allowsAccess(PortalUser $user, AccessResource $resource, int $action): bool
    {
        return $this->allows($user, $resource->serviceTitle($action), $resource->name);
    }

    /**
     * Contrôle à l'envoi : fonction du demandeur, périmètre du bénéficiaire.
     *
     * @throws \InvalidArgumentException message affiché à l'agent
     */
    public function assertCanRequest(PortalUser $user, string $title, Beneficiary $for, ?string $resourceName = null): void
    {
        if ('Demande générique' === $title) {
            return;
        }
        if (!$this->inCatalog($title)) {
            throw new \InvalidArgumentException(sprintf('Cette demande ne fait pas partie des demandes gérées par Calipso (%s).', $this->catalogPath()));
        }
        $reserved = $this->reservedFor($title, $resourceName);
        if ([] !== $reserved) {
            $scope = $this->scopeOf($user);
            if (null === $scope || !$scope->hasAnyFunction($reserved)) {
                throw new \InvalidArgumentException(sprintf('Cette demande est réservée aux %s.', $this->functionsLabel($reserved)));
            }
        }
        if (!$this->isRestricted($title)) {
            return;
        }
        if ($for->isSelf) {
            if (!$this->inPerimeter($this->scopeOf($user), $title)) {
                throw new \InvalidArgumentException('Cette demande n\'est pas proposée pour votre entité ou votre site.');
            }

            return;
        }
        if ('' === $for->email) {
            throw new \InvalidArgumentException('Cette demande dépend de l\'entité de la personne concernée : choisissez votre collègue dans la liste proposée pour que son adresse soit connue.');
        }
        $scope = $this->scopeOfEmail($for->email);
        if (null === $scope) {
            throw new \InvalidArgumentException(sprintf('%s est introuvable dans EasyVista : impossible de vérifier que cette demande est proposée pour son entité.', $for->name));
        }
        if (!$this->inPerimeter($scope, $title)) {
            throw new \InvalidArgumentException(sprintf('Cette demande n\'est pas proposée pour l\'entité ou le site de %s%s.', $for->name, '' !== $scope->departmentLabel ? ' ('.$scope->departmentLabel.')' : ''));
        }
    }

    /**
     * Fonctions autorisées pour cette demande (vide = pas de réserve) : intitulé exact du service ou, pour un accès,
     * nom de la ressource (toutes ses actions).
     *
     * @return list<string>
     */
    public function reservedFor(string $title, ?string $resourceName = null): array
    {
        $keys = array_filter([TextNormalizer::key($title), null !== $resourceName ? TextNormalizer::key($resourceName) : null]);
        $functions = [];
        foreach ((array) ($this->easyvistaOptions['services_reserves'] ?? []) as $rule) {
            if (!\is_array($rule)) {
                continue;
            }
            foreach ((array) ($rule['services'] ?? []) as $service) {
                if (\in_array(TextNormalizer::key((string) $service), $keys, true)) {
                    $functions = array_merge($functions, array_map('strval', (array) ($rule['fonctions'] ?? [])));
                }
            }
        }

        return array_values(array_unique(array_map('trim', $functions)));
    }

    /** @param list<string> $keys */
    public function functionsLabel(array $keys): string
    {
        $labels = array_map(static fn (string $k) => self::FUNCTIONS[$k] ?? $k, $keys);
        if (\count($labels) < 2) {
            return implode('', $labels);
        }
        $last = array_pop($labels);

        return implode(', ', $labels).' et '.$last;
    }

    /** L'intitulé correspond-il à des entrées du catalogue qui ont toutes un périmètre ? */
    private function isRestricted(string $title): bool
    {
        if (!$this->perimetersEnabled()) {
            return false;
        }
        $entries = $this->entries()[TextNormalizer::key($title)] ?? [];
        if ([] === $entries) {
            // Intitulé inconnu de la base : rien à vérifier (EasyVista refusera s'il n'existe pas)
            return false;
        }
        foreach ($entries as $e) {
            if ([] === $e['d'] && [] === $e['l']) {
                return false;
            }
        }

        return true;
    }

    private function inPerimeter(?AgentScope $scope, string $title): bool
    {
        if (null === $scope) {
            return false;
        }
        foreach ($this->entries()[TextNormalizer::key($title)] ?? [] as $e) {
            if (self::within($scope->departmentLft, $e['d']) && self::within($scope->locationLft, $e['l'])) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{0: int, 1: int}> $intervals vide = pas de condition */
    private static function within(?int $lft, array $intervals): bool
    {
        if ([] === $intervals) {
            return true;
        }
        if (null === $lft) {
            return false;
        }
        foreach ($intervals as [$min, $max]) {
            if ($lft >= $min && $lft <= $max) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, list<array{d: list<array{0: int, 1: int}>, l: list<array{0: int, 1: int}>}>> */
    private function entries(): array
    {
        return $this->repository->catalogPerimeters($this->catalogPath());
    }

    /** @return array<string, string> */
    private function functionColumns(): array
    {
        $columns = (array) ($this->easyvistaOptions['fonctions'] ?? []);

        return array_filter(array_map('strval', $columns), static fn (string $c) => '' !== trim($c));
    }
}
