<?php

namespace App\Settings;

use Psr\Log\LoggerInterface;

/**
 * Réglages effectifs du portail : valeurs par défaut (fichiers config/calipso/*.yaml)
 * surchargées par ce qui a été modifié dans le back-office (base de données).
 *
 * Tout le portail lit ses réglages ici (voir config/services.yaml) : une modification
 * enregistrée dans le back-office s'applique dès la requête suivante, sans déploiement.
 */
class Settings
{
    /** Réglages fusionnés clé par clé avec leurs valeurs par défaut */
    private const MERGED = ['calipso.portail', 'calipso.easyvista'];

    /** @var array<string, array{value: mixed, updated_at: string, updated_by: string}>|null */
    private ?array $overrides = null;
    private ?string $storeError = null;

    /** @param array<string, mixed> $defaults valeurs par défaut, par nom de réglage (calipso.besoins…) */
    public function __construct(
        private readonly SettingsStore $store,
        private readonly array $defaults,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function get(string $name): mixed
    {
        if (!\array_key_exists($name, $this->defaults)) {
            throw new \InvalidArgumentException(sprintf('Réglage inconnu : %s', $name));
        }
        $default = $this->defaults[$name];
        $override = $this->overrides()[$name] ?? null;
        if (null === $override) {
            return $default;
        }

        // Réglages « objets » (portail, EasyVista) : les clés ajoutées depuis dans les fichiers restent disponibles.
        // Pas pour les listes ou les tables (rubriques, conseils…), où une suppression doit être respectée.
        if (\in_array($name, self::MERGED, true) && \is_array($default) && \is_array($override['value'])) {
            return array_replace($default, $override['value']);
        }

        return $override['value'];
    }

    public function default(string $name): mixed
    {
        return $this->defaults[$name] ?? null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->defaults);
    }

    /** @return array{updated_at: string, updated_by: string}|null dernière modification, si le réglage est surchargé */
    public function override(string $name): ?array
    {
        $o = $this->overrides()[$name] ?? null;

        return null === $o ? null : ['updated_at' => $o['updated_at'], 'updated_by' => $o['updated_by']];
    }

    public function save(string $name, mixed $value, string $author): void
    {
        if (!\array_key_exists($name, $this->defaults)) {
            throw new \InvalidArgumentException(sprintf('Réglage inconnu : %s', $name));
        }
        // Identique aux valeurs par défaut : on supprime plutôt la surcharge
        if (self::same($value, $this->defaults[$name])) {
            if (null !== ($this->overrides()[$name] ?? null)) {
                $this->store->reset($name, $author);
            }
        } else {
            $this->store->save($name, $value, $author);
        }
        $this->overrides = null;
    }

    public function reset(string $name, string $author): void
    {
        if (null !== ($this->overrides()[$name] ?? null)) {
            $this->store->reset($name, $author);
        }
        $this->overrides = null;
    }

    /**
     * Même contenu. L'ordre compte, y compris celui des clés : certains réglages sont testés
     * dans l'ordre (types d'actions, statuts) ou affichés dans l'ordre (rubriques, types d'accès).
     */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    private static function canonical(mixed $value): mixed
    {
        if (!\is_array($value)) {
            // null (variable d'environnement vide) et "" (champ vide du formulaire) sont équivalents
            return null === $value ? '' : (\is_int($value) || \is_float($value) ? (string) $value : $value);
        }

        return array_map(self::canonical(...), $value);
    }

    /** La base est-elle joignable ? (sinon le portail tourne sur les valeurs par défaut) */
    public function storeError(): ?string
    {
        $this->overrides();

        return $this->storeError;
    }

    /** @return array<string, array{value: mixed, updated_at: string, updated_by: string}> */
    private function overrides(): array
    {
        if (null === $this->overrides) {
            try {
                $this->overrides = $this->store->all();
                $this->storeError = null;
            } catch (\Throwable $e) {
                // Base indisponible ou tables absentes : le portail continue avec les valeurs par défaut
                $this->logger->error('Réglages du back-office illisibles, valeurs par défaut utilisées : {message}', ['message' => $e->getMessage()]);
                $this->storeError = SettingsStore::explain($e);
                $this->overrides = [];
            }
        }

        return $this->overrides;
    }
}
