<?php

namespace App\Questionnaire;

use App\Catalog\Model\ServiceItem;
use App\EasyVista\EasyVistaClientInterface;
use App\EasyVista\EasyVistaDatabase;
use App\Questionnaire\Model\Questionnaire;

/**
 * Source des questionnaires :
 *  - base EasyVista si EASYVISTA_DATABASE_URL est renseignée ;
 *  - sinon, en démonstration, le questionnaire d'exemple ;
 *  - sinon, aucun (formulaire générique).
 */
final class QuestionnaireProviderFactory
{
    public function __construct(
        private readonly EasyVistaDatabase $db,
        private readonly EasyVistaClientInterface $easyVista,
        private readonly DatabaseQuestionnaireProvider $database,
        private readonly DemoQuestionnaireProvider $demo,
    ) {
    }

    public function create(): QuestionnaireProviderInterface
    {
        if ($this->db->isConfigured()) {
            return $this->database;
        }
        if ($this->easyVista->isMock()) {
            return $this->demo;
        }

        return new class implements QuestionnaireProviderInterface {
            public function forService(ServiceItem $service): ?Questionnaire
            {
                return null;
            }

            public function source(): string
            {
                return 'désactivé (EASYVISTA_DATABASE_URL vide)';
            }
        };
    }
}
