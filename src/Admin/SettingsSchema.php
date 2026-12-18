<?php

namespace App\Admin;

use App\Twig\CalipsoExtension;

/**
 * Description des pages du back-office : quels réglages, sous quelle forme, avec quelle aide.
 *
 * Types de champ :
 *  - text, textarea, int, bool, url, regex, select (options) ;
 *  - csv : liste séparée par des virgules ; lines : une valeur par ligne ;
 *  - table : liste de lignes à colonnes (ex. dictionnaire de besoins) ;
 *  - keyed : tableau associatif (première colonne = clé) ; avec « scalar », la valeur est la seule colonne.
 *
 * Un champ porte sur un réglage entier (param) ou sur une clé de ce réglage (param + key).
 */
final class SettingsSchema
{
    public const INCIDENT_FAMILIES = ['log' => 'Logiciel', 'eqp' => 'Équipement de proximité', 'eqc' => 'Équipement central', 'acc' => 'Accès', 'cyb' => 'Cybersécurité', 'autre' => 'Autre'];

    /** @return array<string, array{title: string, intro: string, sections: list<array{title: string, help?: string, fields: list<array<string, mixed>>}>}> */
    public static function pages(): array
    {
        $icons = array_combine(CalipsoExtension::ICON_NAMES, CalipsoExtension::ICON_NAMES);

        return [
            'orientation' => [
                'title' => 'Orientation des besoins',
                'intro' => 'Comment Calipso comprend les phrases des agents et les oriente vers un sujet d\'incident, un service, une rubrique ou un parcours d\'accès.',
                'sections' => [
                    [
                        'title' => 'Dictionnaire de besoins',
                        'help' => 'Chaque groupe associe des formulations d\'agents à des cibles du catalogue. C\'est la partie à enrichir en priorité, à partir des intitulés de vos tickets réels.',
                        'fields' => [[
                            'id' => 'besoins', 'param' => 'calipso.besoins', 'type' => 'table', 'label' => 'Groupes de formulations',
                            'columns' => [
                                ['key' => 'mots', 'label' => 'Mots reconnus', 'type' => 'csv', 'wordEnd' => true, 'help' => 'Débuts de mots, sans accents, séparés par des virgules (ex. imprim, photocop). Terminez par $ pour un mot entier : son$ ne reconnaît pas « sonne ».', 'required' => true],
                                ['key' => 'cibles', 'label' => 'Cibles, par ordre de pertinence', 'type' => 'lines', 'help' => 'Une par ligne : i:Sujet d\'incident, s:Intitulé du service, f:rubrique, a:type d\'accès.', 'required' => true, 'targets' => true],
                                ['key' => 'bonus', 'label' => 'Bonus', 'type' => 'int', 'help' => 'Facultatif : renforce ce groupe (ex. 10 pour la cybersécurité).', 'optional' => true, 'width' => 'narrow'],
                            ],
                        ]],
                    ],
                    [
                        'title' => 'Ton de la phrase',
                        'help' => 'Expressions régulières testées sur la phrase en minuscules et sans accents.',
                        'fields' => [
                            ['id' => 'ton_probleme', 'param' => 'calipso.ton_probleme', 'type' => 'regex', 'label' => '« Ça ne fonctionne plus »', 'help' => 'Si la phrase correspond, les signalements passent en tête.'],
                            ['id' => 'ton_besoin', 'param' => 'calipso.ton_besoin', 'type' => 'regex', 'label' => '« J\'ai un nouveau besoin »', 'help' => 'Si la phrase correspond, les demandes passent en tête. Ambiguë : l\'agent choisit.'],
                        ],
                    ],
                    [
                        'title' => 'Mots ignorés',
                        'fields' => [
                            ['id' => 'mots_vides', 'param' => 'calipso.mots_vides', 'type' => 'words', 'label' => 'Mots vides', 'help' => 'Séparés par des espaces : ignorés lors de la comparaison avec les libellés du catalogue.'],
                            ['id' => 'mots_generiques', 'param' => 'calipso.mots_generiques', 'type' => 'csv', 'label' => 'Mots trop génériques', 'help' => 'Ne permettent pas de départager des libellés (accès, dossier, application…).'],
                        ],
                    ],
                    [
                        'title' => 'Exemples et phrases de test',
                        'fields' => [
                            ['id' => 'exemples', 'param' => 'calipso.exemples', 'type' => 'lines', 'label' => 'Exemples sous la barre de recherche', 'help' => 'Une phrase par ligne.'],
                            ['id' => 'phrases_test', 'param' => 'calipso.phrases_test', 'type' => 'lines', 'label' => 'Phrases de la page « Comment ça marche »', 'help' => 'Une phrase par ligne.'],
                        ],
                    ],
                ],
            ],
            'catalogue' => [
                'title' => 'Rubriques et catalogue',
                'intro' => 'Présentation du catalogue : rubriques et tuiles de l\'accueil, types d\'accès, catégories de sujets d\'incident et conseils avant envoi.',
                'sections' => [
                    [
                        'title' => 'Rubriques du catalogue de services',
                        'help' => 'La clé est celle utilisée par l\'import du catalogue (mat, log, resa…). Supprimer une rubrique masque ses services dans les tuiles, pas dans la recherche.',
                        'fields' => [[
                            'id' => 'rubriques', 'param' => 'calipso.rubriques', 'type' => 'keyed', 'label' => 'Rubriques',
                            'columns' => [
                                ['key' => '_key', 'label' => 'Clé', 'type' => 'text', 'required' => true, 'width' => 'narrow', 'pattern' => '^[a-z0-9_]+$'],
                                ['key' => 'libelle', 'label' => 'Libellé', 'type' => 'text', 'required' => true],
                                ['key' => 'description', 'label' => 'Description', 'type' => 'text'],
                                ['key' => 'icone', 'label' => 'Icône', 'type' => 'select', 'options' => $icons, 'width' => 'narrow'],
                            ],
                        ], [
                            'id' => 'situations', 'param' => 'calipso.situations', 'type' => 'lines', 'label' => 'Tuiles de l\'accueil, dans l\'ordre', 'help' => 'Une clé de rubrique par ligne.', 'keysOf' => 'rubriques',
                        ]],
                    ],
                    [
                        'title' => 'Parcours « accès »',
                        'fields' => [[
                            'id' => 'types_acces', 'param' => 'calipso.types_acces', 'type' => 'keyed', 'scalar' => true, 'label' => 'Types de ressources',
                            'columns' => [
                                ['key' => '_key', 'label' => 'Clé', 'type' => 'text', 'required' => true, 'width' => 'narrow', 'pattern' => '^[a-z0-9_]+$'],
                                ['key' => '_value', 'label' => 'Libellé', 'type' => 'text', 'required' => true],
                            ],
                        ]],
                    ],
                    [
                        'title' => 'Signaler un problème',
                        'fields' => [[
                            'id' => 'categories_incident', 'param' => 'calipso.categories_incident', 'type' => 'keyed', 'label' => 'Catégories de sujets (filtres du formulaire)',
                            'help' => 'Un sujet entre dans la catégorie si son chemin correspond au filtre, ou s\'il appartient à la famille indiquée.',
                            'columns' => [
                                ['key' => '_key', 'label' => 'Clé', 'type' => 'text', 'required' => true, 'width' => 'narrow', 'pattern' => '^[a-z0-9_]+$'],
                                ['key' => 'libelle', 'label' => 'Libellé', 'type' => 'text', 'required' => true],
                                ['key' => 'filtre', 'label' => 'Filtre (expression régulière)', 'type' => 'regex', 'optional' => true],
                                ['key' => 'famille', 'label' => 'Famille', 'type' => 'select', 'options' => ['' => '—'] + self::INCIDENT_FAMILIES, 'optional' => true, 'width' => 'narrow'],
                            ],
                        ], [
                            'id' => 'conseils', 'param' => 'calipso.conseils', 'type' => 'keyed', 'scalar' => true, 'label' => 'Conseils avant envoi',
                            'help' => 'Clé = catégorie ci-dessus ; « def » s\'affiche par défaut.',
                            'columns' => [
                                ['key' => '_key', 'label' => 'Catégorie', 'type' => 'text', 'required' => true, 'width' => 'narrow', 'pattern' => '^[a-z0-9_]+$'],
                                ['key' => '_value', 'label' => 'Conseils (un par ligne)', 'type' => 'lines'],
                            ],
                        ]],
                    ],
                ],
            ],
            'portail' => [
                'title' => 'Portail',
                'intro' => 'Nom, hotline, liens et services mis en avant.',
                'sections' => [
                    [
                        'title' => 'Identité et hotline',
                        'fields' => [
                            ['id' => 'portail_nom', 'param' => 'calipso.portail', 'key' => 'nom', 'type' => 'text', 'label' => 'Nom du portail', 'required' => true],
                            ['id' => 'portail_organisation', 'param' => 'calipso.portail', 'key' => 'organisation', 'type' => 'text', 'label' => 'Organisation'],
                            ['id' => 'portail_hotline_numero', 'param' => 'calipso.portail', 'key' => 'hotline_numero', 'type' => 'text', 'label' => 'Numéro de la hotline'],
                            ['id' => 'portail_hotline_horaires', 'param' => 'calipso.portail', 'key' => 'hotline_horaires', 'type' => 'text', 'label' => 'Horaires de la hotline'],
                            ['id' => 'portail_ancien_portail', 'param' => 'calipso.portail', 'key' => 'ancien_portail', 'type' => 'url', 'label' => 'Adresse d\'EasyVista (page « À traiter »)', 'optional' => true],
                            ['id' => 'portail_pj_max_mo', 'param' => 'calipso.portail', 'key' => 'pj_max_mo', 'type' => 'int', 'label' => 'Taille maximale d\'une pièce jointe (Mo)', 'min' => 1, 'max' => 50],
                        ],
                    ],
                    [
                        'title' => 'Accueil et pied de page',
                        'fields' => [
                            ['id' => 'raccourcis', 'param' => 'calipso.raccourcis', 'type' => 'lines', 'label' => 'Services fréquents (accueil)', 'help' => 'L\'accueil montre les 10 demandes que l\'agent a le plus faites (base EasyVista, 24 derniers mois), complétées par cette liste. Intitulés exacts du catalogue, un par ligne.', 'services' => true],
                            [
                                'id' => 'portail_liens', 'param' => 'calipso.portail', 'key' => 'liens_pied_de_page', 'type' => 'table', 'label' => 'Liens du pied de page',
                                'columns' => [
                                    ['key' => 'libelle', 'label' => 'Libellé', 'type' => 'text', 'required' => true],
                                    ['key' => 'url', 'label' => 'Adresse', 'type' => 'text', 'required' => true],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'easyvista' => [
                'title' => 'EasyVista',
                'intro' => 'Correspondance avec votre instance EasyVista. L\'adresse de l\'API, le jeton et les mots de passe restent dans le fichier .env du serveur.',
                'sections' => [
                    [
                        'title' => 'Création des incidents et des demandes',
                        'fields' => [
                            ['id' => 'ev_langue', 'param' => 'calipso.easyvista', 'key' => 'langue', 'type' => 'select', 'options' => ['fr' => 'Français', 'en' => 'Anglais'], 'label' => 'Langue des libellés'],
                            ['id' => 'ev_code_incident_defaut', 'param' => 'calipso.easyvista', 'key' => 'code_incident_defaut', 'type' => 'text', 'label' => 'Code catalogue du « Sujet par défaut »', 'optional' => true, 'help' => 'Vide : recherché par son chemin.'],
                            ['id' => 'ev_code_demande_generique', 'param' => 'calipso.easyvista', 'key' => 'code_demande_generique', 'type' => 'text', 'label' => 'Code catalogue de la « Demande générique »', 'optional' => true],
                            ['id' => 'ev_prefixe_incidents', 'param' => 'calipso.easyvista', 'key' => 'prefixe_incidents', 'type' => 'text', 'label' => 'Préfixe du chemin des sujets d\'incident', 'required' => true],
                            ['id' => 'ev_chemin_demandes', 'param' => 'calipso.easyvista', 'key' => 'chemin_demandes', 'type' => 'text', 'label' => 'Chemin des demandes de service gérées', 'optional' => true, 'help' => 'Seules les demandes rangées sous ce chemin du catalogue EasyVista sont proposées (base EasyVista). Vide : tout le catalogue.'],
                            ['id' => 'ev_urgences', 'param' => 'calipso.easyvista', 'key' => 'urgences', 'type' => 'keyed', 'scalar' => true, 'label' => 'Gêne exprimée → Urgency_ID', 'fixedKeys' => ['bloquant', 'gene', 'attente'],
                                'columns' => [['key' => '_key', 'label' => 'Gêne', 'type' => 'text', 'width' => 'narrow', 'readonly' => true], ['key' => '_value', 'label' => 'Urgency_ID', 'type' => 'int']]],
                            ['id' => 'ev_lancer_workflow', 'param' => 'calipso.easyvista', 'key' => 'lancer_workflow', 'type' => 'bool', 'label' => 'Lancer le workflow à la création'],
                            ['id' => 'ev_envoyer_demandeur', 'param' => 'calipso.easyvista', 'key' => 'envoyer_demandeur', 'type' => 'bool', 'label' => 'Envoyer le demandeur (Requestor_Mail / Requestor_Name)'],
                            ['id' => 'ev_champs_identifiant', 'param' => 'calipso.easyvista', 'key' => 'champs_identifiant', 'type' => 'csv', 'label' => 'Champs de la fiche agent comparés au login', 'help' => 'Essayés dans l\'ordre (login, identification, e_mail…).', 'required' => true],
                        ],
                    ],
                    [
                        'title' => 'Mes demandes',
                        'fields' => [
                            ['id' => 'ev_recherche_mes_demandes', 'param' => 'calipso.easyvista', 'key' => 'recherche_mes_demandes', 'type' => 'text', 'label' => 'Filtre (paramètre search)', 'help' => 'Variables : {employee_id}, {email}, {login}.', 'required' => true],
                            ['id' => 'ev_nb_max_mes_demandes', 'param' => 'calipso.easyvista', 'key' => 'nb_max_mes_demandes', 'type' => 'int', 'label' => 'Nombre maximal de demandes', 'min' => 1, 'max' => 1000],
                            ['id' => 'ev_champs_mes_demandes', 'param' => 'calipso.easyvista', 'key' => 'champs_mes_demandes', 'type' => 'text', 'label' => 'Champs demandés', 'help' => '{lang} = langue ; vide = champs par défaut d\'EasyVista.', 'optional' => true],
                            ['id' => 'ev_nb_max_complements', 'param' => 'calipso.easyvista', 'key' => 'nb_max_complements', 'type' => 'int', 'label' => 'Demandes complétées (descriptif, sujet)', 'min' => 0, 'max' => 500],
                            ['id' => 'ev_statuts', 'param' => 'calipso.easyvista', 'key' => 'statuts', 'type' => 'keyed', 'scalar' => true, 'label' => 'Statut EasyVista → pastille', 'fixedKeys' => ['ok', 'wait'], 'help' => 'ok = terminée, wait = en attente ; tout le reste est « en cours ».',
                                'columns' => [['key' => '_key', 'label' => 'Pastille', 'type' => 'text', 'width' => 'narrow', 'readonly' => true], ['key' => '_value', 'label' => 'Expression régulière', 'type' => 'regex']]],
                        ],
                    ],
                    [
                        'title' => 'Questionnaires des services',
                        'help' => 'Les questionnaires sont lus dans la base EasyVista (EASYVISTA_DATABASE_URL, dans .env.local). Les réponses sont écrites par l\'API, puis le workflow est démarré.',
                        'fields' => [
                            ['id' => 'ev_reponses_questionnaire', 'param' => 'calipso.easyvista', 'key' => 'reponses_questionnaire', 'type' => 'keyed', 'scalar' => true,
                                'label' => 'Type de question → champs de réponse (SD_QUESTION_RESULT)',
                                'help' => 'RESULT_DATE reçoit une date, RESULT_NUMBER un nombre, RESULT_BIT 0 ou 1, RESULT et RESULT_STRING_xx le texte ou le libellé du choix.',
                                'fixedKeys' => ['text', 'memo', 'int', 'float', 'date', 'datetime', 'checkbox', 'list', 'radio'],
                                'columns' => [['key' => '_key', 'label' => 'Type', 'type' => 'text', 'width' => 'narrow', 'readonly' => true], ['key' => '_value', 'label' => 'Champs (séparés par des virgules)', 'type' => 'csv']]],
                        ],
                    ],
                    [
                        'title' => 'À traiter (approbations et actions)',
                        'help' => 'Les actions en attente sont lues dans la base EasyVista ; Calipso les termine par PUT /actions/{rfc_number} avec le corps ci-dessous (JSON ; end_action.action_id est toujours ajouté). choice : 1 = approuver, 0 = refuser. Variables : {commentaire} (« Approuvé par NOM via Calipso : texte »), {texte}, {agent}, {employee_id}, {email}, {action_id}, {rfc}.',
                        'fields' => [
                            ['id' => 'ev_corps_approbation', 'param' => 'calipso.easyvista', 'key' => 'corps_approbation', 'type' => 'json', 'label' => 'Corps envoyé pour approuver', 'required' => true],
                            ['id' => 'ev_corps_refus', 'param' => 'calipso.easyvista', 'key' => 'corps_refus', 'type' => 'json', 'label' => 'Corps envoyé pour refuser', 'optional' => true, 'help' => 'Vide : le bouton « Refuser » est masqué (refus dans EasyVista).'],
                            ['id' => 'ev_corps_fin_action', 'param' => 'calipso.easyvista', 'key' => 'corps_fin_action', 'type' => 'json', 'label' => 'Corps envoyé pour terminer une action', 'required' => true],
                        ],
                    ],
                    [
                        'title' => 'Périmètres et fonctions',
                        'help' => 'Lus dans la base EasyVista. Une demande n\'est proposée que si l\'entité ou le site du bénéficiaire fait partie de son périmètre (sous-entités comprises) ; les demandes réservées ne sont proposées qu\'aux fonctions indiquées. Vérifié à l\'affichage et à l\'envoi.',
                        'fields' => [
                            ['id' => 'ev_perimetres', 'param' => 'calipso.easyvista', 'key' => 'perimetres', 'type' => 'bool', 'label' => 'Appliquer les périmètres d\'entité et de localisation des demandes'],
                            ['id' => 'ev_fonctions', 'param' => 'calipso.easyvista', 'key' => 'fonctions', 'type' => 'keyed', 'scalar' => true, 'label' => 'Fonction → colonne de la fiche agent (AM_EMPLOYEE)',
                                'help' => 'Colonne qui vaut 1 quand l\'agent occupe la fonction. Vide : fonction non utilisée.',
                                'fixedKeys' => array_keys(\App\Perimeter\Eligibility::FUNCTIONS),
                                'columns' => [['key' => '_key', 'label' => 'Fonction', 'type' => 'text', 'width' => 'narrow', 'readonly' => true], ['key' => '_value', 'label' => 'Colonne', 'type' => 'text', 'optional' => true]]],
                            ['id' => 'ev_services_reserves', 'param' => 'calipso.easyvista', 'key' => 'services_reserves', 'type' => 'table', 'label' => 'Demandes réservées',
                                'columns' => [
                                    ['key' => 'services', 'label' => 'Demandes', 'type' => 'lines', 'required' => true, 'help' => 'Intitulés exacts des services, ou noms de ressources d\'accès (toutes leurs actions), un par ligne.'],
                                    ['key' => 'fonctions', 'label' => 'Réservées aux fonctions', 'type' => 'csv', 'required' => true, 'choices' => array_keys(\App\Perimeter\Eligibility::FUNCTIONS), 'help' => 'Séparées par des virgules : '.implode(', ', array_keys(\App\Perimeter\Eligibility::FUNCTIONS)).'.'],
                                ]],
                        ],
                    ],
                    [
                        'title' => 'Panneau de détail',
                        'fields' => [
                            ['id' => 'ev_recherche_actions', 'param' => 'calipso.easyvista', 'key' => 'recherche_actions', 'type' => 'text', 'label' => 'Filtre des actions d\'une demande', 'help' => 'Variables : {request_id}, {rfc}.', 'required' => true],
                            ['id' => 'ev_champs_actions', 'param' => 'calipso.easyvista', 'key' => 'champs_actions', 'type' => 'text', 'label' => 'Champs demandés pour les actions', 'optional' => true],
                            ['id' => 'ev_types_actions', 'param' => 'calipso.easyvista', 'key' => 'types_actions', 'type' => 'keyed', 'scalar' => true, 'label' => 'Type d\'action → catégorie de l\'historique', 'help' => 'Testés dans l\'ordre ; tout le reste est une « intervention ».',
                                'columns' => [['key' => '_key', 'label' => 'Catégorie', 'type' => 'select', 'options' => ['validation' => 'validation', 'resolution' => 'résolution', 'cloture' => 'clôture', 'affectation' => 'affectation', 'prise_en_compte' => 'prise en compte', 'message' => 'message', 'intervention' => 'intervention'], 'width' => 'narrow'], ['key' => '_value', 'label' => 'Expression régulière', 'type' => 'regex']]],
                            ['id' => 'ev_lien_ticket', 'param' => 'calipso.easyvista', 'key' => 'lien_ticket', 'type' => 'text', 'label' => 'Lien « Ouvrir dans EasyVista »', 'help' => '{rfc} = numéro ; vide = bouton masqué.', 'optional' => true],
                            ['id' => 'ev_type_action_message', 'param' => 'calipso.easyvista', 'key' => 'type_action_message', 'type' => 'text', 'label' => 'Type d\'action pour « Écrire aux intervenants »', 'help' => 'ACTION_TYPE_ID ; vide = fonction masquée.', 'optional' => true],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** @return list<string> réglages modifiés par une page */
    public static function paramsOf(string $page): array
    {
        $params = [];
        foreach (self::pages()[$page]['sections'] ?? [] as $section) {
            foreach ($section['fields'] as $field) {
                $params[$field['param']] = true;
            }
        }

        return array_keys($params);
    }

    /** Page qui contient un réglage. */
    public static function pageOf(string $param): ?string
    {
        foreach (array_keys(self::pages()) as $page) {
            if (\in_array($param, self::paramsOf($page), true)) {
                return $page;
            }
        }

        return null;
    }
}
