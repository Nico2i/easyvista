<?php

namespace App\Security;

use App\EasyVista\Dto\Employee;
use Symfony\Component\Security\Core\User\UserInterface;

/** Agent connecté au portail. */
final class PortalUser implements UserInterface
{
    public function __construct(
        public readonly Employee $employee,
        /** Accès au back-office (calculé à l'ouverture de session, voir AdminChecker) */
        public readonly bool $admin = false,
    ) {
    }

    /** @return array{employee: Employee, admin: bool} */
    public function __serialize(): array
    {
        return ['employee' => $this->employee, 'admin' => $this->admin];
    }

    /**
     * Sessions ouvertes avant l'ajout du back-office : l'agent n'avait pas de champ « admin ».
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->employee = $data['employee'];
        $this->admin = (bool) ($data['admin'] ?? false);
    }

    public function getUserIdentifier(): string
    {
        return '' !== $this->employee->login ? $this->employee->login : $this->employee->id;
    }

    public function getRoles(): array
    {
        return $this->admin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
    }

    /** Aucun secret n'est conservé : méthode vide, à supprimer avec Symfony 8. */
    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }

    public function name(): string
    {
        return $this->employee->name;
    }

    public function firstName(): string
    {
        return $this->employee->firstName();
    }

    public function initials(): string
    {
        return $this->employee->initials();
    }
}
