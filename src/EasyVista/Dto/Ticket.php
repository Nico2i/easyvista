<?php

namespace App\EasyVista\Dto;

/** Incident ou demande lu dans EasyVista (GET /requests). */
final class Ticket
{
    public const STATUS_WAIT = 'wait';
    public const STATUS_RUNNING = 'run';
    public const STATUS_DONE = 'ok';

    public function __construct(
        public readonly string $number,
        /** Sujet d'incident ou service du catalogue (dernier élément de SD_CATALOG_PATH) */
        public readonly string $label,
        public readonly ?\DateTimeImmutable $submittedAt,
        public readonly string $statusLabel,
        /** STATUS_WAIT, STATUS_RUNNING ou STATUS_DONE */
        public readonly string $status,
        public readonly ?\DateTimeImmutable $closedAt = null,
        public readonly string $catalogPath = '',
        public readonly string $recipientName = '',
        /** Descriptif saisi à la création (SD_REQUEST.COMMENT), en texte brut */
        public readonly string $comment = '',
    ) {
    }

    /** Les numéros EasyVista commencent par I pour un incident, S pour une demande de service. */
    public function isIncident(): bool
    {
        return str_starts_with(strtoupper($this->number), 'I');
    }

    public function isOpen(): bool
    {
        return self::STATUS_DONE !== $this->status;
    }

    /** Copie complétée (sujet et descriptif obtenus par des appels complémentaires). */
    public function with(?string $label = null, ?string $catalogPath = null, ?string $comment = null): self
    {
        return new self(
            $this->number,
            $label ?? $this->label,
            $this->submittedAt,
            $this->statusLabel,
            $this->status,
            $this->closedAt,
            $catalogPath ?? $this->catalogPath,
            $this->recipientName,
            $comment ?? $this->comment,
        );
    }
}
