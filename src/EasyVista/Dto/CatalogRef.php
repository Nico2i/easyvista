<?php

namespace App\EasyVista\Dto;

/**
 * Entrée du catalogue EasyVista (service ou sujet d'incident) à utiliser pour créer une demande.
 * POST /requests reçoit uniquement Catalog_GUID : EasyVista ne retrouve pas l'entrée par Catalog_Code.
 * Le code n'est gardé que pour l'affichage et les journaux.
 */
final class CatalogRef
{
    /** CATALOG_GUID au format {XXXXXXXX-XXXX-…} */
    public readonly string $guid;

    public function __construct(string $guid = '', public readonly string $code = '')
    {
        $this->guid = self::normalize($guid);
    }

    public static function normalize(string $guid): string
    {
        $guid = strtoupper(trim($guid, " \t\r\n{}"));

        return '' === $guid ? '' : '{'.$guid.'}';
    }

    /** Vrai pour une valeur au format GUID (avec ou sans accolades). */
    public static function looksLikeGuid(string $value): bool
    {
        return 1 === preg_match('/^\{?[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}\}?$/i', trim($value));
    }

    public function hasGuid(): bool
    {
        return '' !== $this->guid;
    }

    public function label(): string
    {
        return '' !== $this->code ? sprintf('%s (code %s)', $this->guid, $this->code) : $this->guid;
    }
}
