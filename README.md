# Pilotage des antennes — API REST & interface de supervision

API REST de production permettant aux techniciens de piloter le statut des antennes du réseau mobile (plus de 100 000 antennes), accompagnée d'une page de supervision légère.

- **Stack :** PHP 8.4 (typage strict), Symfony 7.4 LTS, PostgreSQL 17, Doctrine ORM + Migrations
- **Lancement :** Docker Compose (FrankenPHP + PostgreSQL)
- **Documentation interactive :** Swagger UI sur `http://localhost:8080/api/doc`
- **Méthode :** développement assisté par Claude Code, selon les règles de [`CLAUDE.md`](CLAUDE.md) : chaque ticket a fait l'objet d'un plan validé avant toute ligne de code, et chaque critère d'acceptation a été vérifié par une commande ou un test réel. Les références `[PILOT-n]` des commits renvoient au backlog Jira du projet ; ce backlog et les notes de travail (`.context/`) ne font pas partie du dépôt.

## En bref

- **Lancer** (Docker requis) : `make start` puis `make fixtures`. Le premier lancement prend quelques minutes. Sans `make`, voir la [section 2](#2-démarrage-rapide).
- **Tester** : `make test` (130 tests PHPUnit sur PostgreSQL, PHPStan niveau max, PHP-CS-Fixer).
- **Appeler l'API** : `curl -s "http://localhost:8080/api/antennas?status=DOWN&limit=5"`. Les écritures exigent `Authorization: Bearer dev-token-change-me`. Scénario complet en [section 5](#5-exemples-dappels-curl).

| URL | Contenu |
|---|---|
| http://localhost:8080 | Interface de supervision |
| http://localhost:8080/api/doc | Swagger UI (bouton « Authorize » pour les routes d'écriture) |
| http://localhost:8080/api/doc.json | Spécification OpenAPI (aussi versionnée dans `docs/openapi.json`) |

---

## Sommaire

1. [Note technique](#1-note-technique) et [correspondance avec l'énoncé](#correspondance-avec-lénoncé)
2. [Démarrage rapide](#2-démarrage-rapide)
3. [Configuration](#3-configuration)
4. [API](#4-api)
5. [Exemples d'appels `curl`](#5-exemples-dappels-curl)
6. [Tests et qualité](#6-tests-et-qualité)
7. [Modèle de données](#7-modèle-de-données)
8. [Interface de supervision](#8-interface-de-supervision)
9. [Arbitrages](#9-arbitrages)
10. [Limites et pistes d'amélioration](#10-limites-et-pistes-damélioration)

---

## 1. Note technique

**Choix du framework.** Symfony 7.4 LTS : typage strict de bout en bout (entités Doctrine explicites, DTO validés avant le contrôleur par `#[MapRequestPayload]` et `#[MapQueryString]`), authentification Bearer native du composant Security, support long terme adapté à un outil de production. API Platform est écarté pour garder la logique métier visible.
**Unicité de l'intervention active.** La création et la clôture commencent par verrouiller la ligne de l'antenne (`SELECT … FOR UPDATE`) dans une transaction : les requêtes concurrentes sur une même antenne passent une par une, et la vérification faite après le verrou voit ce que la précédente a validé (la clôture relit aussi l'intervention). Un index unique partiel PostgreSQL (`antenna_id WHERE ended_at IS NULL`) interdit tout doublon, quel que soit le chemin d'écriture ; une insertion SQL directe attend d'ailleurs le même verrou, par la clé étrangère. Tout doublon donne un `409 Conflict`. Mesuré : 25 créations simultanées donnent un `201` et 24 `409` (sections 4 et 6).

### Correspondance avec l'énoncé

| Exigence de l'énoncé | Réalisation | Preuve |
|---|---|---|
| PHP 8+, typage strict | PHP 8.4 ; `declare(strict_types=1)` dans chaque fichier PHP, propriétés, paramètres et retours typés | PHP-CS-Fixer (`declare_strict_types`) et PHPStan niveau max dans `make test` (section 6) |
| Framework au choix, justifié | Symfony 7.4 LTS, sans API Platform | Section 1, section 9 |
| PostgreSQL, ORM et migrations | PostgreSQL 17, Doctrine ORM, `migrations/` complétées à la main (`CHECK`, index partiel), jouées au démarrage du conteneur | `SmokeTest` (schéma de la base de test issu des migrations), section 7 |
| Modèle `Antenna` | `src/Entity/Antenna.php`, enum `AntennaStatus` (`UP`, `DOWN`) doublé d'un `CHECK` | Section 7, `DatabaseConstraintsTest::testStatusOutsideTheEnumViolatesItsCheckConstraint` |
| Modèle `Intervention` | `src/Entity/Intervention.php`, enum `InterventionPriority` (`LOW`, `MEDIUM`, `HIGH`), `ended_at` nullable | Section 7, `DatabaseConstraintsTest` (priorité, `ended_at`, clé étrangère) |
| Route liste, filtres `city` et `status` | `GET /api/antennas`, DTO `ListAntennasQuery`. Liste paginée (50 par défaut, 200 au plus) : écart assumé pour plus de 100 000 antennes (section 9) | `AntennaListTest::testFiltersByCityAndStatus`, curl de la section 5 |
| Dernière intervention embarquée | `last_intervention`, une seule requête `DISTINCT ON` pour toute la page | `AntennaListTest::testLastInterventionIsTheMostRecentOne`, `testListRunsInThreeQueriesWhateverThePageSize` |
| Une seule intervention active, erreur explicite | `POST /api/antennas/{antennaId}/interventions`, `InterventionService` : verrou `FOR UPDATE` et index unique partiel ; `409` `active-intervention-exists` | `CreateInterventionTest::testSecondActiveInterventionIsRejected`, `testIndexViolationIsAConflictAndTheNextRequestStillWorks`, `DatabaseConstraintsTest::testSecondActiveInterventionViolatesThePartialUniqueIndex`, démonstration de concurrence (section 5) |
| La création bascule l'antenne à `DOWN` | Constructeur de `Intervention`, dans la même transaction | `CreateInterventionTest::testCreationReturnsTheInterventionAndSetsTheAntennaDown` |
| La clôture valorise `ended_at` et repasse à `UP` | `PATCH /api/interventions/{id}/close`, `Intervention::close()` | `CloseInterventionTest::testClosureReturnsTheInterventionAndSetsTheAntennaUp`, `testSecondClosureIsAConflictAndKeepsTheFirstEndDate` |
| Validation stricte | DTO avec `#[MapRequestPayload]` et `#[MapQueryString]`, `422` Problem Details avec `violations` | `CreateInterventionTest::testInvalidPayloadIsRejected`, `AntennaListTest::testInvalidParameterIsRejected` |
| Page unique, moteur de templates natif | Twig, `templates/dashboard.html.twig`, servie sur `/` | `DashboardPageTest` |
| Bouton « Clôturer » pour une intervention active | `assets/antenna-table.js`, affiché si `last_intervention.ended_at === null` | Procédure de la section 8, étapes 1 à 4 |
| Appels de l'API par `fetch` natif | `assets/api-client.js` ; aucune donnée d'antenne dans le HTML | `DashboardPageTest::testPageCarriesOnlyTheStructureAndTheApiUrls`, procédure de la section 8 |
| Framework CSS simple, 45 minutes au plus | Bootstrap 5 (CSS seul) via AssetMapper, sans CDN ; environ 13 minutes de développement assisté | Section 8, `DashboardPageTest::testEveryAssetIsServedByAssetMapperWithoutCdn` |
| Authentification des écritures | Bearer Token (`access_token` de Symfony) sur `POST` et `PATCH`, lecture publique | `WriteAuthenticationTest`, `CloseInterventionTest::testClosureWithoutAValidTokenIsUnauthorized`, curl `401` de la section 5 |
| Tests d'intégration : création nominale et double intervention active | `CreateInterventionTest`, sur PostgreSQL réel | `testCreationReturnsTheInterventionAndSetsTheAntennaDown`, `testSecondActiveInterventionIsRejected`, `make test` |
| Documentation de l'API | OpenAPI 3.1 (NelmioApiDocBundle), Swagger UI sur `/api/doc`, `docs/openapi.json` | `OpenApiDocumentationTest`, chaque réponse des tests validée contre la spécification (section 4) |
| Lancement par Docker (recommandé) | Docker Compose (FrankenPHP et PostgreSQL), `make start` ou `docker compose up -d --wait` | Section 2, vérifiée sur un clone neuf sans image ni cache |
| README : lancement, tests, exemples `curl` | Sections 2, 6 et 5 | Chaque exemple `curl` exécuté avec le code annoncé |
| Note technique : framework et unicité de l'intervention active | Section 1 | — |
| Archive zip d'un dépôt Git à l'historique propre | Archive contenant `.git` ; commits `type(portée): message [PILOT-n]`, un sujet par commit | `git log` |

---

## 2. Démarrage rapide

Docker est le mode de lancement pris en charge. Prérequis : Docker et Docker Compose v2, et `make` (facultatif, voir plus bas).

```bash
make start      # construit et lance les conteneurs, attend qu'ils soient prêts
make fixtures   # charge des antennes et interventions de démonstration
```

Les migrations sont exécutées automatiquement au démarrage du conteneur `app`.

**Données de démonstration.** `make fixtures` charge 300 antennes réparties sur 10 villes, nommées sur le modèle `LYO-PART-0042`. Environ une sur six est `DOWN`, avec exactement une intervention active. Les autres sont `UP`, sans intervention ou avec un historique d'interventions clôturées, et la moitié des antennes ont plusieurs interventions. Le jeu est **identique à chaque chargement et sur chaque poste** : la graine Faker est fixée (`FOUNDRY_FAKER_SEED` dans `.env`), et les dates sont prises dans des plages passées fixes (antennes créées entre 2023 et 2025, interventions en 2026). Seuls les UUID changent, puisqu'ils contiennent l'heure de génération.

Les URLs utiles sont listées dans [En bref](#en-bref). Le premier `make start` construit l'image et installe les dépendances Composer : quelques minutes (3 min 15 s mesurées sur une machine sans cache).

Autres commandes. `make fixtures`, `make test` et `make docs` s'exécutent dans le conteneur `app` : ils exigent des conteneurs démarrés par `make start`.

| Commande | Effet |
|---|---|
| `make fixtures` | Vide la base de développement et recharge les données de démonstration |
| `make test` | Recrée et migre la base de test, vérifie que `docs/openapi.json` est à jour, puis lance PHPUnit, PHPStan et PHP-CS-Fixer |
| `make docs` | Régénère `docs/openapi.json` à partir du code |
| `make stop` | Arrête les conteneurs |

**Sans `make`** (Windows sans WSL, par exemple), les mêmes commandes avec Docker Compose :

| Cible | Commande équivalente |
|---|---|
| `make start` | `docker compose up -d --wait` |
| `make fixtures` | `docker compose exec app php bin/console doctrine:fixtures:load --no-interaction` |
| `make test` | voir ci-dessous |
| `make stop` | `docker compose down` |

```bash
docker compose exec -e APP_ENV=test app sh -c "php bin/console doctrine:database:drop --force --if-exists --env=test && php bin/console doctrine:database:create --env=test && php bin/console doctrine:migrations:migrate --no-interaction --env=test && php bin/console nelmio:apidoc:dump --format=json --env=test | diff -u docs/openapi.json - && php bin/phpunit && php bin/console cache:warmup --env=test && vendor/bin/phpstan analyse --no-progress && vendor/bin/php-cs-fixer check --diff --show-progress=none"
```

La chaîne entre guillemets est interprétée par le shell du conteneur, pas par celui de l'hôte : les `&&` et le `|` n'en dépendent pas.

**Fichiers appartenant à root (Linux et WSL).** Le conteneur de développement s'exécute en root sur le dossier du projet monté : `vendor/`, `var/` et les caches créés par les commandes appartiennent alors à root sur l'hôte, et ne peuvent pas être supprimés sans `sudo`. Avant `make stop`, cette commande les rend à l'utilisateur :

```bash
docker compose exec app chown -R "$(id -u):$(id -g)" .
```

---

## 3. Configuration

| Variable | Rôle | Valeur de développement |
|---|---|---|
| `DATABASE_URL` | Connexion PostgreSQL | Pointe vers le service `database` |
| `API_TOKENS` | Tokens acceptés pour les routes d'écriture, séparés par des virgules. Les espaces autour de chaque token sont ignorés, et les entrées vides écartées : un token vide n'est jamais accepté | `dev-token-change-me` |

Les valeurs du fichier `.env` versionné sont **uniquement des valeurs de développement**. En production, elles sont remplacées par de vraies variables d'environnement ou par les secrets Symfony (`secrets:set`). Aucun vrai secret n'est commité.

---

## 4. API

### Routes

| Méthode | Route | Rôle | Authentification |
|---|---|---|---|
| `GET` | `/api/antennas` | Liste filtrée et paginée des antennes, avec leur dernière intervention | Non |
| `POST` | `/api/antennas/{antennaId}/interventions` | Crée une intervention et passe l'antenne à `DOWN` | **Oui** |
| `PATCH` | `/api/interventions/{id}/close` | Clôture l'intervention et repasse l'antenne à `UP` | **Oui** |

### Authentification

Les routes d'écriture exigent un en-tête `Authorization: Bearer <token>` (RFC 6750). La liste, la documentation et la page de supervision restent publiques : seule l'écriture est protégée, comme demandé.

Un token absent ou invalide renvoie **401**, avec le même corps Problem Details (`type` `https://api.example/errors/unauthorized`, `title` et `detail` `Unauthorized`). Seul l'en-tête `WWW-Authenticate` diffère, comme le prévoit la RFC 6750 :

| Cas | `WWW-Authenticate` |
|---|---|
| Token absent, ou en-tête `Authorization` mal formé | `Bearer` |
| Token qui ne correspond à aucune valeur de `API_TOKENS` | `Bearer error="invalid_token"` |

Le pare-feu de `/api/` est **sans état** : aucune session et aucun cookie, le token est vérifié à chaque requête. Les tokens sont comparés avec `hash_equals()`, en temps constant. Ils n'apparaissent ni dans les messages d'erreur ni dans les journaux : ils sont marqués `#[\SensitiveParameter]`, ce qui les masque aussi dans les traces d'exception.

### Liste des antennes

Paramètres de requête, tous facultatifs et validés strictement (une valeur invalide renvoie 422 au lieu d'être ignorée) :

| Paramètre | Valeurs | Défaut |
|---|---|---|
| `city` | Texte | — |
| `status` | `UP` ou `DOWN` | — |
| `page` | Entier ≥ 1 | `1` |
| `limit` | Entier entre 1 et 200 | `50` |

Réponse `200` :

```json
{
  "data": [
    {
      "id": "0192f3a1-7c2e-7b4a-9f10-3d5e8a6b2c41",
      "name": "LYO-PART-0042",
      "city": "Lyon",
      "status": "DOWN",
      "created_at": "2026-09-14T08:12:00+00:00",
      "last_intervention": {
        "id": "0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10",
        "description": "Remplacement du module radio",
        "technician_identity": "Camille Martin",
        "priority": "HIGH",
        "created_at": "2026-10-07T09:30:00+00:00",
        "ended_at": null
      }
    }
  ],
  "meta": { "page": 1, "limit": 50, "total": 1284, "total_pages": 26 }
}
```

`last_intervention` vaut `null` pour une antenne sans historique. Une création étant refusée tant qu'une intervention est active, **l'intervention active est toujours la dernière** : `last_intervention.ended_at === null` signifie que l'antenne a une intervention en cours.

Les clés sont en snake_case, et toutes les dates sont converties **en UTC** puis écrites en ISO 8601, quel que soit le fuseau de la session PostgreSQL.

**Ordre.** Les antennes sont triées par `created_at` puis par `id`, tous deux croissants. L'ordre est **total**, puisque `id` est unique : deux antennes créées à la même seconde gardent toujours le même ordre, donc aucune antenne n'est vue deux fois ni oubliée d'une page à l'autre. Ce sont aussi les clés d'une future pagination par curseur (section 10) : en changer ne modifiera pas l'ordre vu par les clients.

**Cas limites.**

| Requête | Réponse | Raison |
|---|---|---|
| `city=` ou `status=` vide | `422` | Une valeur vide n'est pas un filtre : l'ignorer renverrait toutes les antennes, filtrer sur `''` une liste vide sans explication |
| `status` hors de `UP` et `DOWN`, y compris en minuscules | `422` | Le paramètre est validé comme une chaîne parmi les valeurs de l'enum, puis converti. Désérialisé directement en enum, il produirait un message trompeur (« should be of type int\|string ») contenant le nom de la classe PHP |
| `city` de plus de 100 caractères | `422` | Longueur de la colonne : aucune antenne ne peut correspondre |
| `page` au-delà de 46 116 860 184 273 879 | `422` | `intdiv(PHP_INT_MAX, 200)` : garde contre le dépassement d'entier du calcul de l'offset (un `500` sinon), pas une règle métier |
| Page au-delà de la dernière | `200`, `data: []`, `meta` exact | La page existe, elle est vide. Un `404` deviendrait aléatoire quand des antennes disparaissent entre deux appels ; `total_pages` indique où s'arrêter |
| Aucune antenne | `200`, `total: 0`, `total_pages: 0` | `ceil(0 / limit)` |
| Paramètre inconnu (`stauts=DOWN`) | Ignoré | Comportement par défaut de Symfony et convention HTTP (paramètres anti-cache, par exemple). Le rejeter demanderait de convertir l'exception du Serializer, qui sinon produirait un `500` |

### Création d'une intervention

Corps de la requête :

| Champ | Type | Contraintes |
|---|---|---|
| `description` | string | Obligatoire, non vide (une valeur faite d'espaces compte comme vide) |
| `technician_identity` | string | Obligatoire, non vide, 255 caractères maximum |
| `priority` | string | `LOW`, `MEDIUM` ou `HIGH`, en majuscules |

Les valeurs sont enregistrées telles qu'envoyées. Le corps doit être envoyé en JSON (`Content-Type: application/json`). Un champ inconnu (`created_at`, par exemple) est **ignoré**, comme un paramètre inconnu de la liste : `created_at` et `ended_at` sont toujours fixés par le serveur, et la réponse `201` montre les valeurs retenues.

Réponse **201** avec l'intervention créée, dont l'`id` sert ensuite à la clôture. L'antenne passe à `DOWN` dans la même transaction. `created_at` est fixé par le serveur, à la seconde, à partir d'une horloge injectée (`ClockInterface`), figée dans les tests.

**Erreurs possibles, dans l'ordre où elles sont vérifiées :**

| Étape | Code | Cas |
|---|---|---|
| Routage | `404` `not-found` | Identifiant d'antenne qui n'est pas un UUID en minuscules (la forme renvoyée par l'API). Rejeté par l'exigence de la route, **avant l'authentification** et sans aucune requête SQL |
| Authentification | `401` | Token absent ou invalide |
| Corps | `400` | Corps vide ou JSON malformé. Un corps vide donne `400` même sans `Content-Type` : Symfony vérifie qu'il y a un corps avant d'en vérifier le format |
| Corps | `415` | Corps non vide qui n'est pas déclaré en JSON (`text/plain`, formulaire, `Content-Type` absent) |
| Corps | `422` | Champ manquant, de mauvais type ou invalide, avec un élément par champ dans `violations` |
| Antenne | `404` `antenna-not-found` | Aucune antenne avec cet identifiant |
| Intervention active | `409` `active-intervention-exists` | L'antenne a déjà une intervention active ; rien n'est modifié |

Les chemins des violations (`propertyPath`) sont ceux de l'API, en snake_case (`technician_identity`), et `priority` est validé comme une chaîne parmi les valeurs de l'enum avant d'être converti : aucun nom de classe PHP n'apparaît dans un `422`.

**Ce qui se passe en cas de conflit.** La vérification renvoie le `409` avec l'identifiant de l'intervention active. Si la base lève quand même une violation de l'index partiel, le service la convertit en `409`, sans cet identifiant (`Antenna … already has an active intervention.`) : la transaction a été annulée, il n'est plus connu. Seule une violation de cet index est convertie ; toute autre violation d'unicité reste une erreur `500`.

- **La transaction PostgreSQL**, invalide après l'erreur, est annulée par `wrapInTransaction()` : la connexion, réutilisée d'une requête à l'autre en mode worker, repart propre.
- **Le gestionnaire d'entités Doctrine**, fermé par l'échec du `flush()` (et par `wrapInTransaction()` sur toute exception), n'est plus utilisé dans la requête : la réponse est construite à partir de l'exception. Avant la requête suivante, le noyau remet les services à zéro (`services_resetter`), et DoctrineBundle recrée un gestionnaire fermé. C'est vrai aussi avec le mode worker de FrankenPHP, utilisé en développement comme en production.

Aucun en-tête `Location` n'est renvoyé : l'énoncé ne prévoit pas de route de lecture d'une intervention seule, et la réponse contient déjà toute la ressource. Un `Location` pointant vers une URL inexistante serait une erreur ; ajouter une quatrième route sortirait du périmètre demandé.

### Clôture d'une intervention

Pas de corps de requête : **c'est le serveur qui fixe `ended_at`**, le client ne peut pas choisir l'heure de fin. Réponse **200** avec l'intervention clôturée. L'antenne repasse à `UP` dans la même transaction. `ended_at` vient de la même horloge injectée que `created_at`.

**Tout corps non vide est refusé en `400`**, y compris `{}` ou un corps fait d'espaces, avant toute requête SQL : la clôture n'a rien à recevoir, et un `ended_at` fourni laisserait croire qu'il a été retenu. La création, elle, attend un corps, dont elle ignore les champs inconnus comme la liste ignore les paramètres inconnus. Le bouton « Clôturer » de l'interface (section 8) ne doit donc envoyer aucun corps.

**Erreurs possibles, dans l'ordre où elles sont vérifiées :**

| Étape | Code | Cas |
|---|---|---|
| Routage | `404` `not-found` | Identifiant qui n'est pas un UUID en minuscules (la forme renvoyée par l'API). Rejeté par l'exigence de la route, **avant l'authentification** et sans aucune requête SQL |
| Authentification | `401` | Token absent ou invalide |
| Corps | `400` | Corps non vide |
| Intervention | `404` `intervention-not-found` | Aucune intervention avec cet identifiant |
| État | `409` `intervention-already-closed` | Intervention déjà clôturée ; rien n'est modifié |

**Requêtes exécutées**, dans une transaction (`wrapInTransaction()`) :

1. `SELECT … FROM intervention WHERE id = ?` : `404` si elle n'existe pas. Cette lecture sert seulement à trouver l'antenne.
2. `SELECT … FROM antenna WHERE id = ? FOR UPDATE` (`refresh()` avec verrou pessimiste) : **le même verrou que la création**. Les clôtures et les créations concurrentes sur une même antenne attendent ici, une par une.
3. `SELECT … FROM intervention WHERE id = ?` (`refresh()`) : l'intervention est **relue une fois le verrou obtenu**.
4. `close()` lève `InterventionAlreadyClosedException` si `ended_at` est déjà renseigné. Sinon, `UPDATE antenna SET status = 'UP'`, `UPDATE intervention SET ended_at = …`, puis `COMMIT`.

**Pourquoi lire l'intervention avant le verrou est sans danger.** Seule l'antenne est verrouillée, et l'intervention n'indique laquelle qu'une fois lue. Cette première lecture ne sert qu'à cela, et **l'antenne d'une intervention ne change jamais** (relation `readonly`, aucune route ne la modifie) : la lecture sans verrou donne donc toujours la bonne antenne. Seul l'**état** de l'intervention peut être périmé, si une autre requête la clôture entre-temps. D'où la relecture de l'étape 3 : en `READ COMMITTED`, elle voit le `ended_at` validé par le détenteur précédent du verrou. Un simple `find()` ne suffirait pas : il renvoie l'objet déjà chargé dans le gestionnaire d'entités sans relire la base. Sans cette relecture, la seconde clôture répond `200` et écrase la date de fin (contre-épreuve, section 6).

**Pas d'interblocage entre création et clôture.** Les deux opérations verrouillent d'abord la ligne de l'antenne. La seule autre ligne verrouillée est celle de l'intervention, par l'`UPDATE` de la clôture, qui tient déjà le verrou de l'antenne ; cet `UPDATE` ne touche pas la clé étrangère et ne pose donc aucun verrou sur l'antenne. Les verrous sont toujours pris dans le même ordre, antenne puis intervention : aucun cycle d'attente n'est possible.

### Format des erreurs

Toutes les erreurs suivent la RFC 9457 (*Problem Details*, `Content-Type: application/problem+json`) :

```json
{
  "type": "https://api.example/errors/active-intervention-exists",
  "title": "Active intervention already exists",
  "status": 409,
  "detail": "Antenna 0192f3a1-7c2e-7b4a-9f10-3d5e8a6b2c41 already has an active intervention (0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10)."
}
```

Le corps contient toujours exactement ces quatre champs, plus `violations` pour le 422, **quel que soit l'environnement** : ni `class`, ni `trace`, ni message interne, même avec `APP_DEBUG=1`. Les informations de débogage restent dans les journaux et le profileur.

| Code | `type` (préfixe `https://api.example/errors/`) | `title` | Cas |
|---|---|---|---|
| `400` | `bad-request` | `Bad Request` | JSON malformé ou corps vide à la création, corps envoyé à la clôture |
| `401` | `unauthorized` | `Unauthorized` | Token absent ou invalide |
| `404` | `not-found` | `Not Found` | Route inconnue, identifiant qui n'est pas un UUID en minuscules |
| `404` | `antenna-not-found` | `Antenna not found` | Antenne inexistante (erreur métier, levée par le service) |
| `404` | `intervention-not-found` | `Intervention not found` | Intervention inexistante (erreur métier, levée par le service) |
| `405` | `method-not-allowed` | `Method Not Allowed` | Méthode non prise en charge par la route (en-tête `Allow` conservé) |
| `409` | `active-intervention-exists` | `Active intervention already exists` | Intervention active déjà existante sur l'antenne |
| `409` | `intervention-already-closed` | `Intervention already closed` | Intervention déjà clôturée |
| `415` | `unsupported-media-type` | `Unsupported Media Type` | Corps qui n'est pas en JSON |
| `422` | `validation-failed` | `Validation Failed` | Données invalides, avec le détail champ par champ dans `violations` |
| `500` | `internal-server-error` | `Internal Server Error` | Erreur inattendue |

**Le champ `detail`.**

- Pour les erreurs métier (`antenna-not-found`, `intervention-not-found` et les deux 409), il donne le message métier, avec les identifiants concernés. Seul un 409 issu de la violation de l'index ne nomme pas l'intervention active, inconnue après l'annulation de la transaction.
- Pour le 422, il reprend les violations sous la forme `champ: message`, une par ligne.
- Dans tous les autres cas, il vaut le texte du statut (`Not Found`, `Internal Server Error`…). Les messages des exceptions techniques peuvent contenir des noms de classes, des URL ou des détails de base de données : ils ne sortent jamais de l'API.

Exemple de 422 :

```json
{
  "type": "https://api.example/errors/validation-failed",
  "title": "Validation Failed",
  "status": 422,
  "detail": "description: This value should not be blank.",
  "violations": [
    { "propertyPath": "description", "title": "This value should not be blank." }
  ]
}
```

Chaque violation ne contient que `propertyPath` et `title`. Symfony ajoute `template`, `parameters` et `type`, qui sont retirés : ce sont des détails internes, et `parameters.hint` nommait la propriété PHP d'un champ manquant (`technicianIdentity`).

Les erreurs hors de `/api` gardent le rendu standard de Symfony.

### Documentation OpenAPI

Swagger UI est servi sur `/api/doc`, la spécification **OpenAPI 3.1** sur `/api/doc.json`. Elle est aussi versionnée dans `docs/openapi.json`, régénérée par `make docs`. **`make test` échoue si ce fichier diffère de la spécification générée.** Les routes de la documentation ne figurent pas dans la spécification.

**Essayer une route d'écriture :** bouton « Authorize », saisir le token seul, sans le préfixe `Bearer` (`dev-token-change-me` en développement). Le schéma `bearerAuth` ne s'applique qu'au `POST` et au `PATCH` : la liste reste appelable sans token.

**Ce qui vient du code, et ce qui est écrit à la main.** NelmioApiDocBundle déduit les entrées du code :

- les routes et les paramètres de chemin, avec le format UUID imposé par l'exigence de la route ;
- les paramètres de la liste depuis `ListAntennasQuery` (`#[MapQueryString]`) : valeurs autorisées de `status`, bornes de `page` et `limit` (`Range`), longueur de `city`, valeurs par défaut des arguments du constructeur ;
- le corps de la création depuis `CreateInterventionRequest` (`#[MapRequestPayload]`) : champs obligatoires, `maxLength` de `technician_identity`, valeurs de `priority` (`Choice`). Les noms passent par le convertisseur snake_case du Serializer, comme dans l'API (`technician_identity`).

Les valeurs des enums de réponse (`AntennaStatus`, `InterventionPriority`) viennent des enums PHP, déclarés comme modèles Nelmio : aucune liste de valeurs n'est recopiée.

Nelmio ne peut pas analyser les tableaux construits par `ResourcePresenter` : **les schémas des réponses** (`Antenna`, `Intervention`, `AntennaList`, `ProblemDetails`) sont écrits à la main dans `config/packages/nelmio_api_doc.yaml`, de même que les codes d'erreur et les exemples, en attributs `#[OA\Response]` sur les contrôleurs. Deux exceptions à l'inférence :

- le corps de la création est déclaré obligatoire (`#[OA\RequestBody(required: true)]`). L'argument du contrôleur est nullable pour transformer un corps vide en `400`, et Nelmio en déduisait un corps facultatif, et même `null` ;
- la contrainte `NotBlank(normalizer: 'trim')` n'a pas d'équivalent JSON Schema : la documentation indique le champ obligatoire, mais pas qu'une valeur faite d'espaces est refusée.

**Preuve que la spécification décrit les vraies réponses.** Dans les tests, le client HTTP (`OpenApiValidatingBrowser`) valide **chaque réponse d'une opération documentée** contre `docs/openapi.json`, au moment même de la requête :

- le code renvoyé doit être documenté pour l'opération ;
- le type de média (`application/json` ou `application/problem+json`) doit être documenté pour ce code ;
- les en-têtes obligatoires doivent être présents (`WWW-Authenticate` pour le `401`) ;
- le corps doit respecter le schéma (avec `opis/json-schema`). Les schémas interdisent tout champ non décrit (`additionalProperties: false`) : un `trace` ou un `class` qui fuirait ferait échouer le test.

Toutes les réponses produites par les tests sont validées, et chacun des 14 couples opération et code documentés est produit au moins une fois. Seules deux requêtes ne sont pas validées, parce qu'elles visent des routes inexistantes (`/api/unknown`, `/unknown`), de même que les requêtes de la page de documentation elle-même. Chaque exemple de la spécification est aussi validé contre son schéma.

**Codes documentés par route :**

| Route | Codes |
|---|---|
| `GET /api/antennas` | `200`, `422` |
| `POST /api/antennas/{antennaId}/interventions` | `201`, `400`, `401`, `404` (`not-found`, `antenna-not-found`), `409` (vérification ou index), `415`, `422` |
| `PATCH /api/interventions/{id}/close` | `200`, `400`, `401`, `404` (`not-found`, `intervention-not-found`), `409` |

Le `405` et le `500` ne sont pas documentés par opération. Le `405` concerne une méthode qu'aucune opération ne décrit, et le `500` n'est pas une réponse prévue ; les deux restent décrits dans le tableau des erreurs ci-dessus.

**Aucune ressource externe.** Par défaut, NelmioApiDocBundle charge Swagger UI depuis jsDelivr (`assets_mode: cdn`), et le mode `offline` y prend encore le logo. Le mode `bundle` le sert depuis l'application : AssetMapper expose les fichiers du bundle directement depuis `vendor/`, sous `/assets/bundles/nelmioapidoc/`. La page ne dépend donc pas de `public/bundles/`, ignoré par Git, et s'affiche sur un clone neuf dès que `composer install` a tourné (au démarrage du conteneur). L'image de production les compile avec `asset-map:compile`. Le validateur en ligne de Swagger UI est désactivé (`validatorUrl: null`). La version embarquée, Swagger UI 5.33, prend en charge OpenAPI 3.1.

**Pourquoi 409 et non 422 pour la double intervention :** le payload est valide, c'est l'**état actuel de la ressource** qui empêche l'opération. C'est la définition même de 409 Conflict.

---

## 5. Exemples d'appels `curl`

Les exemples utilisent [`jq`](https://jqlang.org/) pour extraire les identifiants.

```bash
API=http://localhost:8080/api
TOKEN=dev-token-change-me
```

**Lister les antennes de Lyon actuellement en panne :**

```bash
curl -s "$API/antennas?city=Lyon&status=DOWN&limit=10" | jq
```

**Récupérer l'identifiant d'une antenne `UP` :**

```bash
ANTENNA_ID=$(curl -s "$API/antennas?status=UP&limit=1" | jq -r '.data[0].id')
```

**Créer une intervention (201) et garder son identifiant :** les en-têtes de la réponse, dont `HTTP/1.1 201 Created`, s'affichent ; l'`id` est conservé pour la clôture.

```bash
INTERVENTION_ID=$(curl -s -D /dev/stderr -X POST "$API/antennas/$ANTENNA_ID/interventions" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"description": "Remplacement du module radio", "technician_identity": "Camille Martin", "priority": "HIGH"}' \
  | jq -r '.id')
echo "$INTERVENTION_ID"
```

**Recréer une intervention sur la même antenne (409) :**

```bash
curl -s -X POST "$API/antennas/$ANTENNA_ID/interventions" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"description": "Second passage", "technician_identity": "Alex Durand", "priority": "LOW"}' | jq
```

**Créer sans token (401) :**

```bash
curl -s -X POST "$API/antennas/$ANTENNA_ID/interventions" \
  -H "Content-Type: application/json" \
  -d '{"description": "Test", "technician_identity": "Alex Durand", "priority": "LOW"}' | jq
```

**Envoyer une priorité invalide (422) :**

```bash
curl -s -X POST "$API/antennas/$ANTENNA_ID/interventions" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"description": "Test", "technician_identity": "Alex Durand", "priority": "URGENT"}' | jq
```

**Clôturer l'intervention active (200), puis une seconde fois (409) :**

```bash
curl -s -X PATCH "$API/interventions/$INTERVENTION_ID/close" -H "Authorization: Bearer $TOKEN" | jq
curl -s -X PATCH "$API/interventions/$INTERVENTION_ID/close" -H "Authorization: Bearer $TOKEN" | jq
```

**Démonstration manuelle de la concurrence :** 25 créations lancées en parallèle sur la même antenne `UP` donnent toujours exactement un `201` et 24 `409`.

```bash
ANTENNA_ID=$(curl -s "$API/antennas?status=UP&limit=1" | jq -r '.data[0].id')
seq 25 | xargs -P 25 -I{} curl -s -o /dev/null -w "%{http_code}\n" -X POST "$API/antennas/$ANTENNA_ID/interventions" \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"description": "Course", "technician_identity": "Tech {}", "priority": "MEDIUM"}' | sort | uniq -c
#       1 201
#      24 409
```

---

## 6. Tests et qualité

```bash
make test
```

Cette commande enchaîne :

- **La vérification de la documentation** : la spécification générée doit être identique à `docs/openapi.json` (sinon : `make docs`) ;
- **PHPUnit** : tests d'intégration via `WebTestCase`, exécutés contre une **vraie base PostgreSQL** de test (`<base>_test`), dont le schéma est créé **par les migrations**. Des tests `KernelTestCase` écrivent aussi directement en SQL, sans passer par le code : ils vérifient que l'index partiel, chaque contrainte `CHECK` et la clé étrangère refusent les écritures invalides, chacun identifié par son nom (`tests/Database/DatabaseConstraintsTest.php`). Chaque test s'exécute dans une transaction annulée à la fin (DAMADoctrineTestBundle). Les données sont créées avec Foundry ; les mêmes factories alimentent les fixtures de démonstration (DoctrineFixturesBundle).
- **PHPStan** au niveau maximal, avec les extensions Symfony et Doctrine. L'extension Doctrine charge le vrai gestionnaire d'entités (`objectManagerLoader`, `tests/object-manager.php`) : chaque requête DQL est vérifiée contre le mapping, et le type de ses résultats est déduit.
- **PHP-CS-Fixer** en mode vérification (règles `@Symfony` et `declare_strict_types`).

La commande s'arrête au premier outil en échec, avec un code de sortie non nul. Sa sortie ne contient aucune ligne de journal : les erreurs 4xx provoquées par les tests sont journalisées au niveau `info`, sous le seuil d'affichage, alors qu'une erreur 5xx reste en `CRITICAL`.

**Cache de production.** Sans débogage, Symfony ne recompile jamais le conteneur : un cache `prod` construit avant l'ajout de l'écouteur d'erreurs le laisse de côté, et un 500 sort alors au format par défaut, message interne compris (reproduit, puis corrigé par `cache:clear --env=prod`). Tout déploiement doit donc reconstruire le cache, comme le fait l'image de production.

**Isolation de la base de test.**

- La base `_test` est supprimée, recréée puis migrée à chaque `make test`. Chaque commande console reçoit à la fois `APP_ENV=test` et `--env=test` : la suppression ne peut pas viser la base de développement, même si le conteneur définit `APP_ENV=dev`.
- Foundry n'utilise jamais `doctrine:schema:create`. Aucun test n'emploie `#[ResetDatabase]`, et le mode de réinitialisation est fixé à `migrate` au cas où il le serait un jour.
- `make test` compile le conteneur de test (`cache:warmup`) avant PHPStan : l'analyse ne dépend pas de l'exécution préalable de PHPUnit.

### Couverture

| Test | Vérifications |
|---|---|
| **Création nominale** *(exigé)* | `201`, corps exact contenant l'intervention et son `id`, `created_at` égal à l'heure de l'horloge figée, aucun en-tête `Location`, antenne passée à `DOWN` en base |
| **Double intervention active** *(exigé)* | `409` Problem Details au corps exact, une seule intervention active en base et aucune nouvelle ligne, statut inchangé |
| Garantie de la base | Une insertion SQL directe d'une seconde intervention active lève une violation de l'index `uniq_active_intervention_per_antenna`, identifié par son nom ; il reste ensuite une seule intervention active. L'insertion fautive tourne dans un savepoint, pour que l'erreur n'annule pas la transaction DAMA du test. Contre-épreuve : l'index supprimé dans la transaction du test, l'insertion passe et le test échoue |
| Contraintes de la base | En SQL direct, chaque écriture invalide est refusée par sa contrainte, identifiée par son nom et son SQLSTATE, et rien n'est écrit : `status` hors de l'enum (`'down'`, en minuscules pour tenir dans le `varchar(4)` et viser le `CHECK`, pas la longueur) → `chk_antenna_status` ; `priority` hors de l'enum (`URGENT`) → `chk_intervention_priority` ; `ended_at` antérieur à `created_at` → `chk_intervention_ended_after_created` (`23514`). Supprimer une antenne qui a une intervention → `fk_d11814abb6fc8a64` (`23503`, `ON DELETE RESTRICT`), l'antenne et son intervention existent toujours. Contre-épreuve : ces contraintes supprimées dans la transaction du test, les quatre tests échouent |
| Clôture nominale | `200`, corps exact, `ended_at` égal à l'heure de l'horloge figée, en réponse et en base, antenne repassée à `UP` en base |
| Double clôture | `409` `intervention-already-closed` au corps exact ; la seconde clôture, une heure plus tard, laisse `ended_at` inchangé en base |
| Cycle complet | Création, clôture, puis nouvelle création sur la même antenne : `201`, `200`, `201`, une seule intervention active, antenne `DOWN` |
| Corps de la clôture | `400` pour un `ended_at` fourni, `{}` et un corps fait d'espaces ; intervention toujours active, antenne toujours `DOWN` |
| Clôture refusée | Intervention inexistante : `404` `intervention-not-found` au corps exact. Identifiant qui n'est pas un UUID : `404` générique, même sans token, sans aucune requête SQL. Sans token ou avec un token inconnu : `401` au corps exact, rien de modifié |
| Authentification | De bout en bout sur la route de création : `401` sans token, avec `Bearer ` vide, avec le schéma `Basic` (`WWW-Authenticate: Bearer`) et avec un token inconnu (`Bearer error="invalid_token"`), au corps exact ; aucun cookie ; le token n'apparaît ni dans le corps ni dans les en-têtes. Un token valide atteint le contrôleur |
| Gestionnaire de token | Token valide accepté, token inconnu refusé, jamais de token vide accepté même si `API_TOKENS` est vide ou mal formée, token absent du message et de la trace |
| Règles d'accès | Dans l'`access_control` : `GET`/`HEAD` publics sous `/api/`, toute autre méthode (y compris `PUT` et `DELETE`) exige un token ; pare-feu sans état. En HTTP, une méthode sans route reçoit `405` du routage, qui passe avant le pare-feu : la règle protège les routes d'écriture, présentes et futures |
| Validation de la création | Un test par cas : `description` vide ou faite d'espaces, `technician_identity` vide ou de 256 caractères (255 accepté), `priority` hors de l'enum ou en minuscules, mauvais type, `null`, champ manquant, `{}`, `[]`. `422` avec les chemins en snake_case, aucun nom de classe, rien d'écrit en base |
| Corps de la création | `400` pour un JSON malformé et un corps vide (avec ou sans `Content-Type`) ; `415` pour `text/plain`, un formulaire ou l'absence de `Content-Type` |
| Violation de l'index | Pendant le `flush()`, un écouteur insère une intervention active concurrente : la vraie violation de l'index PostgreSQL donne un `409` sans rien écrire. La requête suivante, sur le même noyau sans redémarrage (`disableReboot()`, comme dans la boucle du mode worker), crée normalement |
| Ressource introuvable | Antenne inexistante : `404` `antenna-not-found` au corps exact. Identifiant qui n'est pas un UUID : `404` générique du routage, même sans token, et aucune requête SQL (compteur du profileur) |
| Liste | Forme exacte d'un élément (snake_case, dates converties en UTC, `last_intervention` à `null` sans historique), filtres `city` et `status`, `meta`, page au-delà de la dernière, accès sans token |
| Ordre de la liste | Parcours de toutes les pages sur des `created_at` identiques : aucun doublon, aucun oubli |
| Dernière intervention | La plus récente ; à `created_at` égal, celle de plus grand `id`. Le test insère la plus récente en premier : sans `id DESC`, il échoue |
| Absence de N+1 | Le profileur, activé en test sans collecte par défaut, compte **exactement trois requêtes** pour une page de plusieurs antennes ayant chacune un historique |
| Validation de la liste | `422` pour `status=FOO`, `status=down`, `status=`, `city=`, `city` trop long, `limit=5000`, `limit=0`, `limit=abc`, `page=0` et une `page` qui ferait déborder l'offset ; aucun nom de classe dans la réponse |
| Contrat OpenAPI | Chaque réponse des tests d'une opération documentée est validée contre `docs/openapi.json` (code, type de média, en-têtes obligatoires, schéma du corps). Les tests du validateur prouvent qu'il refuse un champ en trop, une valeur hors enum, un code ou un type de média non documenté, un `WWW-Authenticate` absent. Chaque exemple respecte son schéma |
| Documentation | `/api/doc` ne charge que des fichiers servis par l'application, tous en `200` ; `/api/doc.json` est identique à `docs/openapi.json`, en OpenAPI 3.1, limité aux trois routes, avec `bearerAuth` sur le `POST` et le `PATCH` seulement |
| Page de supervision | `/` répond `200` avec les URLs de l'API en attributs `data-*`, sans aucune donnée d'antenne ni aucun token dans le HTML ; la feuille Bootstrap est servie par AssetMapper, et la page ne contient aucune URL `https://` |
| Niveaux de journal | `400`, `404`, `405`, `415` et `422` journalisés en `info` ; une `HttpException` `500` ou `503` et une exception inattendue en `critical`. Le test exécute le vrai journaliseur d'erreurs de Symfony avec la configuration de l'application, seule la sortie est remplacée |
| Fumée | L'application démarre en environnement `test`, sur la base `_test`, dont le schéma vient des migrations |

**Transactions et DAMA.** Dans les tests, la transaction du service est imbriquée dans celle de DAMA, sous la forme d'un *savepoint*. Le verrou `FOR UPDATE`, l'annulation jusqu'au *savepoint* et la violation réelle de l'index s'y comportent comme en production. Trois comportements ne peuvent pas être testés dans un seul processus : l'attente d'une requête sur le verrou d'une autre, la visibilité d'une ligne validée par une autre transaction, et un vrai `COMMIT`. Ils sont prouvés par les expériences ci-dessous.

**Sur la concurrence réelle :** PHPUnit s'exécute dans un seul processus et ne peut pas reproduire deux requêtes réellement simultanées. Le test « Garantie de la base » prouve que l'invariant tient quel que soit l'ordre d'arrivée des requêtes. Les expériences suivantes, menées sur le serveur de développement (FrankenPHP en mode worker), montrent le comportement de bout en bout :

- **25 créations simultanées** sur une même antenne `UP` (commande de la section 5), répétées sur 5 antennes : chaque fois exactement un `201` et 24 `409`, une seule intervention active en base, l'antenne à `DOWN`. Les 24 refus viennent tous de la vérification sous verrou.
- **Contre-épreuve sans le verrou** (retiré temporairement) : toujours un seul `201`, mais 1 puis 4 requêtes sur 25 ont passé la vérification en même temps qu'une autre, et c'est l'index qui les a refusées. Les requêtes se chevauchent donc réellement, et le verrou est bien ce qui les met en file.
- **Insertion SQL directe**, dans une transaction `psql` laissée ouverte : elle n'échappe pas au verrou. La vérification de la clé étrangère verrouille la ligne de l'antenne (`FOR KEY SHARE`), ce qui est incompatible avec `FOR UPDATE` : la requête de l'API attend le `COMMIT`, puis sa vérification voit la ligne et renvoie le `409` avec son identifiant.
- **Réouverture d'une intervention close** par un `UPDATE … SET ended_at = NULL`, laissé ouvert dans `psql` : cette écriture ne touche pas la clé étrangère et ne verrouille pas l'antenne. La requête de l'API passe la vérification, attend sur l'index jusqu'au `COMMIT` (4,9 s), puis reçoit le `409` issu de la violation de l'index. Les 50 requêtes suivantes, sur les workers, aboutissent normalement (`201` et `200`), sans aucune erreur dans les journaux.
- **Clôture concurrente tenue ouverte dans `psql`** : `BEGIN`, `SELECT … FOR UPDATE` sur l'antenne, `ended_at` fixé à 10:00:00 et antenne à `UP`, puis `COMMIT` cinq secondes plus tard. Le `PATCH`, lancé pendant ce temps, attend 4,2 s sur le verrou, puis reçoit le `409` `intervention-already-closed` juste après le `COMMIT` ; `ended_at` vaut toujours 10:00:00.
- **Contre-épreuve sans la relecture** (`refresh()` de l'intervention retiré temporairement) : même attente, puis un `200`, et `ended_at` est **écrasé** par l'heure du `PATCH`. L'intervention lue avant le verrou était périmée ; la relecture est bien ce qui protège la date de fin.
- **25 clôtures simultanées** d'une même intervention, répétées 3 fois : chaque fois un `200` et 24 `409` `intervention-already-closed`, et le `ended_at` en base est celui de la réponse `200`.
- **Créations et clôtures mêlées** : 50 processus lancent 2 000 requêtes au hasard sur 5 antennes (2 `DOWN`, 3 `UP` au départ), chaque clôture visant la dernière intervention connue, parfois déjà clôturée. Résultat : 158 `201`, 156 `200` et 1 686 `409`. Ensuite, sur toute la table, aucune antenne `UP` n'a d'intervention active et aucune antenne `DOWN` n'en est dépourvue. Aucune ligne `deadlock detected` ni aucune autre erreur dans le journal PostgreSQL : tous les `409` viennent des vérifications sous verrou, aucun de l'index.

---

## 7. Modèle de données

### `antenna`

| Colonne | Type | Contraintes |
|---|---|---|
| `id` | `uuid` (v7) | PK |
| `name` | `varchar(255)` | NOT NULL |
| `city` | `varchar(100)` | NOT NULL |
| `status` | `varchar(4)` | NOT NULL, `CHECK (status IN ('UP','DOWN'))`, défaut `UP` |
| `created_at` | `timestamptz(0)` | NOT NULL |

Index :

- `(city, status)` : filtres de la liste et leur comptage ;
- `(created_at, id)` : ordre de la liste. La première page est lue directement dans l'index, sans tri (voir les mesures ci-dessous).

### `intervention`

| Colonne | Type | Contraintes |
|---|---|---|
| `id` | `uuid` (v7) | PK |
| `antenna_id` | `uuid` | NOT NULL, FK → `antenna(id)` `ON DELETE RESTRICT` |
| `description` | `text` | NOT NULL |
| `technician_identity` | `varchar(255)` | NOT NULL |
| `priority` | `varchar(6)` | NOT NULL, `CHECK (priority IN ('LOW','MEDIUM','HIGH'))` |
| `created_at` | `timestamptz(0)` | NOT NULL |
| `ended_at` | `timestamptz(0)` | NULL, `CHECK (ended_at IS NULL OR ended_at >= created_at)` |

Index :

- `UNIQUE (antenna_id) WHERE ended_at IS NULL` : garantie d'unicité de l'intervention active ;
- `(antenna_id, created_at)` : récupération de la dernière intervention. Il sert aussi la clé étrangère, d'où l'absence d'un index séparé sur `antenna_id`.

### Ce que Doctrine gère, et ce qui est écrit à la main

- **Les contraintes `CHECK`** ne sont pas générées par Doctrine : elles sont **écrites à la main dans la migration**, jamais via `columnDefinition` dans le mapping. Doctrine ne lit pas les `CHECK` existantes, donc `doctrine:migrations:diff` ne cherche pas à les supprimer.
- **L'index unique partiel** est déclaré dans le mapping de `Intervention`, avec l'option `where`. Doctrine le connaît, le génère, et un futur `doctrine:migrations:diff` ne le supprime pas. La condition est écrite `(ended_at IS NULL)`, **avec des parenthèses** : c'est la forme normalisée que PostgreSQL renvoie (`pg_get_expr`), et DBAL compare les deux chaînes à l'identique. Sans les parenthèses, chaque diff proposerait de supprimer puis de recréer l'index. Un filtre de schéma (`schema_filter`) a été écarté : il aurait caché l'index à Doctrine au lieu de le décrire.
- **L'index de la clé étrangère** que Doctrine ajoute d'office sur `antenna_id` a été retiré de la migration : PostgreSQL ne l'exige pas, et l'index `(antenna_id, created_at)` le couvre déjà. Le diff reste vide, car DBAL ajoute ce même index implicite au schéma lu depuis la base.

`doctrine:schema:validate` et `doctrine:migrations:diff` confirment que le mapping et la base sont synchronisés.

### Récupération de la dernière intervention, sans N+1

La liste s'exécute en **trois requêtes, quelle que soit la taille de la page**, et **aucune requête n'est faite par antenne** :

1. une requête DQL charge la page d'antennes filtrée ;
2. une requête de comptage alimente `meta.total` (et donc `meta.total_pages`). Elle partage le filtrage de la page, donc le total ne peut pas diverger de la page. Elle profite de l'index `(city, status)` quand la ville est filtrée ;
3. une requête SQL native récupère la dernière intervention de chacune des antennes de la page. Elle n'est pas lancée pour une page vide, qui ne coûte donc que deux requêtes :

```sql
SELECT DISTINCT ON (antenna_id) *
FROM intervention
WHERE antenna_id IN (:ids)
ORDER BY antenna_id DESC, created_at DESC, id DESC;
```

`DISTINCT ON` garde la première ligne de chaque antenne dans l'ordre demandé, donc l'intervention la plus récente. Les dates étant stockées à la seconde, deux interventions peuvent avoir le même `created_at` (une clôture suivie d'une création dans la même seconde) : `id DESC` les départage, puisque les UUID v7 sont ordonnés dans le temps. L'ordre des antennes entre elles est sans importance, l'assemblage se faisant en PHP. La requête est hydratée en entités : l'antenne de chaque intervention est déjà chargée par la première requête, Doctrine la reprend sans requête supplémentaire.

**Plan réel** (page de 200 antennes, deux interventions chacune) : un *Bitmap Index Scan* sur `(antenna_id, created_at)` sélectionne les 400 interventions de la page, puis PostgreSQL les trie en mémoire (*quicksort*), en **1,3 à 6,4 ms**. L'index sert à trouver les interventions de la page, pas à fournir l'ordre : trier quelques centaines de lignes ne coûte rien.

### Performances mesurées

Mesures sur **100 300 antennes et 200 534 interventions**, générées en SQL dans une transaction annulée à la fin. Temps médian de 30 appels traités par le Kernel en `prod` avec OPcache, sur Docker Desktop (WSL 2). Le temps HTTP comprend le PHP, qui coûte environ 0,3 ms par antenne renvoyée (hydratation, mise en forme, JSON).

Répartition uniforme (une antenne sur six `DOWN`) :

| Requête | Sans `(created_at, id)` | Avec |
|---|---|---|
| `city=Lyon&status=DOWN` | 26,6 ms | 29,9 ms |
| `city=Lyon` | 33,5 ms | 31,4 ms |
| Sans filtre, page 1 | 53,2 ms | 39,6 ms |
| Sans filtre, `limit=200` | 103,8 ms | 81,5 ms |
| Sans filtre, `page=2000` | 111,5 ms | 103,5 ms |

Répartition réaliste (1 % d'antennes `DOWN`, et 17 seulement à Nice sur 10 033) :

| Requête | Sans `(created_at, id)` | Avec |
|---|---|---|
| `status=DOWN` (« qu'est-ce qui est en panne ? ») | 67,4 ms | 69,0 ms |
| `city=Nice&status=DOWN` | 29,5 ms | 23,5 ms |

Ce que montrent les plans d'exécution :

- **Première page sans filtre :** sans l'index, PostgreSQL parcourt toute la table puis garde les 50 premières lignes (*top-N heapsort*, 25 ms) ; avec l'index, il lit 50 entrées et s'arrête (**0,2 ms**).
- **`status=DOWN` :** l'index `(city, status)` ne sert pas, `status` n'étant pas sa première colonne. Avec l'index `(created_at, id)`, PostgreSQL le parcourt dans l'ordre et s'arrête après 50 antennes `DOWN` (13 ms, contre 17 ms pour un parcours complet suivi d'un tri). Le temps HTTP est dominé par le comptage, qui parcourt toute la table (15 à 28 ms).
- **Ville presque sans panne :** le planificateur garde `(city, status)` puis trie les 17 lignes (0,2 ms). Parcourir `(created_at, id)` l'obligerait à lire toute la table pour ne pas trouver 50 lignes, et il ne le fait pas.
- **Pages lointaines :** `OFFSET` oblige à lire puis jeter toutes les lignes qui précèdent la page. Avec ou sans l'index, `page=2000` reste autour de **100 ms** (tri sur disque de 100 000 lignes, ou parcours de 100 000 entrées d'index). Voir la section 10.
- **Comptage :** 2 à 4 ms quand l'index `(city, status)` s'applique, 15 à 28 ms sinon (parcours de toute la table).

---

## 8. Interface de supervision

Page unique (`/`, `http://localhost:8080`) rendue par **Twig**, stylée avec **Bootstrap 5** (CSS uniquement), qui consomme l'API en **JavaScript avec `fetch` natif**. La consigne limite cette partie à **45 minutes** : l'interface a demandé environ **13 minutes de développement assisté par Claude Code** (génération du code, mesurée par les horodatages des commits), sans compter la relecture des plans ni la vérification manuelle dans le navigateur décrite plus bas.

**Structure.**

- **Aucune donnée d'antenne n'est rendue côté serveur.** La route `/` rend `templates/dashboard.html.twig` par le `TemplateController` de Symfony (déclaré dans `config/routes.yaml`, sans classe PHP) : la structure de la page, un `<tbody>` vide et les URLs de l'API, générées par `path()` et transmises par des attributs `data-*`. Tout le contenu est chargé par `fetch` depuis `GET /api/antennas`.
- **URL de clôture sans fragment écrit en dur.** La route exige un UUID, donc `path()` refuse un marqueur comme `{id}`. Twig génère l'URL avec un UUID v4 fixe (`00000000-0000-4000-8000-000000000000`, transmis lui aussi en `data-*`), que le JavaScript remplace par l'identifiant de l'intervention.
- **Trois modules natifs servis par AssetMapper**, sans Node.js ni étape de build : `assets/api-client.js` (requêtes, erreurs), `assets/antenna-table.js` (rendu du tableau), `assets/app.js` (initialisation, token, filtres, pagination, bandeau).

**Aucun CDN.**

- Seule la feuille de style est installée (`importmap:require bootstrap/dist/css/bootstrap.min.css`), sans le JavaScript de Bootstrap ni Popper : la page n'utilise aucun composant interactif.
- `assets/vendor/` est **versionné** : la recette AssetMapper l'ignore dans Git, mais `composer install` lance `importmap:install`, qui télécharge depuis jsDelivr tout fichier absent. Versionné, le fichier est déjà présent et un clone neuf fonctionne sans accès à Internet. `assets/vendor/installed.php`, réécrit par AssetMapper, est exclu de PHP-CS-Fixer comme `importmap.php`.
- Le polyfill `es-module-shims`, que `importmap()` charge par défaut depuis ga.jspm.io pour les navigateurs sans import maps, est désactivé (`importmap_polyfill: false`) : tous les navigateurs actuels les prennent en charge. Le bloc *hot reload* de FrankenPHP, qui chargeait deux scripts depuis jsDelivr, est retiré de `base.html.twig`. Un test vérifie que la page ne contient aucune URL `https://`.

**Comportement.**

- **Tableau :** nom, ville, statut, puis description, technicien, priorité et date de la dernière intervention (`—` sans historique). Statut en badge vert (`UP`) ou rouge (`DOWN`), priorité en badge gris (`LOW`), orange (`MEDIUM`) ou rouge (`HIGH`), **toujours avec le texte**. Dates au format français, dans l'heure locale du navigateur (`Intl.DateTimeFormat('fr-FR')`), à partir des dates UTC de l'API.
- **Bouton « Clôturer »** affiché si `last_intervention.ended_at === null`. Pendant le `PATCH`, il est désactivé et affiche un spinner. La requête n'envoie **ni corps ni `Content-Type`** (l'API refuse tout corps en `400`), seulement l'en-tête `Authorization`.
- **Aucune règle métier dans le navigateur.** Après un `200`, un `404` ou un `409`, la liste est **rechargée depuis l'API** : le passage à `UP` est celui calculé par le serveur, jamais déduit en JavaScript. Après un `401`, rien n'a changé côté serveur : le bouton est simplement réactivé.
- **Token API :** saisi dans un champ `password` (`autocomplete="off"`), conservé en `sessionStorage` (effacé à la fermeture de l'onglet) et envoyé uniquement sur la requête d'écriture. Il n'est **jamais injecté dans le template** ni écrit dans la console.
- **Erreurs :** le bandeau Bootstrap `alert` affiche toujours « `status` : `detail` » de la réponse Problem Details.

  | Réponse | Bandeau |
  |---|---|
  | `200` | vert : « Intervention clôturée. », puis rechargement |
  | `401` | rouge : « 401 : Unauthorized — token API absent ou invalide. » (le `detail` de l'API, complété en français) |
  | `404` | rouge : « 404 : Intervention … not found. », puis rechargement |
  | `409` | orange : « 409 : Intervention … is already closed. » (clôturée entre-temps, par exemple par un autre technicien), puis rechargement |
  | Autre | rouge : « `status` : `detail` », ou le texte du statut HTTP si la réponse n'est pas du JSON ; « API injoignable. » si le réseau échoue |

- **Filtres :** un champ ville (égalité stricte, comme l'API, limité à 100 caractères) et une liste de statuts (Tous, `UP`, `DOWN`, dont les options viennent de l'enum `AntennaStatus`). Le filtre s'applique à la **validation du formulaire** (bouton « Filtrer » ou touche Entrée), jamais à chaque frappe, et ramène à la page 1. L'API refuse un filtre vide en `422` : `city` n'est envoyé que s'il est non vide après suppression des espaces autour, et `status` que si une valeur autre que « Tous » est choisie. Précédent et Suivant utilisent les filtres validés, pas une saisie en cours.
- **Pagination :** « Page x sur y » à partir de `meta.total_pages`, « Aucun résultat » et « Aucune antenne ne correspond à la recherche. » quand il vaut 0. Précédent et Suivant sont désactivés aux extrémités.
- **Réponses dans le désordre :** chaque chargement de la liste annule le précédent (`AbortController`). Une réponse lente ne peut donc jamais écraser une réponse plus récente, et une requête annulée n'affiche aucune erreur.
- **État conservé après une clôture :** le rechargement garde les filtres et la page courante. Si cette page s'est vidée (par exemple après la clôture de la dernière antenne de la page 2 sous le filtre `DOWN`), la dernière page existante est rechargée.
- **Sécurité du rendu :** les données sont insérées avec `textContent` et `createElement`, jamais avec `innerHTML`, pour se prémunir des injections XSS.
- **Données de démonstration :** la première page contient des antennes `DOWN` (la première en 3ᵉ ligne), donc des boutons « Clôturer » dès l'ouverture.

**Tests.** `tests/Dashboard/DashboardPageTest.php` vérifie que `/` répond `200`, que les URLs de l'API sont dans les attributs `data-*`, que le HTML ne contient ni le nom, ni la ville, ni l'identifiant d'une antenne existante, ni aucune valeur de `API_TOKENS`, et que la feuille Bootstrap est servie par AssetMapper sans aucune URL externe. Le test vérifie aussi que le champ ville est limité à 100 caractères, que les statuts proposés sont `""`, `UP` et `DOWN`, et que Précédent et Suivant sont désactivés tant que le JavaScript n'a pas reçu `total_pages`.

### Vérification dans le navigateur

Le JavaScript n'a **pas de test automatisé** : le projet n'utilise pas Node.js. Son comportement est vérifié par la procédure suivante, **exécutée dans Chrome avant la livraison**, toutes étapes conformes. Ouvrir `http://localhost:8080` avec les outils de développement, onglet Réseau.

Les étapes de clôture (3, 4, 12, 13) **modifient les données** : `make fixtures` les remet à l'état initial, et il est relancé juste avant les étapes qui dépendent du nombre exact d'antennes `DOWN`.

0. `make fixtures`, puis recharger la page.

**Tableau et clôture**

1. **401** : champ « Token API » vide, cliquer « Clôturer » sur une ligne `DOWN`. Attendu : bandeau rouge « 401 : Unauthorized — token API absent ou invalide. », le bouton redevient actif.
2. **Requête de clôture** : dans l'onglet Réseau, ouvrir le `PATCH`. Attendu : aucun corps, aucun en-tête `Content-Type`, seulement `Authorization` quand un token est saisi.
3. **Clôture** : saisir `dev-token-change-me`, cliquer « Clôturer ». Attendu : spinner dans le bouton désactivé, bandeau vert « Intervention clôturée. », la ligne passe à `UP` sans bouton, et un `GET` suit le `PATCH`.
4. **Clôture concurrente** : ouvrir la page dans deux onglets, clôturer la même antenne dans le premier puis dans le second. Attendu dans le second : bandeau orange « 409 : Intervention … is already closed. », puis la liste est rechargée.
5. **Token** : recharger la page (F5). Attendu : le token est conservé. Fermer l'onglet et rouvrir la page : le champ est vide.

**Filtres et pagination**

6. **Filtre** : ville `Lyon`, statut `DOWN`, touche Entrée. Attendu : 3 lignes, « Page 1 sur 1 », les deux boutons désactivés ; le `GET` contient `page=1&city=Lyon&status=DOWN`.
7. **Pas de requête à la frappe** : modifier la ville sans valider. Attendu : aucun `GET`.
8. **Filtres vides omis** : ville faite d'espaces, statut « Tous », « Filtrer ». Attendu : le `GET` ne contient que `page=1` ; « Page 1 sur 6 ».
9. **Aucun résultat** : ville `Nulle`, valider. Attendu : « Aucune antenne ne correspond à la recherche. », « Aucun résultat », les deux boutons désactivés.
10. **Extrémités** : sans filtre, Suivant jusqu'à « Page 6 sur 6 ». Attendu : Suivant désactivé en page 6, Précédent désactivé en page 1.
11. `make fixtures` (52 antennes `DOWN`), recharger la page et ressaisir le token. **Retour à la page 1** : aller en page 3, statut `DOWN`, valider. Attendu : « Page 1 sur 2 ».
12. **Page vidée** : filtre `DOWN`, aller en page 2 (2 antennes) et clôturer les deux. Attendu : après la seconde clôture, « Page 1 sur 1 », filtre `DOWN` toujours appliqué.
13. **État conservé** : filtre `Lyon`, page 1, clôturer une antenne. Attendu : le `GET` qui suit contient toujours `city=Lyon`.
14. **Annulation** : dans l'onglet Réseau, limitation « 3G lente » (simplement « 3G » dans les versions récentes de Chrome). Sans filtre, cliquer deux fois très vite sur Suivant. Attendu : la première requête est marquée « (canceled) », aucun bandeau d'erreur, « Page 3 sur 6 ».

Terminer par `make fixtures` pour restaurer les données de démonstration.

La **création** d'intervention n'est pas proposée dans l'interface, ce que le sujet ne demande pas : elle se fait par `curl` ou depuis Swagger UI.

---

## 9. Arbitrages

| Sujet | Décision | Alternative écartée et raison |
|---|---|---|
| Framework | Symfony 7.4 LTS, sans API Platform | Laravel : propriétés Eloquent « magiques », moins adaptées au typage strict. API Platform : masque la logique métier |
| Concurrence | Index unique partiel + verrou pessimiste | Vérification applicative seule : vulnérable à la race condition. Verrou optimiste : impose un retry côté client pour aucun gain |
| Identifiants | UUID v7 | Entiers auto-incrémentés : ressources énumérables. UUID v4 : non ordonnés, moins efficaces en index |
| Enums | Enums PHP + `varchar` + `CHECK` | Type `ENUM` PostgreSQL : difficile à faire évoluer, mal géré par Doctrine |
| Dates | `timestamptz`, en UTC, objets immuables | `timestamp` sans fuseau : source de bugs aux changements d'heure |
| Index de la dernière intervention | `(antenna_id, created_at)` géré par Doctrine. Il sélectionne les interventions de la page ; PostgreSQL les trie ensuite en mémoire, quelques centaines de lignes au plus | Index `(antenna_id, created_at DESC)` : Doctrine ne sait pas déclarer le sens `DESC`, il faudrait l'écrire à la main, et le mapping ne décrirait plus la base réelle. Le plan mesuré n'y gagnerait rien |
| Ordre de la liste | `created_at` puis `id`, croissants, avec l'index `(created_at, id)` : ordre total, première page lue sans tri, mêmes clés qu'une future pagination par curseur | `id` seul : ordre d'insertion, sans lien avec `created_at` quand les dates sont importées. Tri sans index : la première page sans filtre trie toute la table |
| Liste en trois requêtes | Page (DQL), total (DQL, même filtrage que la page), dernières interventions (SQL natif `DISTINCT ON`), assemblées en PHP | Jointure sur la dernière intervention : sous-requête corrélée par antenne. Chargement paresseux : une requête par antenne (N+1) |
| Validation des filtres | DTO et `#[MapQueryString]`, avec un `422` explicite (Symfony renvoie `404` par défaut) | Paramètres lus à la main dans la requête : validation dispersée, erreurs hors du format Problem Details |
| Transaction de la création | `wrapInTransaction()` : verrou, vérification, insertion, `flush()` et `COMMIT`. Sur exception, annulation et fermeture du gestionnaire d'entités, recréé avant la requête suivante par la remise à zéro des services | Transaction gérée à la main pour garder le gestionnaire ouvert sur les erreurs métier : plus de code pour un gestionnaire que la requête n'utilise plus, et qu'un `flush()` en échec fermerait de toute façon |
| Violation de l'index | Convertie en `409` seulement si elle vient de `uniq_active_intervention_per_antenna` | Toute `UniqueConstraintViolationException` en `409` : une autre contrainte d'unicité serait masquée en conflit métier |
| Validation du corps | DTO et `#[MapRequestPayload(acceptFormat: 'json')]` ; argument facultatif pour qu'un corps vide donne `400` ; `priority` validé comme chaîne puis converti ; `NotBlank` appliqué après suppression des espaces, valeurs enregistrées telles qu'envoyées | Formulaires acceptés : second format d'entrée non documenté. Corps vide laissé à Symfony : `422` sans `violations`. Enum désérialisé directement : message trompeur contenant le nom de la classe PHP |
| Noms des champs | Convertisseur `camel_case_to_snake_case` du Serializer, global : snake_case dans l'API, camelCase en PHP, y compris dans les chemins des violations | `#[SerializedName]` sur chaque propriété : les erreurs de type garderaient le nom PHP (`technicianIdentity`) |
| Identifiants dans l'URL | Exigence `Requirement::UUID` sur les routes de création et de clôture : `404` du routage, avant l'authentification et sans requête SQL | Laisser le résolveur d'UUID rejeter l'identifiant : l'URL malformée passerait le pare-feu, et une requête sans token recevrait `401` au lieu de `404` |
| Heures de création et de clôture | `ClockInterface` (symfony/clock) injectée, figée par `mockTime()` dans les tests | `new DateTimeImmutable()` dans le service : tests non déterministes |
| DTO | Exclus de l'enregistrement automatique des services | Laissés dans `App\` : Symfony tente de les construire comme services et échoue sur leurs arguments `string` |
| Index partiel | Déclaré dans le mapping (`where`) | Filtre de schéma : Doctrine ignorerait l'index au lieu de le connaître |
| Immuabilité des entités | Aucun setter ; `readonly` sur les chaînes, les enums et la relation, pas sur l'`id` ni sur `created_at` | `readonly` partout : Doctrine compare une propriété `readonly` à l'identique (`!==`) et refuse de réhydrater un objet égal mais distinct (`Uuid`, `DateTimeImmutable`), ce qui casse le chargement paresseux et `refresh()` |
| Factories et fixtures | Foundry et DoctrineFixturesBundle, dans `src/Factory` et `src/DataFixtures`. Ces dossiers sont exclus du chargement automatique des services, et les fixtures ne sont déclarées qu'en `dev` et en `test` : le conteneur de production ne charge jamais ces classes, qui dépendent de paquets absents d'un `composer install --no-dev` | Dans `tests/` : les fixtures du code applicatif dépendraient de l'espace de noms des tests, que l'image de production n'embarque pas |
| Construction des données de test | Les factories passent par le constructeur et par `close()`. `endedAt` est un attribut « extra » de Foundry, transmis à `close()` | Forcer les propriétés par réflexion (`alwaysForce`) : on pourrait fabriquer un état que l'application refuse, comme une antenne `DOWN` sans intervention active |
| Données de démonstration | Graine Faker fixe et dates passées fixes : jeu reproductible. Toute intervention créée ensuite par l'API sera toujours la plus récente de son antenne | Dates relatives à « maintenant » : le jeu changerait à chaque chargement, et une date tirée dans le futur ferait échouer la clôture (`CHECK (ended_at >= created_at)`) |
| Bascule du statut | Dans l'entité `Intervention` : le constructeur passe l'antenne à `DOWN`, `close()` la repasse à `UP`. C'est toujours correct, puisque la création n'est autorisée que sans intervention active et que seule l'intervention active peut être clôturée | Bascule dans le service ou dans les factories : la règle serait écrite à plusieurs endroits, et un chemin d'écriture pourrait l'oublier |
| Clôture | `PATCH /close`, `ended_at` fixé par le serveur | `PATCH` générique avec `ended_at` dans le corps : le client pourrait choisir l'heure de fin |
| Corps envoyé à la clôture | Tout corps non vide refusé en `400`, `{}` compris : la route n'a rien à recevoir. À la création, les champs inconnus sont ignorés, comme les paramètres inconnus de la liste | Corps ignoré : un client qui envoie `ended_at` croirait sa valeur retenue. `422` : il n'y a aucun champ à valider, la requête est mal formée en elle-même |
| Transaction de la clôture | Lecture de l'intervention, verrou sur son antenne, puis relecture de l'intervention avant `close()`. Création et clôture verrouillent d'abord l'antenne : ordre unique, pas d'interblocage | Verrouiller l'intervention seule : une création et une clôture simultanées ne s'attendraient pas, et l'antenne pourrait rester `UP` avec une intervention active. Verrouiller l'intervention puis l'antenne : ordre inverse de la création, risque d'interblocage. Pas de relecture : une clôture concurrente serait écrasée (mesuré) |
| Erreurs | RFC 9457 Problem Details ; 409 pour les conflits d'état | Format maison : non standard |
| Rendu des erreurs | Écouteur `kernel.exception` limité à `/api`, à la priorité **-1** : après l'écouteur d'exceptions du pare-feu Security (1) et la journalisation de Symfony (0), qui voient toujours l'exception, et avant le rendu par défaut (-128). Il délègue le corps au `ProblemNormalizer` du Serializer (violations comprises) et ne remplace que le `type`. Corps identique en dev et en prod (`debug: false` imposé) | Priorité positive : fournir une réponse arrête la propagation, les 500 ne seraient plus journalisés et Security ne verrait plus ses exceptions. JSON écrit à la main : on réécrirait ce que Symfony fournit déjà. Corps dépendant de `APP_DEBUG` : les tests (en debug) ne verraient pas ce que reçoit la prod |
| Codes des erreurs métier | Les exceptions métier ne connaissent pas HTTP : leur statut (404 ou 409), leur `type` et leur `title` sont attribués par `ProblemDetailsFactory`, et leur `detail` donne le message métier. Le `404` générique reste réservé aux erreurs techniques (route inconnue, identifiant malformé). `framework.exceptions` les journalise au niveau `info`, comme les erreurs HTTP 4xx du routage et de la désérialisation (`400`, `404`, `405`, `415`, `422`), désignées par leur classe : une erreur 5xx reste en `CRITICAL` | Attribut `#[WithHttpStatus]` sur l'exception : le domaine dépendrait de HttpKernel. Sans niveau de journal dédié, chaque 409 serait journalisé en `CRITICAL` comme une exception non gérée, et chaque 4xx en `ERROR`. `HttpException` dans `framework.exceptions` : une `HttpException` 500 passerait aussi en `info` |
| Pagination | `page` / `limit` (max 200) | Pagination par curseur : plus performante sur les pages lointaines, mais moins simple à consommer (voir section 10) |
| Authentification | Bearer Token opaque, tokens en variable d'environnement, vérifiés par l'authentificateur `access_token` natif de Symfony | Basic Auth : mot de passe envoyé à chaque requête. JWT : surdimensionné pour une API entre machines |
| Règles d'accès | Interdit sauf autorisation explicite : `GET` et `HEAD` sont publics sous `/api/`, toute autre méthode exige un token. Toute route d'écriture, présente ou future, est protégée sans liste à maintenir | Lister `POST` et `PATCH` : une future route `PUT` ou `DELETE` serait publique par oubli |
| Réponse 401 | Un seul service (`UnauthorizedResponder`) sert de point d'entrée (token absent) et de gestionnaire d'échec (token invalide), et passe par `ProblemDetailsFactory`, comme l'écouteur d'erreurs. Le 401 ne passe pas par cet écouteur : Security fournit la réponse lui-même | Réponse construite dans chaque classe : le format serait dupliqué et finirait par diverger |
| Documentation | OpenAPI 3.1 générée par NelmioApiDocBundle : entrées déduites du code (routes, DTO, contraintes, enums), schémas des réponses écrits à la main mais vérifiés sur chaque réponse des tests, fichier versionné comparé à la génération par `make test` | Markdown seul ou YAML écrit à la main : dérive inévitable par rapport au code. Décrire les réponses par des classes que Nelmio analyse : une classe par réponse, en plus de `ResourcePresenter`, rien que pour la documentation |
| Validation des réponses contre la spécification | Client de test qui valide chaque réponse avec `opis/json-schema` (3 paquets, en dev seulement). Coût mesuré : environ 0,5 ms par réponse, 2 à 3 ms avec Xdebug, soit environ 0,2 s sur la suite | `league/openapi-psr7-validator` : une dizaine de paquets, dont une conversion PSR-7 de chaque réponse, et une prise en charge partielle d'OpenAPI 3.1. Valider dans les helpers de chaque test : un appel oublié échapperait à la vérification |
| Version d'OpenAPI | 3.1 : les schémas sont du JSON Schema standard (`type: [string, "null"]`), validables tels quels | 3.0 : son `nullable` n'est pas du JSON Schema, et les validateurs génériques l'ignorent |
| Fichiers de Swagger UI | `assets_mode: bundle`, servis par AssetMapper depuis `vendor/` | `cdn` (valeur par défaut) : dépend de jsDelivr. `offline` : scripts copiés dans chaque page, et le logo vient quand même du CDN |
| Contenu des violations | `propertyPath` et `title` seulement | Violations complètes de Symfony : `template`, `parameters` et `type` sont internes, et `parameters.hint` nommait la propriété PHP d'un champ manquant |
| Tests | PHPUnit sur PostgreSQL réel | SQLite : ne supporte ni `SELECT … FOR UPDATE`, ni `DISTINCT ON`, ni `timestamptz` ; on testerait une autre application |
| Frontend | Twig + `fetch` natif + Bootstrap via AssetMapper | Tailwind ou Webpack Encore : étape de build inutile pour une page unique |
| Lancement | Docker Compose, FrankenPHP + PostgreSQL | Nginx + PHP-FPM : un conteneur et une configuration de plus pour le même résultat |
| Protocole en local | HTTP seul sur le port 8080 | HTTPS automatique de Caddy : certificat local à faire approuver par chaque poste ; réservé à un déploiement réel |
| Version de PHPUnit | PHPUnit 12.5 | PHPUnit 13 : Foundry 2.14 n'est déclaré compatible que jusqu'à 13.1, qui n'est plus maintenue. La 12.5 est la dernière version supportée à la fois par Foundry et par DAMADoctrineTestBundle |
| Typage strict | `declare(strict_types=1)` imposé par PHP-CS-Fixer sur tout le code du projet, lanceurs `bin/console` et `bin/phpunit` compris, sauf `config/bundles.php`, `importmap.php` et `config/reference.php` | Les ajouter à la main dans ces trois fichiers : Flex, AssetMapper et Symfony les réécrivent, la directive serait perdue et n'y aurait aucun effet. Exclure aussi les lanceurs : ils ne changent qu'avec un `recipes:update` relu, et la vérification signale toute directive perdue à cette occasion |
| Version de FrankenPHP | Image figée en `dunglas/frankenphp:1.12-php8.4` | FrankenPHP 1.13 : embarque Mercure 1.0, incompatible avec le Caddyfile actuel du modèle symfony-docker (le conteneur ne démarre pas) |

---

## 10. Limites et pistes d'amélioration

- **Gestion des tokens :** passer d'une liste en variable d'environnement à une table `api_client` stockant des tokens **hachés**, avec expiration, révocation et rattachement à l'identité du technicien (qui permettrait de déduire `technician_identity` de l'authentification).
- **CORS :** aucune route ne répond à `OPTIONS` : la requête préliminaire d'un navigateur reçoit aujourd'hui `405` du routage, avant le pare-feu. Si l'API est un jour appelée depuis une autre origine que la page de supervision, il faudra répondre à ces requêtes (par exemple avec NelmioCorsBundle) et les laisser hors de la règle « interdit sauf autorisation explicite », qui exige un token pour toute méthode autre que `GET` et `HEAD`.
- **Pagination par curseur (keyset)** sur `(created_at, id)` : avec `OFFSET`, les pages lointaines restent autour de **100 ms** sur 100 000 antennes, avec ou sans index (section 7), car PostgreSQL doit lire puis jeter toutes les lignes qui précèdent la page. Seul un curseur (`WHERE (created_at, id) > (:dernier_created_at, :dernier_id)`) les rend aussi rapides que la première, grâce à l'index `(created_at, id)` déjà en place. Le décompte `total`, qui parcourt toute la table sans filtre sélectif, pourrait alors devenir facultatif.
- **Index partiel `(created_at, id) WHERE status = 'DOWN'`** : il rendrait la page et le comptage de `status=DOWN` presque instantanés, car une valeur rare est très sélective, contrairement à ce que laisse croire un raisonnement sur deux valeurs supposées équilibrées. Mesuré avec 1 % d'antennes `DOWN`, dans une transaction annulée : la page passe de 8 ms à 0,16 ms côté SQL, et le comptage de 13 ms à 1,4 ms. Il n'est pas ajouté, car les mesures restent sous le seuil de 100 ms.
- **Recherche par ville :** le filtre `city` est une égalité stricte ; une recherche insensible à la casse ou partielle demanderait un index adapté (`citext` ou `pg_trgm`).
- **Historique des interventions** d'une antenne : route `GET /api/antennas/{id}/interventions`, non demandée.
- **Observabilité :** Monolog avec des logs JSON et des traces complètes (l'enregistreur par défaut de Symfony n'écrit que la classe, le message, le fichier et la ligne de l'exception), logs structurés des transitions de statut, métriques et limitation de débit (rate limiting) sur les routes d'écriture.
- **Interface :** création d'intervention depuis la page et rafraîchissement automatique, hors du budget de 45 minutes. Le bandeau d'alerte n'est jamais masqué : un message reste affiché après les chargements suivants, filtres et pagination compris. Aucun indicateur de chargement n'est affiché, ni à l'ouverture ni au changement de page.
- **Schéma d'authentification :** selon la RFC 9110, le nom du schéma est insensible à la casse, mais l'extracteur natif de Symfony refuse `bearer` en minuscules (`401`). Il faudrait un extracteur d'en-tête personnalisé.
- **Champs inconnus à la création :** ils sont ignorés, comme les paramètres inconnus de la liste. Un contrat plus strict les refuserait (option `allow_extra_attributes: false` du Serializer), avec une réponse `4xx` explicite à construire.
- **FrankenPHP 1.13 :** passer à cette version dès que le modèle symfony-docker sera compatible avec Mercure 1.0.
