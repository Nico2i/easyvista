<?php

namespace App\EasyVista\Dto;

/**
 * Entrée du catalogue EasyVista à utiliser pour créer une demande (POST /requests) :
 * Catalog_Code si le service a un code, sinon Catalog_GUID (beaucoup de services n'ont pas de CODE).
 */
final class CatalogRef
{
    public function __construct(
        public readonly string $code = '',
        /** CATALOG_GUID au format attendu par l'API : {XXXXXXXX-XXXX-…} */
        public readonly string $guid = '',
    ) {
    }

    public static function fromGuid(string $guid): self
    {
        $guid = strtoupper(trim($guid, " \t{}"));

        return new self('', '' === $guid ? '' : '{'.$guid.'}');
    }

    public function isEmpty(): bool
    {
        return '' === $this->code && '' === $this->guid;
    }

    public function label(): string
    {
        return '' !== $this->code ? $this->code : $this->guid;
    }
}
