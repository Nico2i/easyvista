<?php

namespace App\Questionnaire;

use App\Catalog\Model\ServiceItem;
use App\Questionnaire\Model\Questionnaire;

/** Fournit le questionnaire EasyVista d'un service du catalogue (null : formulaire générique). */
interface QuestionnaireProviderInterface
{
    public function forService(ServiceItem $service): ?Questionnaire;

    /** Source utilisée, pour le diagnostic (« base EasyVista », « démonstration », « désactivé »). */
    public function source(): string;
}
