# Calipso

Portail agents de la DSN, branché sur EasyVista Service Manager.
L'agent **décrit son besoin avec ses mots** (« mon imprimante n'imprime plus », « un stagiaire arrive lundi ») et Calipso l'oriente vers le bon formulaire : **incident** ou **demande de service**, sans qu'il ait à connaître la différence.

Application Symfony 7.4 (PHP ≥ 8.2), construite à partir de la maquette validée (`docs/maquette`).

---

## 1. Démarrage rapide (mode démonstration)

Le mode démonstration (`EASYVISTA_MODE=mock`, valeur par défaut) n'appelle jamais EasyVista : les demandes créées sont stockées dans `var/mock/tickets.json`.

### Avec Docker (image PHP 8.4 du Département)

```powershell
docker compose up -d --build
```

Le projet suit l'organisation des autres applications du Département : `Dockerfile` sur l'image `harbor.cotesdarmor.dpt/base-images/php84`, application dans `/var/www`, `docker-compose.yml` avec MariaDB 10.8, et `Makefile` (`make` affiche toutes les commandes ; `make up` équivaut à la commande ci-dessus).

**Hors du réseau départemental**, le registre Harbor est injoignable. Construire un équivalent public de l'image de base, puis l'indiquer :

```powershell
docker build -f docker/base/Dockerfile -t local/calipso-php84 .
```

```powershell
$env:BASE_IMAGE="local/calipso-php84"; docker compose up -d --build
```

Avec `make`, `BASE_IMAGE=local/calipso-php84` peut être mis une fois pour toutes dans `.env.local`.

Ouvrir http://localhost:8000. Deux conteneurs tournent : le portail (`app`) et MariaDB (`database`, réglages du back-office, § 4). Une tâche `init` passe avant le portail, puis s'arrête : dépendances Composer (une à deux minutes la première fois), tables, droits ; `docker compose logs -f init` permet de suivre l'avancement.
Pour un autre port : `$env:CALIPSO_PORT=8080` avant la commande. MariaDB est accessible depuis le poste sur le port 3306 ; si un autre projet l'occupe déjà : `$env:DB_PORT=3307`.

**Après chaque `git pull`, relancez avec `--build`** : l'image peut avoir changé (par exemple l'extension `pdo_mysql` pour MariaDB). Sans reconstruction, le back-office signale « pilote PHP de la base absent ».

Les sources sont montées dans le conteneur : une modification est visible immédiatement. Les fichiers `.env.local` du projet sont lus normalement.

```powershell
docker compose exec app php bin/phpunit
```

```powershell
docker compose exec app php bin/console calipso:easyvista:check votre.login
```

```powershell
docker compose down
```

### Sans Docker

