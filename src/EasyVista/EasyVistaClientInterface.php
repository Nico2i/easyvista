<?php

namespace App\EasyVista;

use App\EasyVista\Dto\CatalogRef;
use App\EasyVista\Dto\Employee;
use App\EasyVista\Dto\NewTicket;
use App\EasyVista\Dto\Ticket;
use App\EasyVista\Dto\TicketDetail;
use App\EasyVista\Dto\TicketDocument;
use App\EasyVista\Dto\TicketEvent;
use App\EasyVista\Exception\EasyVistaException;

/**
 * Accès à EasyVista Service Manager.
 *
 * Deux implémentations, choisies par EASYVISTA_MODE :
 *  - HttpEasyVistaClient (api) : API REST v1 (voir docs/easyvista-swagger.json) ;
 *  - MockEasyVistaClient (mock) : données de démonstration, rien n'est envoyé.
 *
 * Toutes les méthodes peuvent lever une EasyVistaException.
 */
interface EasyVistaClientInterface
{
    /** Vrai si le client simule EasyVista (aucun appel réel). */
    public function isMock(): bool;

    /**
     * Teste, sans rien créer, les droits du compte API sur les fonctions de lecture utilisées par le portail.
     * Les profils EasyVista peuvent autoriser certains endpoints et pas d'autres (HTTP 403).
     *
     * @return list<array{endpoint: string, usage: string, ok: bool, detail: string}>
     */
    public function checkAccess(): array;

    /** @throws EasyVistaException */
    public function findEmployeeByLogin(string $login): ?Employee;

    /**
     * L'agent appartient-il à ce groupe EasyVista ? (accès au back-office)
     *
     * @param string $group nom (GROUP_xx) ou identifiant (GROUP_ID) du groupe
     */
    public function isMemberOfGroup(Employee $employee, string $group): bool;

    /**
     * Recherche de collègues par nom (bénéficiaire d'une demande).
     *
     * @return list<Employee>
     */
    public function searchEmployees(string $query, int $max = 10): array;

    /**
     * Crée un incident ou une demande de service.
     *
     * @return string numéro EasyVista (RFC_NUMBER), ex. I261104_000034
     */
    public function createTicket(NewTicket $ticket): string;

    /**
     * Enregistre la réponse à une question du questionnaire (POST /questions-result/{request_id}/{question_id}).
     *
     * @param array<string, scalar> $fields champs SD_QUESTION_RESULT (RESULT, RESULT_DATE, RESULT_NUMBER, RESULT_BIT…)
     */
    public function answerQuestion(string $requestId, int $questionId, array $fields): void;

    /**
     * Termine une action d'un ticket (PUT /actions/{rfc_number}, l'action étant désignée par end_action.action_id) :
     * approbation (choice 1), refus (choice 0) ou fin d'intervention, selon le corps envoyé
     * (réglages corps_approbation, corps_refus, corps_fin_action).
     *
     * @param array<string, mixed> $body
     */
    public function finishAction(string $rfc, array $body): void;

    /** Démarre le workflow d'une demande créée sans démarrage (PUT /requests/{rfc}/workflowstart). */
    public function startWorkflow(string $number): void;

    /** Joint un fichier à un incident ou une demande. */
    public function attachDocument(string $number, string $filename, string $content): void;

    /**
     * Incidents et demandes de l'agent, du plus récent au plus ancien.
     *
     * @return list<Ticket>
     */
    public function listTickets(Employee $employee): array;

    public function getTicket(string $number): ?Ticket;

    /** Détail complet, description comprise (GET /requests/{rfc}). */
    public function getTicketDetail(string $number): ?TicketDetail;

    /**
     * Actions de l'incident ou de la demande, de la plus ancienne à la plus récente (GET /actions).
     *
     * @return list<TicketEvent>
     */
    public function listTicketEvents(TicketDetail $detail): array;

    /** @return list<TicketDocument> */
    public function listDocuments(string $number): array;

    /**
     * Contenu d'une pièce jointe.
     *
     * @return array{filename: string, content: string, contentType: string}
     */
    public function downloadDocument(string $number, string $documentId): array;

    /** Ajoute un message à destination des intervenants. */
    public function addMessage(string $number, string $message, Employee $author): void;

    /**
     * Entrée du catalogue (CATALOG_GUID et code) d'un service ou d'un sujet d'incident :
     * par son code s'il est connu, sinon par son chemin (incident) ou son intitulé (service).
     */
    public function findCatalogEntry(string $title, ?string $path = null, ?string $code = null): ?CatalogRef;

    /**
     * Tout le catalogue : GUID, code, intitulé et chemin de chaque entrée (synchronisation).
     *
     * @return iterable<array{guid: string, code: string, title: string, path: string}>
     */
    public function listCatalogEntries(): iterable;
}
