<?php

namespace App\Admin;

use App\Catalog\Catalog;
use App\Settings\Settings;

/**
 * Formulaires du back-office : valeurs à afficher, lecture du formulaire envoyé,
 * validation et regroupement par réglage avant enregistrement.
 */
class SettingsForm
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Catalog $catalog,
    ) {
    }

    /**
     * Valeurs actuelles des champs d'une page, prêtes à afficher.
     *
     * @return array<string, mixed>
     */
    public function values(string $page): array
    {
        $values = [];
        foreach ($this->fields($page) as $field) {
            $param = $this->settings->get($field['param']);
            $raw = null === ($field['key'] ?? null) ? $param : ($param[$field['key']] ?? null);
            $values[$field['id']] = $this->toForm($field, $raw);
        }

        return $values;
    }

    /**
     * Lit et valide le formulaire envoyé.
     *
     * @param array<string, mixed> $submitted contenu de « f » dans la requête
     *
     * @return array{params: array<string, mixed>, errors: array<string, list<string>>, warnings: list<string>, values: array<string, mixed>}
     */
    public function handle(string $page, array $submitted): array
    {
        $parsed = [];
        $errors = [];
        foreach ($this->fields($page) as $field) {
            [$value, $fieldErrors] = $this->parse($field, $submitted[$field['id']] ?? null);
            $parsed[$field['id']] = $value;
            if ($fieldErrors) {
                $errors[$field['id']] = $fieldErrors;
            }
        }

        // Contrôles entre champs : tuiles de l'accueil = rubriques existantes
        foreach ($this->fields($page) as $field) {
            if (isset($field['keysOf'], $parsed[$field['keysOf']]) && \is_array($parsed[$field['id']])) {
                $unknown = array_diff($parsed[$field['id']], array_keys($parsed[$field['keysOf']]));
                if ($unknown) {
                    $errors[$field['id']][] = 'Rubrique(s) inconnue(s) : '.implode(', ', $unknown).'.';
                }
            }
        }

        // Regroupement par réglage : un champ remplace un réglage entier ou une de ses clés
        $params = [];
        foreach ($this->fields($page) as $field) {
            $name = $field['param'];
            if (null === ($field['key'] ?? null)) {
                $params[$name] = $parsed[$field['id']];
            } else {
                $params[$name] ??= (array) $this->settings->get($name);
                $params[$name][$field['key']] = $parsed[$field['id']];
            }
        }

        $values = [];
        foreach ($this->fields($page) as $field) {
            $values[$field['id']] = $this->toForm($field, $parsed[$field['id']]);
        }

        return ['params' => $params, 'errors' => $errors, 'warnings' => $this->warnings($page, $parsed), 'values' => $values];
    }

    /** @return list<array<string, mixed>> */
    public function fields(string $page): array
    {
        $fields = [];
        foreach (SettingsSchema::pages()[$page]['sections'] ?? [] as $section) {
            foreach ($section['fields'] as $field) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * Cibles connues du catalogue, pour l'aide à la saisie du dictionnaire de besoins.
     *
     * @return list<array{ref: string, label: string, kind: string}>
     */
    public function targets(): array
    {
        $targets = [];
        foreach ($this->catalog->incidents() as $i) {
            $targets[] = ['ref' => 'i:'.$i->name, 'label' => $i->humanPath(), 'kind' => 'Incident'];
        }
        foreach ($this->catalog->services() as $s) {
            $targets[] = ['ref' => 's:'.$s->title, 'label' => $this->catalog->family($s->family)['libelle'] ?? '', 'kind' => 'Service'];
        }
        foreach ($this->catalog->families() as $key => $f) {
            $targets[] = ['ref' => 'f:'.$key, 'label' => $f['libelle'], 'kind' => 'Rubrique'];
        }
        foreach ($this->catalog->accessTypes() as $key => $label) {
            $targets[] = ['ref' => 'a:'.$key, 'label' => $label, 'kind' => 'Accès'];
        }

        return $targets;
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $field */
    private function toForm(array $field, mixed $raw): mixed
    {
        return match ($field['type']) {
            // « mot entier » : stocké avec une espace finale, affiché avec un $ visible
            'csv' => implode(', ', array_map(static fn ($v) => ($field['wordEnd'] ?? false) && str_ends_with((string) $v, ' ') ? rtrim((string) $v).'$' : (string) $v, (array) $raw)),
            'lines' => implode("\n", array_map('strval', (array) $raw)),
            'bool' => (bool) $raw,
            'int' => null === $raw || '' === $raw ? '' : (string) $raw,
            'table' => array_map(fn ($row) => $this->rowToForm($field, (array) $row), array_values((array) $raw)),
            'keyed' => $this->keyedToForm($field, (array) $raw),
            default => (string) ($raw ?? ''),
        };
    }

    /** @param array<string, mixed> $field */
    private function keyedToForm(array $field, array $raw): array
    {
        $rows = [];
        foreach ($raw as $key => $value) {
            $row = ($field['scalar'] ?? false) ? ['_value' => $value] : (array) $value;
            $rows[] = $this->rowToForm($field, ['_key' => $key] + $row);
        }

        return $rows;
    }

    /** @param array<string, mixed> $field */
    private function rowToForm(array $field, array $row): array
    {
        $out = [];
        foreach ($field['columns'] as $col) {
            $out[$col['key']] = $this->toForm($col, $row[$col['key']] ?? null);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $field
     *
     * @return array{0: mixed, 1: list<string>}
     */
    private function parse(array $field, mixed $raw, string $label = ''): array
    {
        $label = $label ?: (string) ($field['label'] ?? '');
        $errors = [];
        $optional = (bool) ($field['optional'] ?? false);

        switch ($field['type']) {
            case 'table':
            case 'keyed':
                return $this->parseRows($field, \is_array($raw) ? $raw : []);

            case 'bool':
                return [\in_array($raw, ['1', 1, true, 'on'], true), []];

            case 'int':
                $raw = trim((string) $raw);
                if ('' === $raw) {
                    return [$optional ? null : 0, $optional ? [] : [$label.' : nombre attendu.']];
                }
                if (!preg_match('/^-?\d+$/', $raw)) {
                    return [0, [$label.' : nombre entier attendu.']];
                }
                $value = (int) $raw;
                if (isset($field['min']) && $value < $field['min']) {
                    $errors[] = sprintf('%s : minimum %d.', $label, $field['min']);
                }
                if (isset($field['max']) && $value > $field['max']) {
                    $errors[] = sprintf('%s : maximum %d.', $label, $field['max']);
                }

                return [$value, $errors];

            case 'csv':
                $value = array_values(array_filter(array_map('trim', explode(',', (string) $raw)), static fn ($v) => '' !== $v));
                if ($field['wordEnd'] ?? false) {
                    $value = array_map(static fn (string $v) => str_ends_with($v, '$') ? rtrim(substr($v, 0, -1)).' ' : $v, $value);
                }
                if (!$value && ($field['required'] ?? false)) {
                    $errors[] = $label.' : au moins une valeur.';
                }
                // Valeurs limitées à une liste (ex. clés de fonctions)
                if (isset($field['choices']) && $unknown = array_diff($value, $field['choices'])) {
                    $errors[] = sprintf('%s : valeur inconnue « %s » (attendu : %s).', $label, implode(', ', $unknown), implode(', ', $field['choices']));
                }

                return [$value, $errors];

            case 'lines':
                $value = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $raw) ?: []), static fn ($v) => '' !== $v));
                if (!$value && ($field['required'] ?? false)) {
                    $errors[] = $label.' : au moins une ligne.';
                }

                return [$value, $errors];

            case 'words':
                return [trim(preg_replace('/\s+/', ' ', (string) $raw) ?? ''), []];

            case 'json':
                $value = trim((string) $raw);
                if ('' === $value) {
                    return ['', ($field['required'] ?? false) ? [$label.' : valeur obligatoire.'] : []];
                }
                $decoded = json_decode($value, true);
                if (!\is_array($decoded) || [] === $decoded) {
                    return [$value, [$label.' : JSON invalide (attendu : un objet, par exemple {"end_action": {"Description": "{commentaire}"}}).']];
                }

                return [$value, []];

            case 'regex':
                $value = trim((string) $raw);
                if ('' === $value) {
                    return ['', $optional ? [] : [$label.' : expression obligatoire.']];
                }
                set_error_handler(static fn () => true);
                $valid = false !== @preg_match('/'.str_replace('/', '\/', $value).'/u', '');
                restore_error_handler();
                // Les expressions sont utilisées telles quelles, entre « / » : un « / » non échappé les casserait
                if (!$valid || preg_match('#(?<!\\\\)/#', $value)) {
                    $errors[] = $label.' : expression régulière invalide.';
                }

                return [$value, $errors];

            case 'url':
                $value = trim((string) $raw);
                if ('' !== $value && !preg_match('#^https?://#i', $value)) {
                    $errors[] = $label.' : adresse commençant par http:// ou https:// attendue.';
                }

                return [$value, $errors];

            case 'select':
                $value = (string) $raw;
                if (!\array_key_exists($value, $field['options'])) {
                    $errors[] = $label.' : choix invalide.';
                }

                return [$value, $errors];

            default:
                $value = trim((string) $raw);
                if ('' === $value && ($field['required'] ?? false)) {
                    $errors[] = $label.' : obligatoire.';
                }
                if ('' !== $value && isset($field['pattern']) && !preg_match('/'.$field['pattern'].'/', $value)) {
                    $errors[] = $label.' : lettres minuscules, chiffres et « _ » uniquement.';
                }

                return [$value, $errors];
        }
    }

    /**
     * @param array<string, mixed> $field
     *
     * @return array{0: array<mixed>, 1: list<string>}
     */
    private function parseRows(array $field, array $rows): array
    {
        $out = [];
        $errors = [];
        $n = 0;
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            // Ligne entièrement vide (ajoutée puis non remplie) : ignorée
            if ('' === trim(implode('', array_map(static fn ($v) => \is_array($v) ? '' : (string) $v, $row)))) {
                continue;
            }
            ++$n;
            $parsed = [];
            foreach ($field['columns'] as $col) {
                [$value, $colErrors] = $this->parse($col, $row[$col['key']] ?? null, sprintf('%s, ligne %d, « %s »', $field['label'], $n, $col['label']));
                array_push($errors, ...$colErrors);
                if (null === $value && ($col['optional'] ?? false)) {
                    continue;
                }
                if ('' === $value && ($col['optional'] ?? false) && 'keyed' === $field['type']) {
                    continue;
                }
                $parsed[$col['key']] = $value;
            }

            if ('keyed' === $field['type']) {
                $key = (string) ($parsed['_key'] ?? '');
                unset($parsed['_key']);
                if (isset($out[$key])) {
                    $errors[] = sprintf('%s : la clé « %s » apparaît deux fois.', $field['label'], $key);
                }
                $out[$key] = ($field['scalar'] ?? false) ? ($parsed['_value'] ?? '') : $parsed;
            } else {
                $out[] = $parsed;
            }
        }

        foreach ($field['fixedKeys'] ?? [] as $key) {
            if (!\array_key_exists($key, $out)) {
                $errors[] = sprintf('%s : la ligne « %s » est obligatoire.', $field['label'], $key);
            }
        }

        return [$out, $errors];
    }

    /**
     * Avertissements non bloquants : cibles du dictionnaire ou services absents du catalogue.
     *
     * @param array<string, mixed> $parsed
     *
     * @return list<string>
     */
    private function warnings(string $page, array $parsed): array
    {
        $warnings = [];
        $families = \is_array($parsed['rubriques'] ?? null) ? $parsed['rubriques'] : $this->catalog->families();
        $types = \is_array($parsed['types_acces'] ?? null) ? $parsed['types_acces'] : $this->catalog->accessTypes();

        foreach ($this->fields($page) as $field) {
            if ('table' === $field['type']) {
                foreach ($field['columns'] as $col) {
                    if (!($col['targets'] ?? false)) {
                        continue;
                    }
                    $unknown = [];
                    foreach ((array) $parsed[$field['id']] as $row) {
                        foreach ((array) ($row[$col['key']] ?? []) as $ref) {
                            $parts = explode(':', (string) $ref, 2);
                            $ok = match ($parts[0]) {
                                'i' => null !== $this->catalog->incidentByName($parts[1] ?? ''),
                                's' => null !== $this->catalog->service($parts[1] ?? ''),
                                'f' => isset($families[$parts[1] ?? '']),
                                'a' => isset($types[$parts[1] ?? '']),
                                default => false,
                            };
                            if (!$ok) {
                                $unknown[] = $ref;
                            }
                        }
                    }
                    if ($unknown) {
                        $warnings[] = sprintf('%d cible(s) introuvable(s) dans le catalogue, ignorée(s) par l\'orientation : %s', \count($unknown), implode(' · ', \array_slice(array_unique($unknown), 0, 8)).(\count($unknown) > 8 ? '…' : ''));
                    }
                }
            }
            if (($field['services'] ?? false) && \is_array($parsed[$field['id']])) {
                $unknown = array_filter($parsed[$field['id']], fn ($t) => null === $this->catalog->service($t));
                if ($unknown) {
                    $warnings[] = 'Services introuvables, non affichés : '.implode(' · ', $unknown);
                }
            }
        }

        return $warnings;
    }
}
