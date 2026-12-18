<?php

namespace App\Service;

use App\EasyVista\EasyVistaClientInterface;
use App\EasyVista\Exception\EasyVistaException;
use App\Security\PortalUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Compteurs affichés dans l'en-tête et le panneau « Mon activité ».
 * Mis en cache 2 minutes par agent ; null si EasyVista ne répond pas.
 */
class Counters
{
    /** @var array{open: int, problems: int, approvals: ?int, actions: ?int, groupActions: ?int}|null */
    private ?array $memo = null;

    public function __construct(
        private readonly EasyVistaClientInterface $easyVista,
        private readonly Security $security,
        private readonly CacheInterface $cache,
        private readonly ?\App\Todo\ActionRepository $actions = null,
    ) {
    }

    /** @return array{open: int, problems: int, approvals: ?int, actions: ?int, groupActions: ?int}|null */
    public function get(): ?array
    {
        $user = $this->security->getUser();
        if (!$user instanceof PortalUser) {
            return null;
        }
        if (null !== $this->memo) {
            return $this->memo;
        }

        try {
            $key = 'calipso_counters_'.($this->easyVista->isMock() ? 'mock_' : 'api_').md5($user->getUserIdentifier());

            return $this->memo = $this->cache->get($key, function (ItemInterface $item) use ($user): array {
                $item->expiresAfter(120);
                $open = array_filter($this->easyVista->listTickets($user->employee), static fn ($t) => $t->isOpen());
                // Approbations et actions : lues dans la base EasyVista (null : inconnues)
                $todo = null;
                if ($this->actions?->isAvailable()) {
                    try {
                        $todo = array_count_values(array_map(static fn ($a) => $a->kind, $this->actions->pendingFor($user->employee)));
                    } catch (\RuntimeException) {
                    }
                }

                return [
                    'open' => \count($open),
                    'problems' => \count(array_filter($open, static fn ($t) => $t->isIncident())),
                    'approvals' => null !== $todo ? ($todo[\App\Todo\PendingAction::APPROVAL] ?? 0) : null,
                    'actions' => null !== $todo ? ($todo[\App\Todo\PendingAction::MINE] ?? 0) : null,
                    'groupActions' => null !== $todo ? ($todo[\App\Todo\PendingAction::GROUP] ?? 0) : null,
                ];
            });
        } catch (EasyVistaException) {
            return null;
        }
    }

    /** À appeler après un envoi pour que les compteurs se mettent à jour. */
    public function reset(PortalUser $user): void
    {
        $this->memo = null;
        $this->cache->delete('calipso_counters_'.($this->easyVista->isMock() ? 'mock_' : 'api_').md5($user->getUserIdentifier()));
    }
}
