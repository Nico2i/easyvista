<?php

namespace App\Todo;

/** Action EasyVista en attente (AM_ACTION non terminée) que l'agent peut traiter. */
final class PendingAction
{
    /** Approbation (étape de validation : approuver ou refuser) */
    public const APPROVAL = 'approval';
    /** Action affectée à l'agent */
    public const MINE = 'mine';
    /** Action affectée à l'un de ses groupes, sans intervenant désigné */
    public const GROUP = 'group';

    public function __construct(
        public readonly string $id,
        public readonly string $kind,
        public readonly string $label,
        public readonly string $type,
        public readonly string $rfc,
        public readonly string $title,
        public readonly string $recipient,
        public readonly string $group,
        public readonly ?\DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $dueAt,
        /** Consigne de l'action (E_ACTION_TO_DO, à défaut DESCRIPTION) */
        public readonly string $toDo,
        /** Descriptif de la demande (SD_REQUEST.COMMENT) */
        public readonly string $requestText,
    ) {
    }

    public function isApproval(): bool
    {
        return self::APPROVAL === $this->kind;
    }

    public function isOverdue(): bool
    {
        return null !== $this->dueAt && $this->dueAt < new \DateTimeImmutable();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'label' => $this->label, 'type' => $this->type, 'rfc' => $this->rfc,
            'title' => $this->title, 'recipient' => $this->recipient, 'group' => $this->group,
            'createdAt' => $this->createdAt?->format(\DATE_ATOM), 'dueAt' => $this->dueAt?->format(\DATE_ATOM),
            'toDo' => $this->toDo, 'requestText' => $this->requestText,
        ];
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            (string) $a['id'], (string) $a['kind'], (string) $a['label'], (string) $a['type'], (string) $a['rfc'],
            (string) $a['title'], (string) $a['recipient'], (string) $a['group'],
            null !== ($a['createdAt'] ?? null) ? new \DateTimeImmutable($a['createdAt']) : null,
            null !== ($a['dueAt'] ?? null) ? new \DateTimeImmutable($a['dueAt']) : null,
            (string) $a['toDo'], (string) $a['requestText'],
        );
    }
}
