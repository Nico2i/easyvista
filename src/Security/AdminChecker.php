<?php

namespace App\Security;

use App\EasyVista\Dto\Employee;
use App\EasyVista\EasyVistaClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Qui peut ouvrir le back-office (/admin) :
 *  - les membres du groupe EasyVista CALIPSO_ADMIN_GROUP ;
 *  - les logins de secours de CALIPSO_ADMINS (si EasyVista ne répond pas, ou avant de créer le groupe).
 * Le résultat est calculé à l'ouverture de session.
 */
class AdminChecker
{
    public function __construct(
        private readonly EasyVistaClientInterface $easyVista,
        private readonly LoggerInterface $logger,
        private readonly string $adminGroup = '',
        private readonly string $adminLogins = '',
    ) {
    }

    public function isAdmin(Employee $employee): bool
    {
        $logins = array_filter(array_map('trim', explode(',', $this->adminLogins)));
        foreach ($logins as $login) {
            if ('' !== $employee->login && 0 === strcasecmp($login, $employee->login)) {
                return true;
            }
        }
        if ('' === trim($this->adminGroup)) {
            return false;
        }

        try {
            return $this->easyVista->isMemberOfGroup($employee, $this->adminGroup);
        } catch (\Throwable $e) {
            $this->logger->warning('Vérification du groupe administrateur impossible : {message}', ['message' => $e->getMessage()]);

            return false;
        }
    }

    public function adminGroup(): string
    {
        return $this->adminGroup;
    }
}