Prérequis : PHP 8.2+ (extensions `ctype`, `iconv`, `mbstring`, `json`; `intl` conseillée), [Composer](https://getcomposer.org).

```powershell
composer install
php -S localhost:8000 -t public
```

Ouvrir http://localhost:8000. En mode démonstration, l'agent connecté est l'agent fictif `agent.demo` ; pour un autre login, définir `CALIPSO_DEV_LOGIN` dans `.env.local`.

> Symfony charge `.env`, puis `.env.local`, puis `.env.dev`, puis `.env.dev.local` : une valeur de `.env.dev` écrase celle de `.env.local`. Mettez vos réglages personnels dans `.env.local` (ou `.env.dev.local`) et ne définissez pas les mêmes variables dans `.env.dev`.
Si la [CLI Symfony](https://symfony.com/download) est installée, `symfony serve` fonctionne aussi.

Lancer les tests :

```powershell
php bin/phpunit
```

---

## 2. Mise en service avec EasyVista

### 2.1 Configurer l'accès à l'API

Créer un fichier **`.env.local`** (jamais versionné) :

```dotenv
EASYVISTA_MODE=api
EASYVISTA_BASE_URI=https://<serveur-easyvista>/api/v1/<compte>/
# Soit un jeton…
EASYVISTA_TOKEN=xxxxxxxx
# …soit un compte de service (Basic)
EASYVISTA_LOGIN=svc_calipso
EASYVISTA_PASSWORD=********
# Certificat interne non reconnu par PHP ? (à éviter en production)
# EASYVISTA_VERIFY_SSL=0
# Votre propre login Windows pour tester en local
CALIPSO_DEV_LOGIN=votre.login
```

### 2.2 Vérifier la connexion (lecture seule, ne crée rien)

```powershell
php bin/console calipso:easyvista:check votre.login
```

La commande affiche :
- les **droits du compte API** endpoint par endpoint (`GET /employees`, `/requests`, `/catalog-requests`, `/urgencies`). Un profil EasyVista peut autoriser certains endpoints et en refuser d'autres : ils répondent alors « 403 Unauthorized method for your profile ». Seul `GET /employees` est indispensable pour ouvrir le portail ;
- l'agent trouvé, ses dernières demandes et les codes catalogue retrouvés pour quelques services.

Les endpoints d'écriture (`POST /requests`, `/documents`, `/actions`) ne sont pas testés, pour ne rien créer : vérifiez avec l'administrateur EasyVista que le profil du compte API les autorise. Le détail des erreurs HTTP est dans `var/log/dev.log`.

### 2.3 Récupérer les codes catalogue

Calipso envoie à `POST /requests` **uniquement `Catalog_GUID`** : EasyVista ne retrouve pas l'entrée du catalogue par `Catalog_Code` (anomalie EasyVista). Un code connu (colonne code de l'export CSV, option `--colonne-code` de l'import, voir § 4 ; réglages `code_incident_defaut` et `code_demande_generique`) sert seulement à retrouver le GUID. Ordre de recherche :

1. base EasyVista, si `EASYVISTA_DATABASE_URL` est renseignée : par le code, puis par le chemin (sujet d'incident) ou l'intitulé (service) ;
2. table `data/catalog-codes.json` (intitulé / chemin → GUID), produite par la commande suivante (facultative quand la base est configurée) :
   ```powershell
   php bin/console calipso:catalogue:sync-codes
   ```
   Le catalogue est lu par pages de 500 entrées (moins si EasyVista répond « Not enough memory… ») ; la commande signale un catalogue incomplet ;
3. à défaut, une recherche `GET /catalog-requests` à la volée (par le code, puis le chemin ou l'intitulé ; mise en cache 24 h).

### 2.4 Points à vérifier sur votre instance

Tous réglables dans le **back-office, page « EasyVista »** (§ 4). Les valeurs par défaut sont dans `config/calipso/easyvista.yaml` (repérées « À VÉRIFIER »).

| Réglage | Rôle | Valeur par défaut |
|---|---|---|
| `champs_identifiant` | Champ(s) de la fiche agent comparés au login Windows, essayés dans l'ordre (`login`, `identification`, `e_mail`…). Le login est essayé sans domaine puis tel que reçu (`DOMAINE\login`) | `[login]` |
| `code_incident_defaut` / `EASYVISTA_DEFAULT_INCIDENT_CODE` | Code du « Sujet par défaut » (signalement sans sujet) | recherche par chemin `Incidents/IT/Sujet par défaut` |
| `code_demande_generique` / `EASYVISTA_GENERIC_REQUEST_CODE` | Code de la « Demande générique » | recherche par intitulé |
| `urgences` | Gêne exprimée → `Urgency_ID` (voir `GET /urgencies`) | 1 / 2 / 3 |
| `envoyer_demandeur` | Envoie `Requestor_Mail` / `Requestor_Name` pour que l'agent (et non le compte API) soit demandeur | `true` |
| `recherche_mes_demandes` | Filtre `search` de « Mes demandes » | `requestor.e_mail:"{email}"` |
| `type_action_message` / `EASYVISTA_MESSAGE_ACTION_TYPE_ID` | Type d'action pour « Écrire aux intervenants » (vide = bouton masqué) | vide |
| `champs_mes_demandes` | Champs demandés pour la liste ; le sujet vient de `SD_CATALOG_PATH`, le descriptif de `COMMENT`. Un champ refusé déclenche un nouvel essai sans « fields » | voir le fichier |
| `nb_max_complements` | Le descriptif (et le sujet s'il manque dans la liste) demande un appel par demande (`GET /requests/{rfc}/comment`, `GET /requests/{rfc}`), lancé en parallèle et mis en cache 15 min (24 h si terminée) | 100 |
| `recherche_actions` | Filtre `search` des actions d'une demande (historique du panneau de détail) | `request_id:{request_id}` |
| `champs_actions` | Champs demandés à `GET /actions` ; en cas de refus, nouvel essai avec les champs par défaut | voir le fichier |
| `types_actions` | Type ou libellé d'action → catégorie affichée dans l'historique (icône, couleur) | validation, résolution, clôture… |
| `lien_ticket` / `EASYVISTA_TICKET_URL` | Lien « Ouvrir dans EasyVista » du panneau, `{rfc}` = numéro (vide = bouton masqué) | vide |
| `statuts` | Libellés de statut → pastille (attente / en cours / terminé) | expressions régulières |

**Panneau de détail de « Mes demandes »** (maquette : `docs/maquettes/mes-demandes-panneau.html`) : il lit `GET /requests/{rfc}` (puis le lien de sa description), `GET /actions` (puis le lien du commentaire de chaque action) et `GET /requests/{rfc}/documents`. Le compte API doit pouvoir lire ces endpoints ; sinon le panneau s'affiche quand même, avec un message à la place de l'historique ou des pièces jointes. En mode API, un agent ne voit que les demandes dont il est demandeur ou bénéficiaire.

Autre point à valider : le format d'envoi des pièces jointes (`POST /requests/{rfc}/documents`) n'est pas détaillé dans le swagger ; Calipso envoie `{"documents":[{"filename","filedata"(base64)}]}`. En cas d'échec, la demande est quand même créée et l'agent est prévenu.

Un test de bout en bout conseillé : créer un incident et une demande depuis le portail, puis vérifier dans EasyVista le demandeur, le bénéficiaire, l'urgence, la description et le lancement du workflow.

---

### 2.5 Formulaires des demandes de service (questionnaires EasyVista)

Chaque service a le formulaire de son **questionnaire EasyVista** (celui de son workflow), avec ses sections, l'ordre des questions, les champs obligatoires, les valeurs par défaut et les conditions d'affichage. Les services sans questionnaire gardent le formulaire générique.

Un questionnaire en **plusieurs sections** devient un **assistant** : une étape par section, puis « Vérification et envoi » (récapitulatif des réponses avec « Modifier », bénéficiaire, informations complémentaires, pièce jointe). Chaque étape est contrôlée avant de passer à la suivante ; si le serveur refuse une réponse, l'assistant rouvre l'étape concernée. Sans JavaScript, tout le formulaire s'affiche sur une page.

**Lecture** : l'API ne dit pas quel questionnaire utilise un service. Calipso lit donc la **base EasyVista en lecture seule** (Doctrine DBAL, SQL Server) :

- service (`SD_CATALOG`) → questionnaire, par priorité : propre au service (`SD_QUESTION_LIST_OVERLOAD`), du workflow pour ce service (`SD_WORKFLOW_QUESTIONNAIRE`), du workflow (`SD_WORKFLOW.QUESTION_LIST_ID`) ;
- sections suivantes : questionnaires enchaînés (`SD_QUESTION_LIST_LINKS`, par `RANK`) ;
- questions : `SD_QUESTION_QUESTION_LIST` (ordre, obligatoire, condition) et `SD_QUESTION` (libellé, type, `MEMO_XML` des choix et valeurs par défaut). Mis en cache 10 minutes.

| Type EasyVista | Champ |
|---|---|
| `text`, `memo` | texte court, texte long |
| `int`, `float` | nombre |
| `date`, `datetime` | date, date et heure |
| `list`, `radio`, `checkbox` | liste, boutons, case à cocher |
| `comment`, `system` | titre ou consigne, séparateur |
| `document` | fichier, joint à la demande |
| `sql`, `grid` | saisie libre (reprise dans la description) |

**Entrée du catalogue** : avec la base EasyVista, le service est retrouvé par son intitulé (`SD_CATALOG.TITLE_FR`) et le sujet d'incident par son chemin (`SD_CATALOG_PATH`), entrées terminées exclues. La demande est créée avec son `Catalog_GUID` uniquement.

**Écriture** (API) : la demande est créée **sans démarrer le workflow**, chaque réponse est enregistrée (`POST /questions-result/{id interne}/{question}`, ou `PUT` si la ligne existe), puis le workflow démarre (`PUT /requests/{rfc}/workflowstart`), pour que validations et notifications voient les réponses. Toutes les réponses sont aussi **recopiées dans la description**, section par section : les questions que l'API refuse (`IS_REST_SUPPORTED = 0`) y figurent quand même. Les champs de réponse par type (`RESULT`, `RESULT_DATE`…) se règlent dans le back-office, page EasyVista. **À VÉRIFIER** sur une première demande réelle.

**Mise en place**

1. Un compte SQL Server **en lecture seule** sur la base EasyVista (tables `SD_CATALOG`, `SD_WORKFLOW*`, `SD_QUESTION*`), joignable depuis le serveur Calipso (port 1433). Vérifier que votre contrat ou votre hébergement EasyVista autorise cet accès.
2. Dans `.env.local` :
   ```dotenv
   EASYVISTA_DATABASE_URL="sqlsrv://calipso_lecture:motdepasse@serveur-sql:1433/EVO_DATA50004?driverOptions[TrustServerCertificate]=1"
   EASYVISTA_DATABASE_SCHEMA=50004
   ```
3. Derrière un proxy qui inspecte le HTTPS (erreur « SSL certificate problem » de `curl` ou `pecl` pendant la construction) : déposer le certificat de l'autorité racine de l'entreprise, au format Base64, dans `docker/certs/` (voir `docker/certs/README.md`). Il est ajouté aux autorités de confiance de l'image. Si le proxy doit être déclaré, le renseigner dans Docker Desktop (Settings › Resources › Proxies) : il est alors transmis aux constructions.
   La construction affiche l'autorité qui signe le certificat présenté pour `packages.microsoft.com` et `pecl.php.net` (« issuer: ») : c'est elle qu'il faut exporter. En **dernier recours**, `INSECURE_DOWNLOADS=1` désactive la vérification HTTPS pour ces seuls téléchargements (les paquets Microsoft restent vérifiés par leur signature, mais leur clé est alors téléchargée sans vérification) :
   ```powershell
   $env:WITH_SQLSRV=1; $env:INSECURE_DOWNLOADS=1; docker compose up -d --build
   ```
4. Le pilote PHP SQL Server : avec Docker, construire l'image avec `WITH_SQLSRV=1` (cela installe le pilote ODBC Microsoft et vaut acceptation de sa licence) ; sans Docker, les « Microsoft Drivers for PHP for SQL Server » :
   ```powershell
   $env:WITH_SQLSRV=1; docker compose up -d --build
   ```
5. Vérifier :
   ```powershell
   docker compose exec app php bin/console calipso:easyvista:check --service="derogation firewall"
   ```
   La commande affiche la connexion, les questionnaires candidats du service, puis chaque section avec ses questions, types, choix, conditions et le mode d'enregistrement de la réponse (API ou description).

Sans `EASYVISTA_DATABASE_URL`, le mode démonstration montre le questionnaire de la dérogation firewall ; en mode API, le formulaire générique est utilisé.

### 2.6 Périmètre du catalogue, périmètres et demandes réservées

**Cette version de Calipso ne gère que les demandes de service rangées sous `Demande de service/DSI`** (réglage `chemin_demandes`, back-office → EasyVista → « Création des incidents et des demandes » ; vide = tout le catalogue). Les réservations (AUTO), les demandes DFJ, DRH, etc. ne sont pas proposées :

- `data/catalogue.json` ne contient que ces demandes (import avec `--colonne-chemin`, voir § 4) ;
- avec la base EasyVista, une demande dont aucune entrée active n'est rangée sous ce chemin (`SD_CATALOG_PATH`) n'est ni proposée ni envoyée, et le GUID envoyé est celui de l'entrée rangée sous ce chemin quand un même intitulé existe ailleurs ;
- `calipso:catalogue:sync-codes` donne la priorité à ces entrées. La « Demande générique » reste toujours proposée.

Les demandes étant créées par le compte de l'API, EasyVista n'applique pas les périmètres de ses demandes de service : **Calipso les applique lui-même**, à partir de la base EasyVista (`EASYVISTA_DATABASE_URL`).

- **Périmètre d'entité / de localisation** (`SD_CATALOG_DEPARTMENT`, `SD_CATALOG_LOCATION`, renseignés dans chaque demande de service d'EasyVista) : la demande n'est proposée que si l'entité du **bénéficiaire** est l'une de celles du périmètre ou en dépend (arbre `AM_DEPARTMENT`, sous-entités comprises), et de même pour sa localisation. Entité **et** localisation quand les deux sont renseignées ; sans périmètre, la demande est ouverte à tous. Exemple : `ContactDSN@cotesdarmor.fr` (périmètre DSN) n'est proposée qu'aux agents de la DSN et de ses services.
- **Demandes réservées à des fonctions** (back-office → EasyVista → « Périmètres et fonctions ») : réservées au **demandeur** chef·fe d'unité, chef·fe de service, sous-directeur·rice, directeur·rice adjoint·e, directeur·rice ou directeur·rice général·e, lus dans `AM_EMPLOYEE` (`E_IS_UNITY_CHIEF`, `E_IS_SERVICE_CHIEF`, `E_IS_SUB_DIRECTOR`, `E_IS_DIRECTOR_ADJ`, `E_IS_DIRECTOR`, `E_IS_GENERAL_DIRECTOR`). Une réserve peut viser l'intitulé d'un service ou le nom d'une ressource d'accès (toutes ses actions).

Les demandes non autorisées disparaissent du catalogue, des résultats de recherche, des raccourcis et de la liste des accès ; à l'envoi, le contrôle est refait (pour une demande faite pour un·e collègue, c'est son entité qui compte : elle est retrouvée par son adresse). Les périmètres sont mis en cache 10 minutes.

Vérifier la situation d'un agent :
```powershell
docker compose exec app php bin/console calipso:easyvista:check CARDONNI
```
La ligne « Périmètres » donne son entité, sa localisation et ses fonctions, suivie de ses demandes les plus faites.

### 2.7 À traiter : approbations et actions

Les agents qui n'ont pas accès à EasyVista (par exemple les chef·fes de service pour une validation hiérarchique) traitent leurs actions dans **À traiter** :

- **Approbations à donner** : actions en attente dont le type ou le libellé correspond à la catégorie « validation » (réglage `types_actions`, par défaut `valid|approb`), affectées à l'agent ;
- **Mes actions** : actions en attente affectées à l'agent (`AM_ACTION.DONE_BY_ID`) ;
- **Actions de mes groupes** : actions en attente d'un de ses groupes (`AM_EMPLGROUP`) sans intervenant désigné.

La liste est lue dans la base EasyVista (`AM_ACTION` non terminées, demande en cours). L'agent peut ouvrir la demande concernée (même s'il n'en est ni demandeur ni bénéficiaire), **approuver**, **refuser** (motif obligatoire) ou **terminer** l'action avec un commentaire. Calipso vérifie à nouveau en base que l'action l'attend toujours, puis la termine par `PUT /actions/{rfc_number}` (documentation EasyVista « [Terminer des actions en cours d'un ticket](https://docs.easyvista.com/docs/fr/rest-api-finish-an-action-attached-to-an-incident-request) ») ; le commentaire envoyé commence par « Approuvé par NOM via Calipso ».

Corps envoyés (back-office → EasyVista → « À traiter ») :

| Décision | Corps par défaut |
|---|---|
| Approuver | `{"end_action": {"choice": "1", "doneby_mail": "{email}", "comment": "{commentaire}"}}` |
| Refuser | `{"end_action": {"choice": "0", "doneby_mail": "{email}", "comment": "{commentaire}"}}` |
| Terminer | `{"end_action": {"doneby_mail": "{email}", "comment": "{commentaire}"}}` |

`end_action.action_id` est **toujours** ajouté par Calipso (sans lui, EasyVista terminerait toutes les actions en cours du ticket). `doneby_mail` enregistre l'agent comme intervenant ; EasyVista répond 404 s'il ne fait pas partie du groupe de l'action. À vérifier : le champ qui reçoit le commentaire (`comment`). Vider « Corps envoyé pour refuser » masque le bouton « Refuser ».

Contrôle :
```powershell
docker compose exec app php bin/console calipso:easyvista:check CARDONNI
```
La ligne « À traiter » compte les actions de l'agent et liste les premières avec leur type.

### 2.8 Services fréquents de l'accueil

L'encadré **Services fréquents** montre les **10 demandes que l'agent connecté a le plus faites** : demandes dont il est le demandeur (`SD_REQUEST.REQUESTOR_ID`) sur les 24 derniers mois, comptées par intitulé du service choisi à la création (`INITIAL_SD_CATALOG_ID` : une requalification ne change rien), erreurs de saisie écartées. Seules restent celles que Calipso propose (catalogue `Demande de service/DSI`, périmètres, demandes réservées) ; une demande d'accès mène directement au formulaire de la ressource. S'il en manque, la liste du back-office (Portail → « Services fréquents ») complète ; sans base EasyVista, cette liste est seule affichée. Mis en cache 10 minutes.

## 3. Déploiement

### Identification des agents (SSO)

Calipso n'a **pas de formulaire de connexion** : le serveur web authentifie l'agent (authentification Windows / Kerberos) et transmet son login dans une variable serveur, lue par `src/Security/PortalAuthenticator.php`.

- **IIS** : activer l'authentification Windows, désactiver l'anonyme. PHP reçoit `REMOTE_USER` (ou `AUTH_USER`, à indiquer dans `CALIPSO_SSO_SERVER_VAR`).
- **Apache** : `mod_auth_gssapi` / `mod_auth_kerb` renseignent `REMOTE_USER`.
- **Reverse proxy** : transmettre un en-tête, par exemple `X-Remote-User`, et régler `CALIPSO_SSO_SERVER_VAR=HTTP_X_REMOTE_USER` (n'accepter cet en-tête que depuis le proxy).

Les formes `DOMAINE\login` et `login@domaine` sont acceptées. L'agent est ensuite cherché dans EasyVista (`GET /employees?search=login:"…"`), une seule fois par session.
**En production, `CALIPSO_DEV_LOGIN` doit rester vide.**

### Mise en production

Dans `.env.local` du serveur : `APP_ENV=prod`, un `APP_SECRET` aléatoire (32 caractères), la configuration EasyVista du § 2.1 sans `CALIPSO_DEV_LOGIN`, la base des réglages (`DATABASE_URL`) et le groupe administrateur (`CALIPSO_ADMIN_GROUP`), voir § 4.

```powershell
composer install --no-dev --optimize-autoloader
composer dump-env prod
php bin/console cache:clear --env=prod
php bin/console calipso:db:init --env=prod
```

La racine web est le dossier `public/`. Le dossier `var/` doit être accessible en écriture.

### Docker en production : portail + MariaDB

`docker-compose.prod.yml` démarre l'image de production du portail (autonome, sans outils de développement, OPcache avec préchargement) et MariaDB :

```powershell
docker compose -f docker-compose.prod.yml --env-file calipso.env up -d --build
```

`calipso.env` (non versionné) contient :

```dotenv
APP_SECRET=une-chaine-aleatoire-de-32-caracteres
EASYVISTA_MODE=api
EASYVISTA_BASE_URI=https://serveur-easyvista/api/v1/50004/
EASYVISTA_TOKEN=...
CALIPSO_SSO_SERVER_VAR=HTTP_X_REMOTE_USER
CALIPSO_ADMIN_GROUP=Nom du groupe EasyVista des administrateurs
CALIPSO_DB_PASSWORD=mot-de-passe-du-compte-calipso
CALIPSO_DB_ROOT_PASSWORD=mot-de-passe-root-mariadb
```

Le démarrage est refusé si les mots de passe de la base manquent. Les variables `APP_*`, `EASYVISTA_*`, `CALIPSO_*` et `DATABASE_URL` du conteneur l'emportent sur les fichiers `.env` (`variables_order = EGPCS` dans `docker/php.ini`).

Le port du portail (`CALIPSO_PORT`, 8080 par défaut) n'est ouvert que sur `127.0.0.1`. Si le serveur frontal est sur une autre machine : `CALIPSO_BIND=<adresse IP du serveur>`, avec un filtrage qui n'autorise que ce frontal.

Sans docker-compose (autre orchestrateur) : `docker build -t calipso .` construit l'image de production, et `calipso-init` est à lancer une fois avant le portail pour créer les tables.

L'authentification Windows (Kerberos) n'est pas configurée dans l'image : placer devant le conteneur un serveur qui authentifie l'agent (IIS, Apache, reverse proxy de l'entreprise) et transmet le login dans l'en-tête `X-Remote-User` (`CALIPSO_SSO_SERVER_VAR=HTTP_X_REMOTE_USER`). Le conteneur ne doit alors être joignable que par ce serveur, sinon l'en-tête pourrait être forgé.

---

## 4. Faire vivre le portail : le back-office

Le paramétrage se fait dans le **back-office** (`/admin`, lien « Administration » dans le menu), sans toucher au code ni redéployer. Une modification s'applique dès la page suivante, pour tous les agents.

| Page | Contenu |
|---|---|
| **Orientation des besoins** | Dictionnaire de besoins (formulations des agents → sujets d'incident, services, rubriques, accès), ton de la phrase, mots ignorés, exemples, phrases de test. Avec un encadré « Tester une phrase » et la recherche des cibles du catalogue |
| **Rubriques et catalogue** | Rubriques et tuiles de l'accueil, types d'accès, catégories de sujets d'incident, conseils avant envoi |
| **Portail** | Nom, hotline, adresse d'EasyVista, taille des pièces jointes, services fréquents, liens du pied de page |
| **EasyVista** | Codes catalogue, urgences, filtres et champs de l'API, statuts, types d'actions (§ 2.4) |

- **Validation** : une valeur invalide (expression régulière, nombre, clé…) est refusée, rien n'est enregistré et le champ est signalé. Une cible du dictionnaire absente du catalogue donne un simple avertissement.
- **Historique** : chaque enregistrement est conservé (qui, quand, quelle valeur) et peut être **restauré**. « Rétablir les valeurs par défaut » revient aux fichiers.
- **Export / import** (vue d'ensemble) : un fichier JSON pour reporter les réglages du serveur de test vers la production.
- **Valeurs par défaut** : les fichiers `config/calipso/*.yaml` restent la référence. La base ne contient que ce qui a été modifié ; si elle est injoignable, le portail tourne sur les valeurs par défaut et le back-office l'indique.
- Dans le dictionnaire, terminer un mot par `$` en fait un mot entier : `son$` ne reconnaît pas « sonne ».

Ne sont pas dans le back-office : les secrets et l'infrastructure (adresse de l'API, jeton, mots de passe, base de données, SSO), qui restent dans le fichier `.env.local` du serveur ; les couleurs et polices (`public/css/calipso.css`).

### Accès au back-office

- Membres du **groupe EasyVista** indiqué par `CALIPSO_ADMIN_GROUP`, comparé au champ `GROUP_FR` (ou identifiant du groupe), sans tenir compte de la casse. `GET /employees/{id}/groups` renvoie les liens `groups/{id}` de l'agent ; chacun est lu pour son nom (en parallèle, mis en cache 24 h). Le compte API doit pouvoir lire `/employees/{id}/groups` et `/groups/{id}`.
- Logins de secours dans `CALIPSO_ADMINS` (séparés par des virgules) : utiles avant de créer le groupe, ou si EasyVista ne répond pas.
- Les droits sont calculés à l'ouverture de session : un agent ajouté au groupe doit rouvrir son navigateur. `calipso:easyvista:check son.login` indique s'il a accès.

### Base de données des réglages : MariaDB

Avec Docker, les réglages du back-office sont dans un **conteneur MariaDB 10.8** (service `database` de `docker-compose.yml` et `docker-compose.prod.yml`), dont les données sont dans un volume Docker. Rien à installer : `docker compose up` démarre les conteneurs et la tâche `init` crée les tables (`calipso:db:init`, sans risque si elles existent déjà).

- Deux tables : `calipso_setting` (valeur courante des réglages modifiés, en JSON) et `calipso_setting_history` (toutes les modifications). Encodage `utf8mb4`.
- En développement, identifiants `calipso` / `calipso`, modifiables par `CALIPSO_DB_USER`, `CALIPSO_DB_PASSWORD`, `CALIPSO_DB_NAME`. Pour consulter la base depuis le poste (HeidiSQL, DBeaver…) : `127.0.0.1`, port 3306 (`DB_PORT`).
- **Passage de MariaDB 11.4 à 10.8** : MariaDB ne sait pas relire des données d'une version plus récente, la base repart donc vide, dans un nouveau volume (`db-data`). Avant de changer de version, exporter les réglages dans le back-office (vue d'ensemble › Export), puis les importer après. L'ancien volume (`database`) n'est pas supprimé.
- **Sauvegarde**, à planifier comme pour les autres bases de la DSN :
  ```powershell
  docker compose exec database sh -c 'mariadb-dump -ucalipso -p"$MARIADB_PASSWORD" calipso' > calipso-reglages.sql
  ```
  Restauration :
  ```powershell
  Get-Content calipso-reglages.sql | docker compose exec -T database sh -c 'mariadb -ucalipso -p"$MARIADB_PASSWORD" calipso'
  ```
  L'export JSON du back-office est une autre façon de sauvegarder les réglages.
- `docker compose down` conserve les données ; `docker compose down -v` **les supprime** (volumes).
- Sans Docker : SQLite par défaut (`var/data/calipso.db`, démonstration), ou un serveur MariaDB/MySQL existant par `DATABASE_URL` dans `.env.local`, puis `php bin/console calipso:db:init` :
  ```dotenv
  DATABASE_URL="mysql://calipso:motdepasse@serveur:3306/calipso?serverVersion=10.8.8-MariaDB&charset=utf8mb4"
  ```
  Le code (Doctrine DBAL) fonctionne aussi avec PostgreSQL ou SQL Server.

La page **Comment ça marche** (`/comment-ca-marche`) montre comment des phrases types sont orientées : pratique pour contrôler l'effet d'un changement du dictionnaire.

### Mettre à jour le catalogue

À partir des exports CSV EasyVista (séparateur `;`, UTF-8), les mêmes que pour la maquette :

```powershell
php bin/console calipso:catalogue:import "Catalogue des incidents.csv" "Catalogue des demandes de service.csv"
```

Ajouter `--colonne-code=N` si l'export contient le code catalogue (colonne N, en partant de 0), et `--colonne-chemin=N` si l'export des demandes contient le chemin complet (« Libellé (complet) ») : seules les demandes rangées sous `--chemin` (par défaut `Demande de service/DSI`) sont alors gardées. La commande régénère `data/catalogue.json`.

---

## 5. Organisation du code

```
config/calipso/          Valeurs par défaut des réglages (dictionnaire, rubriques, EasyVista, portail)
data/catalogue.json      Catalogue compacté (sujets d'incident, services, ressources d'accès)
src/Orientation/         Moteur d'orientation : phrase de l'agent → incident / demande / accès
src/Catalog/             Lecture du catalogue
src/EasyVista/           Client API REST (HttpEasyVistaClient), client de démonstration (Mock…), codes catalogue
src/Service/             Construction et envoi des incidents / demandes
src/Security/            SSO (REMOTE_USER), chargement de l'agent depuis EasyVista, rôle administrateur
src/Settings/            Réglages effectifs : valeurs par défaut + modifications du back-office (Doctrine DBAL)
src/Admin/               Back-office : description des pages (SettingsSchema) et formulaires
src/Controller/          Pages du portail
src/Command/             import du catalogue, synchronisation des codes, vérification de l'API
templates/ public/       Interface (Twig, CSS et JavaScript sans dépendance)
tests/                   Tests (dont la parité avec le moteur de la maquette)
docs/                    Maquette d'origine et swagger EasyVista
Dockerfile, Makefile     Image PHP 8.4 du Département (cibles dev et prod), réglages dans docker/
docker-compose*.yml      Développement (docker-compose.yml) et production (docker-compose.prod.yml)
```

Le moteur d'orientation est un portage fidèle de celui de la maquette : `tests/Fixtures/orientation-reference.json` contient les résultats du moteur JavaScript d'origine et `tests/Orientation/OrienterTest.php` vérifie que la version PHP donne exactement les mêmes.

## 6. Pistes

- « À traiter » : vérifier sur l'instance le champ du commentaire et le comportement de `doneby_mail` pour une approbation sans groupe.
- Questionnaires : types `sql` (listes alimentées par une requête EasyVista) et `grid` affichés en saisie libre ; à traiter quand un service en a besoin (envoyer un exemple de leur `VALUE_LIST`).
- Annulation d'une demande par l'agent (`PUT /requests/{rfc}/close`) : à cadrer avec les règles de gestion.
