<?php

namespace App\Service;

use App\Catalog\Model\AccessResource;
use App\Catalog\Model\IncidentSubject;
use App\Catalog\Model\ServiceItem;
use App\EasyVista\CatalogCodeResolver;
use App\EasyVista\Dto\NewTicket;
use App\EasyVista\EasyVistaClientInterface;
use App\EasyVista\Exception\EasyVistaException;
use App\Questionnaire\Model\Question;
use App\Questionnaire\Model\Questionnaire;
use App\Questionnaire\QuestionnaireForm;
use App\Security\PortalUser;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Transforme ce que l'agent a saisi en incident ou en demande de service EasyVista.
 * L'agent ne choisit jamais lui-même entre les deux : c'est le parcours qui décide.
 */
class TicketSubmitter
{
    public const GENES = [
        'bloquant' => ['libelle' => 'Je ne peux plus travailler', 'aide' => 'Bloquant pour moi ou mon équipe'],
        'gene' => ['libelle' => 'Je suis gêné·e', 'aide' => 'Je peux avancer autrement'],
        'attente' => ['libelle' => 'Ça peut attendre', 'aide' => 'Pas d\'urgence'],
    ];

    private const ALLOWED_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'bmp', 'pdf', 'txt', 'log', 'doc', 'docx', 'xls', 'xlsx', 'odt', 'ods', 'csv', 'msg', 'eml', 'zip'];

    /**
     * @param array<string, mixed> $easyvistaOptions
     * @param array<string, mixed> $portal
     */
    public function __construct(
        private readonly EasyVistaClientInterface $easyVista,
        private readonly CatalogCodeResolver $codes,
        private readonly LoggerInterface $logger,
        private readonly array $easyvistaOptions,
        private readonly array $portal,
        private readonly ?\App\Perimeter\Eligibility $eligibility = null,
    ) {
    }

    /** @throws EasyVistaException|\InvalidArgumentException */
    public function submitIncident(PortalUser $user, ?IncidentSubject $subject, string $description, string $gene, Beneficiary $for, string $phone = '', ?UploadedFile $file = null): SubmittedTicket
    {
        $description = trim($description);
        if ('' === $description) {
            throw new \InvalidArgumentException('Décrivez ce qui se passe.');
        }
        if (!isset(self::GENES[$gene])) {
            $gene = 'attente';
        }
        $this->checkFile($file);

        $lines = [$description, ''];
        $lines[] = 'Gêne exprimée : '.self::GENES[$gene]['libelle'];
        if (!$for->isSelf) {
            $lines[] = 'Signalé par '.$user->name().' pour '.$for->label();
        }
        if ('' !== trim($phone)) {
            $lines[] = 'Numéro pour joindre : '.trim($phone);
        }
        $lines[] = 'Sujet choisi : '.($subject ? $subject->catalogPath($this->codes->incidentPrefix()) : 'à qualifier par la hotline');
        $lines[] = '(Envoyé depuis Calipso)';

        $title = ($subject ? $subject->name.' : ' : '').self::firstLine($description);
        $catalog = $this->codes->forIncident($subject);
        $ticket = new NewTicket(
            NewTicket::INCIDENT,
            $catalog->code,
            $title,
            implode("\n", $lines),
            $for->name,
            $for->email,
            $user->employee,
            $this->urgency($gene),
            $subject ? $subject->name : 'Problème à qualifier',
            catalogGuid: $catalog->guid,
        );

        return $this->send($ticket, $subject ? $subject->name : 'Problème à qualifier', '', $file);
    }

    /**
     * @param array{answers: list<array{question: Question, value: string, display: string}>, files: list<array{question: Question, file: UploadedFile}>}|null $answers
     *                                                                                                                                                             réponses validées du questionnaire (QuestionnaireForm::handle)
     *
     * @throws EasyVistaException|\InvalidArgumentException
     */
    public function submitService(PortalUser $user, ServiceItem $service, string $details, int $quantity, Beneficiary $for, ?UploadedFile $file = null, ?Questionnaire $questionnaire = null, ?array $answers = null): SubmittedTicket
    {
        $this->eligibility?->assertCanRequest($user, $service->title, $for);
        $this->checkFile($file);
        foreach ($answers['files'] ?? [] as $f) {
            $this->checkFile($f['file']);
        }
        $lines = [];
        // Réponses au questionnaire, toujours recopiées dans la description : lisibles même si une réponse est refusée par l'API
        if (null !== $questionnaire && null !== $answers) {
            $summary = QuestionnaireForm::summary($questionnaire, $answers['answers'], $answers['files']);
            if ('' !== $summary) {
                $lines[] = $summary;
                $lines[] = '';
            }
        }
        if ('' !== trim($details)) {
            $lines[] = ($questionnaire ? 'Informations complémentaires : ' : '').trim($details);
            $lines[] = '';
        }
        if ($service->maxQuantity > 0) {
            $quantity = max(1, min($quantity, $service->maxQuantity));
            $lines[] = 'Quantité : '.$quantity;
        }
        if (!$for->isSelf) {
            $lines[] = 'Demandé par '.$user->name().' pour '.$for->label();
        }
        $lines[] = '(Envoyé depuis Calipso)';

        $catalog = $this->codes->forService($service->title, $service->code);
        $ticket = new NewTicket(
            NewTicket::REQUEST,
            $catalog->code,
            $service->title,
            implode("\n", $lines),
            $for->name,
            $for->email,
            $user->employee,
            subject: $service->title,
            // Avec un questionnaire : le workflow ne démarre qu'une fois les réponses enregistrées
            startWorkflow: null !== $questionnaire && null !== $answers ? false : null,
            catalogGuid: $catalog->guid,
        );

        if (null === $questionnaire || null === $answers) {
            return $this->send($ticket, $service->title, $service->validator, $file);
        }

        $sent = $this->send($ticket, $service->title, $service->validator, $file);
        $issues = $this->writeAnswers($sent->number, $answers);

        foreach ($answers['files'] as $f) {
            try {
                $this->easyVista->attachDocument($sent->number, $f['file']->getClientOriginalName(), (string) file_get_contents($f['file']->getPathname()));
            } catch (EasyVistaException $e) {
                $this->logger->warning('Pièce jointe du questionnaire non transmise pour {number} : {message}', ['number' => $sent->number, 'message' => $e->getMessage()]);
                ++$issues;
            }
        }

        $workflowFailed = false;
        if ($this->easyvistaOptions['lancer_workflow'] ?? true) {
            try {
                $this->easyVista->startWorkflow($sent->number);
            } catch (EasyVistaException $e) {
                $this->logger->error('Workflow non démarré pour {number} : {message}', ['number' => $sent->number, 'message' => $e->getMessage()]);
                $workflowFailed = true;
            }
        }

        return new SubmittedTicket($sent->number, $sent->kind, $sent->label, $sent->validator, $sent->attachmentFailed, $issues, $workflowFailed);
    }

    /**
     * Écrit les réponses dans EasyVista (POST /questions-result/{demande}/{question}).
     * Les questions que l'API n'accepte pas (IS_REST_SUPPORTED = 0) restent dans la description.
     *
     * @param array{answers: list<array{question: Question, value: string, display: string}>} $answers
     *
     * @return int nombre de réponses non enregistrées dans le questionnaire EasyVista
     */
    private function writeAnswers(string $number, array $answers): int
    {
        $toWrite = array_filter($answers['answers'], static fn (array $a) => $a['question']->restSupported && $a['question']->isSupported());
        if (!$toWrite) {
            return 0;
        }
        try {
            $requestId = $this->easyVista->getTicketDetail($number)?->requestId ?? '';
        } catch (EasyVistaException $e) {
            $requestId = '';
            $this->logger->error('Identifiant interne de {number} illisible : {message}', ['number' => $number, 'message' => $e->getMessage()]);
        }
        if ('' === $requestId) {
            return \count($toWrite);
        }

        $fieldsByType = (array) ($this->easyvistaOptions['reponses_questionnaire'] ?? []);
        $failed = 0;
        foreach ($toWrite as $a) {
            try {
                $this->easyVista->answerQuestion($requestId, $a['question']->id, QuestionnaireForm::resultFields($a['question'], $a['value'], $fieldsByType));
            } catch (EasyVistaException $e) {
                $this->logger->warning('Réponse à la question {question} non enregistrée pour {number} : {message}', ['question' => $a['question']->id, 'number' => $number, 'message' => $e->getMessage()]);
                ++$failed;
            }
        }

        return $failed;
    }

    /** @throws EasyVistaException|\InvalidArgumentException */
    public function submitAccess(PortalUser $user, AccessResource $resource, int $action, string $why, Beneficiary $for): SubmittedTicket
    {
        if (!$resource->allows($action)) {
            throw new \InvalidArgumentException('Cette action n\'est pas possible sur cette ressource.');
        }
        $title = $resource->serviceTitle($action);
        $this->eligibility?->assertCanRequest($user, $title, $for, $resource->name);
        $lines = [];
        if ('' !== trim($why)) {
            $lines[] = 'Justification : '.trim($why);
            $lines[] = '';
        }
        if (!$for->isSelf) {
            $lines[] = 'Demandé par '.$user->name().' pour '.$for->label();
        }
        $lines[] = '(Envoyé depuis Calipso)';

        $catalog = $this->codes->forService($title);
        $ticket = new NewTicket(
            NewTicket::REQUEST,
            $catalog->code,
            $title,
            implode("\n", $lines),
            $for->name,
            $for->email,
            $user->employee,
            subject: $title,
            catalogGuid: $catalog->guid,
        );

        return $this->send($ticket, $title, '', null);
    }

    /**
     * Ajoute une pièce jointe à une demande existante (panneau de détail).
     *
     * @throws EasyVistaException|\InvalidArgumentException
     */
    public function attachToTicket(string $number, UploadedFile $file): void
    {
        $this->checkFile($file);
        $this->easyVista->attachDocument($number, $file->getClientOriginalName(), (string) file_get_contents($file->getPathname()));
    }

    public function maxFileSize(): int
    {
        return (int) ($this->portal['pj_max_mo'] ?? 5) * 1024 * 1024;
    }

    private function send(NewTicket $ticket, string $label, string $validator, ?UploadedFile $file): SubmittedTicket
    {
        $number = $this->easyVista->createTicket($ticket);

        $attachmentFailed = false;
        if (null !== $file) {
            try {
                $this->easyVista->attachDocument($number, $file->getClientOriginalName(), (string) file_get_contents($file->getPathname()));
            } catch (EasyVistaException $e) {
                $this->logger->warning('Pièce jointe non transmise pour {number} : {message}', ['number' => $number, 'message' => $e->getMessage()]);
                $attachmentFailed = true;
            }
        }

        return new SubmittedTicket($number, $ticket->kind, $label, $validator, $attachmentFailed);
    }

    private function urgency(string $gene): ?int
    {
        $id = $this->easyvistaOptions['urgences'][$gene] ?? null;

        return null === $id || '' === $id ? null : (int) $id;
    }

    private function checkFile(?UploadedFile $file): void
    {
        if (null === $file) {
            return;
        }
        if (!$file->isValid()) {
            throw new \InvalidArgumentException('Le fichier joint n\'a pas pu être reçu ('.$file->getErrorMessage().').');
        }
        if ($file->getSize() > $this->maxFileSize()) {
            throw new \InvalidArgumentException(sprintf('Le fichier joint dépasse %d Mo.', $this->maxFileSize() / 1024 / 1024));
        }
        if (!\in_array(strtolower($file->getClientOriginalExtension()), self::ALLOWED_EXTENSIONS, true)) {
            throw new \InvalidArgumentException('Ce type de fichier n\'est pas accepté (images, PDF, documents bureautiques, texte).');
        }
    }

    private static function firstLine(string $text): string
    {
        $line = trim(strtok($text, "\n") ?: $text);

        return mb_strlen($line) > 80 ? mb_substr($line, 0, 79).'…' : $line;
    }
}
