# cheqGaps
## Introduction

Capture et stocke un etat d'une donnée à un instant T.

## MailDev en local

La stack Docker inclut MailDev pour recevoir les e-mails de test. Depuis la machine hôte, ouvrez [la boîte de réception](http://127.0.0.1:18099) et utilisez `127.0.0.1:15498` pour le SMTP. Depuis un service de la stack Docker, utilisez `maildev:1025` pour le SMTP.

En cas de conflit, définissez `MAILDEV_HOST_WEB_PORT` et `MAILDEV_HOST_SMTP_PORT` pour changer les ports hôte.

## pgAdmin en local

Lancez le service avec `docker compose up -d pgadmin`, puis ouvrez [pgAdmin](http://127.0.0.1:18098). Le compte local initial est `admin@example.com` avec le mot de passe `cheqgaps-local`. Vous pouvez définir `PGADMIN_DEFAULT_EMAIL` et `PGADMIN_DEFAULT_PASSWORD` avant le premier démarrage, ainsi que `PGADMIN_HOST_PORT` pour changer le port hôte.

Dans **Servers → cheqGaps**, saisissez le mot de passe PostgreSQL configuré dans `.docker/.env`. Le serveur préconfiguré accède à la base `snapshot` via `db:5432`. Le volume `pgadmin-data` conserve vos réglages pgAdmin.

## Base PostgreSQL

Le service `db` utilise PostgreSQL 18 (`postgres:18-alpine`), sur le volume `db-data-18` ; Doctrine est configuré en conséquence (`server_version: '18'`). Les migrations s’appliquent normalement :

```bash
docker compose exec php php bin/console doctrine:migrations:migrate
```

Plusieurs tables sont gérées en SQL par leurs dépôts (analyses et questions IA, notifications…) et non par le mapping Doctrine : `doctrine:schema:validate` signale donc des écarts, et `doctrine:schema:update` ne doit jamais être lancé, car il supprimerait ces tables. Vérifiez le mapping avec `doctrine:schema:validate --skip-sync`.

### Passer une installation existante de PostgreSQL 9.6 à 18

Le nouveau service démarre sur un volume vide : sauvegardez les données **avant** de récupérer cette version, puis restaurez-les. L’ancien volume (`<projet>_db-data`) n’est ni modifié ni supprimé, ce qui permet de revenir en arrière.

1. Avec l’ancienne configuration encore en marche, arrêtez ce qui écrit en base, puis sauvegardez : une copie complète au format 9.6, et un export lu par `pg_dump` 18 pour la restauration.

   ```bash
   docker compose stop worker nginx
   mkdir -p backups
   docker compose exec -T db sh -c 'pg_dumpall -U "$POSTGRES_USER" --clean --if-exists' > backups/pg_dumpall-9.6.sql
   docker run --rm --network container:$(docker compose ps -q db) --user "$(id -u):$(id -g)" -v "$PWD/backups:/backup" \
     postgres:18-alpine pg_dump -h 127.0.0.1 -U snapshot -Fc -f /backup/snapshot-for-18.dump snapshot
   ```

2. Récupérez cette version du code, démarrez la nouvelle base et attendez la ligne `database system is ready to accept connections` qui suit `PostgreSQL init process complete` dans `docker compose logs db`.

   ```bash
   docker compose up -d db
   ```

3. Restaurez les données dans une seule transaction, relancez les services et appliquez les migrations éventuelles.

   ```bash
   docker compose exec -T db sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --exit-on-error --single-transaction --no-owner --role="$POSTGRES_USER"' < backups/snapshot-for-18.dump
   docker compose up -d worker nginx
   docker compose exec php php bin/console doctrine:migrations:migrate
   ```

Le dossier `backups/` est ignoré par git : il contient des données personnelles. Une fois les données vérifiées, l’ancien volume peut être supprimé (`docker volume rm <projet>_db-data`). Un serveur hors Docker doit lui aussi passer en PostgreSQL 18 (avec `pg_dump` et `pg_restore` de la version 18, ou `pg_upgrade`), puisque l’application cible cette version.

## Réseau interne et captures

Une capture (bouton **Capturer**, collections, planifications, scénarios, API, MCP) et **Tester l’endpoint** n’atteignent jamais le réseau interne : une source vers une adresse privée (`10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`), de boucle (`127.0.0.1`, `localhost`, `::1`), link-local (`169.254.169.254`, les métadonnées du cloud) ou réservée est refusée avec un message traduit, et rien n’est enregistré. La vérification porte sur l’adresse obtenue après la résolution DNS (`http://db:5432` est refusé) et sur chaque redirection. L’option `proxy` est refusée dans les options d’une source ; si le serveur sort par un proxy (`HTTP_PROXY`), c’est à ce proxy de bloquer le réseau interne.

En développement, `CAPTURE_ALLOWED_HOSTS` (dans `.env.local`) autorise malgré tout des hôtes, des IP ou des sous-réseaux, séparés par des virgules, par exemple `CAPTURE_ALLOWED_HOSTS=host.docker.internal,nginx,172.16.0.0/12`. Un nom d’hôte autorise les adresses qu’il désigne au moment de la requête. Laissez la variable vide en production.

### Adresses interdites

Un administrateur de l’application et les propriétaires d’organisation interdisent des adresses depuis **Paramètres › Adresses interdites** (`/admin/url-rules`), ou depuis la fiche d’une organisation ou d’un groupe. La page est une liste comme les autres (recherche, tri, filtres par adresse, type, organisation, groupe et raison, pagination, **Créer**). La **portée** se choisit dans le formulaire. Pour un administrateur de l’application : toutes les organisations (par défaut), une organisation ou un de ses groupes. Pour un propriétaire : toute une de ses organisations (par défaut) ou un de ses groupes. Les autres membres les consultent sans les modifier : les règles de leur organisation et celles de leurs groupes (de tous les groupes pour un administrateur d’organisation). Les règles de toute l’application ne sont listées que pour ses administrateurs. Une règle de groupe vaut pour les collections partagées avec ce groupe. Au plus 500 règles pour l’application, et 500 par organisation, groupes compris.

| Type | Ce qui est interdit | Exemple |
|---|---|---|
| Domaine | le domaine (ou l’IP) et tous ses sous-domaines | `example.com` |
| URL | cette adresse, quels que soient ses paramètres si la règle n’en a pas | `https://example.com/prive` |
| Motif | `*` remplace n’importe quel texte ; sans `/`, le motif porte sur l’hôte | `example.com/admin/*`, `*/export/*.csv` |

`http` et `https`, la casse, le port par défaut et l’encodage `%xx` ne changent rien. Une source interdite ne peut être ni enregistrée ni importée (fichier, formulaire, API, MCP). Si elle existe déjà, ses captures, tests et parcours sont refusés, avec l’auteur de l’interdiction (application, organisation ou groupe) et sa raison ; les redirections sont vérifiées une à une. Dans un parcours, la page ne charge aucune adresse interdite et le test échoue s’il en ouvre une. Limite : le navigateur envoie la requête d’une redirection avant qu’elle puisse être vérifiée ; la page est alors quittée sans que rien n’en soit lu. Les canaux de notification ne sont pas concernés. Table `url_rule` (migration `Version20270119100000`), ajouts, modifications et suppressions au journal d’audit.

### Exceptions réseau d’une organisation

Le propriétaire d’une organisation peut ouvrir quelques adresses internes à ses captures, depuis la fiche de l’organisation (**Exceptions réseau**) : hôtes, IP ou sous-réseaux CIDR, une entrée par ligne, au plus 20. Comme n’importe qui peut créer une organisation, l’exploitant fixe un plafond : `CAPTURE_ORGANIZATION_RANGES` (CIDR séparés par des virgules, par exemple `CAPTURE_ORGANIZATION_RANGES=10.20.0.0/16`). Vide par défaut, la fonction est alors désactivée. Une IP ou un sous-réseau doit être compris dans une de ces plages. Un nom d’hôte est vérifié à chaque requête, et seules ses adresses comprises dans une plage passent. La boucle locale, le link-local (dont `169.254.169.254`) et les métadonnées cloud restent toujours refusés. N’incluez jamais dans le plafond les réseaux de l’application elle-même (base de données, pgAdmin, navigateur).

Les exceptions s’appliquent :

- aux captures des sources des collections de l’organisation : bouton **Capturer**, **Tester l’endpoint**, planifications, scénarios, API et MCP ;
- aux webhooks (Slack, Teams, Discord, webhook signé) des canaux de notification de ses membres : propriétaire, membres directs et membres de ses équipes.

Une entrée qui sort des plages (si l’exploitant les réduit) reste affichée comme inactive et ne s’applique plus. Les options d’une source ne peuvent pas apporter d’exception.

## Secrets des sources

Les en-têtes, cookies, paramètres, corps et options des sources sont chiffrés en base (type Doctrine `encrypted_text`) avec la clé `AI_CONNECTOR_KEY`, la même que celle des clés IA : une sauvegarde (dossier `backups/`, `pg_dump`) ne les montre pas en clair. L’application les déchiffre à la lecture ; captures, tests d’endpoint, parcours et scénarios fonctionnent comme avant, et l’API comme le MCP n’en exposent toujours aucune valeur.

`AI_CONNECTOR_KEY` est donc nécessaire dès qu’une source a des en-têtes, des cookies, des paramètres, un corps ou des options (voir sa génération dans [Comparaisons par IA](#comparaisons-par-ia)). Conservez-la avec les sauvegardes : sans elle, ces valeurs sont perdues. La migration `Version20261227100000` chiffre les sources existantes et refuse de s’exécuter sans clé valide ; son retour arrière (`doctrine:migrations:migrate prev`) les déchiffre. Après la mise à jour, appliquez la migration puis redémarrez le worker (`docker compose restart worker`) : un worker resté sur l’ancien code lirait les valeurs chiffrées sans les déchiffrer.

## Conservation des captures

Chaque collection de sources peut fixer la **conservation de ses captures**, en jours (vide par défaut : tout est conservé). Chaque nuit à 3 h 17, le worker supprime les captures plus anciennes, sauf celles encore utilisées :

- la dernière capture de chaque source, à laquelle la suivante est comparée ;
- les captures comparées, et les captures de référence ou les dernières captures d’une planification ;
- les captures discutées avec l’IA ou liées à l’exécution d’un scénario ;
- les captures d’une collection de captures comparée, de référence ou dernière d’une planification ;
- les captures dont une capture conservée partage le contenu.

Une collection de captures vidée par la suppression disparaît avec elle, sauf si elle est encore utilisée. `php bin/console app:captures:purge` lance la même suppression à la demande ; `--dry-run` compte les captures concernées sans rien supprimer.

Une capture dont la réponse est identique à celle de la capture précédente de la source (même contenu, même code HTTP, mêmes en-têtes comparés) est marquée **Inchangée** : elle ne stocke pas son contenu une seconde fois et partage celui de la première capture de la série. Si seuls le code HTTP ou les en-têtes changent, le contenu est partagé sans la marque. Chaque capture garde une empreinte SHA-256 de son contenu (`contentHash`) : deux captures de même empreinte et de même réponse se comparent immédiatement, sans recherche de différences. PostgreSQL compresse les contenus au-delà d’environ 2 Ko (TOAST), en lz4 pour les contenus écrits après la migration.

La migration `Version20261228100000` calcule l’empreinte des captures existantes et fait partager le contenu des séries de captures identiques (même réponse et même contenu analysé, tel qu’enregistré) ; son retour arrière (`doctrine:migrations:execute --down`) recopie les contenus partagés à l’identique. Redémarrez le worker après la mise à jour pour qu’il planifie la suppression nocturne.

## Données de démonstration

`make fixtures` crée un compte de démonstration avec une organisation et ses groupes, une collection de sources, des captures, une comparaison et une planification désactivée. Le contenu, les identifiants et la façon de les modifier sont décrits dans [`docs/fixtures.md`](docs/fixtures.md).

## Comptes et partage

Après application des migrations, créez un compte pour chaque personne qui doit accéder à l’administration. La commande demande le mot de passe de façon interactive.

```bash
docker compose exec php php bin/console app:user:create utilisateur@example.com
```

Sur la page de connexion, **Mot de passe oublié ?** permet de demander un lien en saisissant son adresse e-mail. Le lien expire après 30 minutes et devient inutilisable après le changement du mot de passe. En local, le message arrive dans MailDev.

Sur une instance déployée, définissez `MAILER_DSN` avec le transport SMTP, `PASSWORD_RESET_FROM` avec l’adresse d’expédition et `PASSWORD_RESET_BASE_URL` avec l’URL publique HTTPS de l’application.

### Connexion et inscription avec Google

Le bouton **Continuer avec Google** des pages de connexion et de création de compte apparaît dès que `GOOGLE_CLIENT_ID` et `GOOGLE_CLIENT_SECRET` sont définis (dans `.env.local`, jamais dans un fichier versionné) :

1. dans la [console Google Cloud](https://console.cloud.google.com/apis/credentials), configurez l’écran de consentement puis créez un identifiant **ID client OAuth** de type **Application Web** ;
2. ajoutez l’**URI de redirection autorisé** : `PASSWORD_RESET_BASE_URL` suivi de `/login/google/callback`, soit `http://localhost:8099/login/google/callback` en local. Ouvrez l’application à cette même adresse (`localhost`, pas `127.0.0.1`), sinon la session est perdue au retour ;
3. appliquez la migration `Version20270112100000`.

**Attention :** une fois ces variables définies, l’inscription n’est plus réservée aux invitations, toute personne ayant un compte Google peut créer un compte. Pour la limiter à votre organisation Google Workspace, choisissez le type d’utilisateur **Interne** sur l’écran de consentement.

Un compte existant est relié à Google à la première connexion avec la même adresse, si Google gère cette boîte (Gmail ou Google Workspace) ; sinon la connexion est refusée et le mot de passe reste nécessaire. Un compte créé avec Google n’a pas de mot de passe : **Mot de passe oublié ?** permet d’en définir un. La double authentification, si elle est activée, reste demandée. Aucun jeton de Google n’est conservé, et la création comme le rattachement figurent dans le journal d’audit.

### Contact, invitations et partage

Le formulaire de contact (`/contact`, lié depuis le pied des pages publiques) exige une adresse e-mail valide et envoie le message à `CONTACT_EMAIL`, avec l’adresse du visiteur en réponse (`Reply-To`) et `PASSWORD_RESET_FROM` comme expéditeur. Il est limité à 5 messages par adresse IP sur 15 minutes ; si `CONTACT_EMAIL` est vide, le formulaire est indisponible. En local, les messages arrivent dans MailDev.

Pour inviter une personne à créer son compte, générez un lien temporaire et transmettez-le directement à son titulaire. L’option `--reset` permet aussi de générer un lien de réinitialisation manuellement.

```bash
docker compose exec php php bin/console app:user:link utilisateur@example.com
docker compose exec php php bin/console app:user:link utilisateur@example.com --reset
```

Utilisez `--base-url` si l’instance se trouve à une autre adresse que `http://localhost:8099`.

Connectez-vous sur [cheqGaps](http://localhost:8099/login). Dans **Sécurité → Organisations**, vous pouvez ajouter un utilisateur à plusieurs organisations, directement ou via leurs groupes. Chaque groupe relève d’une seule organisation.

Une collection de sources peut rester privée, être rattachée directement à une organisation, ou être rattachée à un ou plusieurs groupes de cette organisation. Les ressources rattachées uniquement à l’organisation sont partagées avec ses membres. Les ressources rattachées à des groupes sont partagées avec les membres de ces groupes et le propriétaire de l’organisation. Le propriétaire de la collection conserve son accès.

### Tags

À sa création, un tag reçoit une **Visibilité**, qui dit qui peut l’utiliser sur ses sources. Le statut de son créateur à ce moment-là, conservé ensuite, dit qui peut le modifier :

| Créé par | Utilisable par | Modifiable par |
| --- | --- | --- |
| Un administrateur de l’application | Tous les utilisateurs, ou une organisation au choix | Les administrateurs de l’application seulement |
| Le propriétaire ou un administrateur de l’organisation | Toute l’organisation, ou un de ses groupes | Les administrateurs de cette organisation |
| Un membre | Son organisation, ou un de ses groupes | Tous ceux qui peuvent l’utiliser, sauf en **Lecture seule** |
| Un utilisateur sans organisation | Lui seul | Lui seul |

Seul le créateur change la visibilité ; lui ou un administrateur supprime le tag. Un tag porté par une source reste affiché à ceux qui voient la source, même s’ils ne peuvent pas l’utiliser ailleurs. Les tags créés avant la migration `Version20270117100000` restent à leur propriétaire seul tant qu’il n’en change pas la visibilité.

### Visibilité et droit d’édition

**Visibilité et édition**, dans les actions d’une collection de sources, d’une source, d’une capture ou d’un scénario, règle qui la voit et qui la modifie.

- **Visibilité d’une collection** : privée (son propriétaire uniquement), une organisation, ou un ou plusieurs de ses groupes.
- **Héritage** : une source et un scénario héritent de leur collection, une capture de sa source. Par défaut, rien ne change donc pour les éléments existants. Un parcours, un dossier, une comparaison ou une planification suit ce qu’il utilise ; une collection de captures suit sa collection.
- **Restriction** : un élément peut réduire ce qu’il hérite, à un ou plusieurs groupes (parmi ceux de la collection, ou tous si elle est partagée avec toute l’organisation) ou à son propriétaire, jamais l’élargir. Un scénario demande aussi l’accès à la source de chaque étape.
- **Édition** : mêmes choix et même héritage que la visibilité, sans jamais la dépasser : la page ne propose que des groupes qui voient l’élément. Sur une collection, reprendre les choix de la visibilité laisse modifier toutes les personnes qui la voient, et suit ses changements. « Éditer » comprend modifier, supprimer et lancer (capture, test, exécution). Le rôle **Lecture seule** ne modifie jamais rien, même dans un groupe choisi. L’API et le MCP répondent 403 `read_only`.
- **Groupe** : ses membres, le propriétaire de l’élément et celui de l’organisation. **Privé** : le propriétaire de l’élément seulement ; un élément sans propriétaire (créé avant cette fonction) est à celui de sa collection.
- **Qui change ces droits** : le propriétaire de l’élément, celui de sa collection, et les administrateurs de l’organisation. Seul le propriétaire d’un élément peut le rendre privé. Une organisation à la fois, et un ou plusieurs de ses groupes : le propriétaire de l’organisation peut choisir tous ses groupes ; un administrateur, tous pour ses propres éléments et les siens pour les autres ; les autres personnes ne se voient proposer ni organisation ni groupe, en dehors du choix en place. Chaque changement est dans le journal d’audit.
- **Planifications** : celle d’une collection ne capture pas une source que certains de ses membres ne voient pas (planifiez-la à part) ; une planification dont le propriétaire ne voit plus la cible échoue avec un message.

L’API et le MCP renvoient ces droits (`permissions`) sans permettre de les changer. Migrations `Version20270115100000` et `Version20270116100000` ; redémarrez ensuite les workers.

Les nouvelles collections de sources sont privées jusqu’à leur rattachement. Pour récupérer les données créées avant l’ajout des comptes, attribuez-les explicitement au compte chargé de les gérer.

```bash
docker compose exec php php bin/console app:captures:claim-legacy utilisateur@example.com
```

## Captures planifiées

Les utilisateurs planifient la capture d’une collection de sources ou d’une seule source, le test d’un parcours web (voir [Parcours web](#parcours-web)) ou l’exécution d’un scénario (voir [Scénarios](#scénarios)), dans **Automatisation → Planifications**. Le formulaire avance par étapes et se termine par un récapitulatif : cible, fréquence (par exemple chaque jour à 8 h, ou une expression cron en mode avancé), fuseau horaire et comparaison automatique avec la capture précédente, avec une capture de référence choisie (collection de captures ou capture simple, selon la cible) ou, pour une source, avec une autre source. Dans ce dernier cas, chaque exécution capture les deux sources puis compare leurs captures (migration `Version20261222100000`) ; si l’une des deux échoue, l’autre capture est conservée et l’exécution est « Partielle », sans comparaison. Elle peut aussi analyser chaque comparaison avec un connecteur IA, et vérifier chaque capture par des règles : sur un chemin du contenu (existe, est égal à, contient, expression régulière, seuil numérique) ou en langage naturel, vérifiées par l’IA. Une règle non respectée donne le statut « Vérifications échouées », avec le détail dans l’historique. Une planification s’exécute au maximum 4 fois par heure, avec au moins 15 minutes entre deux échéances ; les lancements manuels comptent dans cette limite. **Exécuter maintenant** met une exécution en file d’attente sans attendre l’échéance, sauf si la précédente n’est pas terminée. La page de détail conserve l’historique des exécutions.

Le rapport de chaque exécution (statut, nombre de captures et de comparaisons, vérifications, erreurs) arrive dans les **notifications** du propriétaire de la planification : la cloche en haut de l’administration affiche le nombre de notifications non lues, mis à jour chaque minute, et les dernières reçues ; la page **Notifications** (aussi dans le menu du compte) les liste toutes. Ouvrir une notification la marque comme lue et mène à l’exécution concernée. Les notifications sont conservées jusqu’à leur suppression (500 au plus par utilisateur, les plus anciennes déjà lues partant d’abord). Chaque planification choisit, à sa dernière étape, d’envoyer le rapport à chaque exécution (par défaut), seulement en cas de problème, ou jamais. Après la mise à jour, redémarrez le worker (`docker compose restart worker`) pour qu’il envoie les rapports, et appliquez la migration `Version20261220100000` (`doctrine:migrations:migrate`).

### Planification préparée par l’IA

**Créer avec l’IA**, sur la liste des planifications, part d’une demande en langage naturel, par exemple « Surveille l’API produits de recette tous les matins et préviens-moi sur Slack si un prix devient nul ». Un connecteur IA de l’utilisateur prépare la cible, l’environnement, la fréquence, la comparaison, les vérifications et les canaux à prévenir, puis l’assistant de planification s’ouvre prérempli.

- Rien n’est enregistré avant que l’utilisateur passe les étapes de l’assistant et crée la planification.
- L’IA reçoit la demande et les noms de ce que l’utilisateur peut choisir : ses sources (nom, méthode, URL, type, collection), ses collections, ses environnements et ses canaux actifs. Jamais la configuration de requête d’une source, les valeurs des variables ni l’adresse d’un canal.
- Sa réponse doit respecter un schéma JSON fermé (`AiSchedulePlanner::SCHEMA` : champs et valeurs permis, rien d’autre), sinon elle est refusée. Ensuite chaque partie est vérifiée : identifiants parmi ceux proposés, expression cron valide et au plus une exécution toutes les 15 minutes, fuseau connu, règles validées par `CheckRule` (chemins et schémas JSON seulement). Ce qui ne passe pas est écarté et signalé au-dessus de l’assistant.
- À l’ouverture de l’assistant, la cible, l’environnement et les canaux sont relus avec les droits de l’utilisateur.
- Si aucune source ne correspond, la page propose de créer celle que décrit la demande (formulaire de source prérempli, adresse http(s) seulement), puis de reformuler la demande.
- Les demandes comptent dans la même limite que les questions à l’IA (20 en 10 minutes).

### Intégration continue (GitHub Action)

Pour une non-régression avant mise en production, `ci/github-action` contient une GitHub Action, utilisable aussi en ligne de commande (`node ci/github-action/cheqgaps-run.mjs`). Elle lance une planification par l’API avec un jeton d’accès personnel, suit l’exécution jusqu’à sa fin et fait échouer le job si l’exécution échoue, si une vérification échoue, ou, selon `fail-on`, si une différence significative (`changes`, par défaut) ou un changement cassant (`breaking`) apparaît. Pour un scénario ou un parcours, utilisez une planification qui le cible ; elle peut rester désactivée pour ne tourner qu’à la demande. Le résumé du job liste les vérifications échouées et le lien vers l’exécution. Voir [ci/github-action/README.md](ci/github-action/README.md) et l’exemple de workflow.

L’exécution se suit par `GET /api/v1/runs/{id}` (outil MCP `get_run`) : `done`, `outcome` (`pending`, `passed`, `changed`, `failed`), comparaisons modifiées, changements cassants et vérifications échouées. `POST /api/v1/schedules/{id}/run` renvoie l’exécution créée. Migration `Version20270109100000` (changements cassants de chaque exécution).

### Canaux de notification

La page **Canaux de notification** (menu du compte et **Paramètres**) envoie aussi ces rapports hors de l’application. Chaque utilisateur y ajoute jusqu’à 20 canaux : une adresse e-mail (envoyée par le Mailer, expéditeur `PASSWORD_RESET_FROM`), un webhook entrant Slack (`https://hooks.slack.com/…`), Microsoft Teams (carte adaptative, URL en https), Discord (`https://discord.com/api/webhooks/…`) ou un webhook HTTP signé, vers votre propre service. **Tester** envoie aussitôt un message de test (10 tests par utilisateur en 10 minutes) ; la liste affiche le dernier envoi et la dernière erreur. À la dernière étape d’une planification, cochez les canaux qui reçoivent ses rapports : le réglage « à chaque exécution / en cas de problème / jamais » vaut pour la cloche comme pour les canaux.

L’adresse d’un canal (e-mail ou URL, qui contient souvent un jeton) et le secret d’un webhook sont chiffrés avec `AI_CONNECTOR_KEY` dans la table `notification_channel` (migration `Version20261229100000`) ; l’interface n’en montre qu’un aperçu masqué. Les envois passent par le même client HTTP que les captures (voir [Réseau interne et captures](#réseau-interne-et-captures)) : pas d’adresse interne, pas de redirection, 10 secondes au plus. Chaque envoi est un message `SendChannelAlert` sur la file `captures`, traité par le worker : un canal en erreur ne fait jamais échouer l’exécution, l’erreur est seulement notée sur le canal.

Un webhook signé reçoit un `POST` JSON `{"event", "id", "created_at", "data"}` (`schedule_run.finished` avec la planification et l’exécution, `channel.test` pour un test) et ces en-têtes :

| En-tête | Valeur |
| --- | --- |
| `X-CheqGaps-Event` | le type d’événement |
| `X-CheqGaps-Delivery` | l’identifiant unique de l’envoi (le champ `id`) |
| `X-CheqGaps-Timestamp` | l’horodatage Unix de l’envoi |
| `X-CheqGaps-Signature` | `sha256=` suivi du HMAC-SHA256 hexadécimal de `<horodatage>.<corps brut>`, avec le secret du canal |

Le secret (`whsec_…`) n’est affiché qu’une fois, à la création ou avec **Nouveau secret**. Côté récepteur, recalculez la signature sur le corps brut, comparez-la en temps constant, refusez un horodatage de plus de 5 minutes et ignorez un identifiant déjà reçu :

```php
$expected = 'sha256='.hash_hmac('sha256', $_SERVER['HTTP_X_CHEQGAPS_TIMESTAMP'].'.'.file_get_contents('php://input'), $secret);
$valid = hash_equals($expected, $_SERVER['HTTP_X_CHEQGAPS_SIGNATURE'] ?? '')
  && abs(time() - (int) $_SERVER['HTTP_X_CHEQGAPS_TIMESTAMP']) <= 300;
```

Un canal e-mail peut aussi envoyer un **résumé** quotidien (chaque jour à 7 h UTC) ou hebdomadaire (le lundi à 7 h 05 UTC) des exécutions de toutes les planifications de son propriétaire depuis le résumé précédent : nombre d’exécutions par statut et liste des exécutions à examiner, avec leur lien. Rien n’est envoyé sur une période sans exécution. Avec un connecteur IA choisi sur le canal, le résumé commence par une courte synthèse ; seuls les noms, statuts et messages des exécutions sont envoyés au fournisseur. Les résumés sont planifiés par `CaptureScheduleProvider` : après la mise à jour, appliquez la migration et redémarrez le worker (`docker compose restart worker`).

Les plannings sont exécutés par des workers [Symfony Scheduler](https://symfony.com/doc/current/scheduler.html) et [Messenger](https://symfony.com/doc/current/messenger.html). Chaque minute, le worker du scheduler met en file d’attente les plannings arrivés à échéance, puis les workers exécutent ces runs. Les files sont stockées dans PostgreSQL (table `messenger_messages`), il n’y a donc pas d’autre service à installer. Les plannings étant en base, on peut les ajouter ou les modifier sans redémarrer les workers. Une exécution manquée pendant un arrêt du worker est rattrapée une fois à son redémarrage.

Le travail est réparti sur trois files, chacune avec ses workers, pour qu’un scénario de 30 minutes ou un fournisseur d’IA lent ne retarde jamais les captures planifiées :

| File | Contenu |
| --- | --- |
| `scheduler_default` | Tick de chaque minute, suppression nocturne des captures, résumés des canaux : **un seul** worker, sinon le tick serait doublé |
| `captures` | Exécutions des planifications de sources et de collections, envois aux canaux de notification |
| `browser` | Tests de parcours, exécutions de scénarios et planifications de l’un ou de l’autre |
| `ai` | Analyses IA des comparaisons faites par les planifications |

Une planification qui demande une analyse IA reste « En cours » après ses captures et ses comparaisons, jusqu’à ce que le worker `ai` ait fait les analyses : le rapport et la notification arrivent ensuite, avec le nombre d’analyses. Chaque utilisateur a au plus **2 tests de parcours ou exécutions de scénario en même temps**, quel que soit le nombre de workers `browser` (les parcours des étapes d’un scénario comptent avec leur scénario) : au-delà, l’exécution reste « En attente » et repasse toutes les 30 secondes.

La migration `Version20270111100000` répartit dans ces files les messages encore en attente dans l’ancienne file `async`. Laissez de préférence les exécutions en cours se terminer avant la mise à jour : une planification de parcours ou de scénario mise en file avant elle s’exécute sur le worker des captures, qui n’atteint pas le navigateur.

### En local avec Docker

Les services `worker` (`scheduler_default` et `captures`), `worker-browser` et `worker-ai` du `docker-compose.yml` démarrent avec la stack (`make start`). Seul `worker-browser` rejoint le réseau `browser`. Après la migration :

```bash
docker compose exec php php bin/console doctrine:migrations:migrate
docker compose up -d --remove-orphans worker worker-browser worker-ai
docker compose up -d --scale worker-browser=2            # deux workers pour les parcours et scénarios
make worker-logs                                         # suivre les exécutions
docker compose exec php php bin/console debug:scheduler  # prochain tick
docker compose exec php php bin/console messenger:stats  # messages en attente, par file
docker compose exec php php bin/console messenger:failed:show
```

Après une modification du code PHP, lancez `make worker-restart` : les workers s’arrêtent proprement et Docker les relance.

### Sur Ubuntu

Chaque worker est une instance du service systemd modèle [`deploy/systemd/cheqgaps-worker@.service`](deploy/systemd/cheqgaps-worker@.service), dont le nom d’instance est la file ; un suffixe `-2`, `-3`… en lance d’autres sur la même file (jamais pour `scheduler_default`). Adaptez `User` et `WorkingDirectory`, puis :

```bash
# Les services installés sous l’ancien nom de l’application, s’il y en a (sinon le tick tournerait en double)
sudo systemctl disable --now capture-state-worker
sudo systemctl disable --now capture-state-worker@{scheduler_default,captures,browser,browser-2,ai}
sudo rm -f /etc/systemd/system/capture-state-worker.service /etc/systemd/system/capture-state-worker@.service
sudo cp deploy/systemd/cheqgaps-worker@.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now cheqgaps-worker@scheduler_default cheqgaps-worker@captures \
  cheqgaps-worker@browser cheqgaps-worker@ai
sudo systemctl enable --now cheqgaps-worker@browser-2   # un second worker navigateur
journalctl -u 'cheqgaps-worker@*' -f
```

À chaque déploiement, après les migrations, exécutez `php bin/console messenger:stop-workers --env=prod` : systemd relance chaque worker avec le nouveau code. `MESSENGER_TRANSPORT_DSN` vaut `doctrine://default` par défaut et réutilise la connexion PostgreSQL de l’application.

## Règles de comparaison

Un horodatage, un identifiant de requête ou une liste triée autrement créent une différence à chaque exécution. Les **règles de comparaison** les écartent : elles se saisissent dans le formulaire d’une collection de sources (pour toutes ses sources) ou d’une source (en plus de celles de sa collection), une règle par ligne (mots-clés anglais ou français, `#` pour un commentaire) :

```text
ignore meta.generatedAt          # un chemin, ou ignorer
ignore items[*].updatedAt        # [*] ou * : un niveau, ** : plusieurs
ignore @headers.x-request-id     # un en-tête comparé ; @status pour le code HTTP
number items[*].price 1%         # ou number total 0.5 (écart absolu), ou nombre
date **.updatedAt 5m             # s, m, h ou d ; dates ISO ou secondes Unix
unordered items id               # liste sans ordre, appariée par sa clé ; ou sans-ordre
unordered tags                   # sans clé : les éléments égaux s’apparient où qu’ils soient
```

Les chemins visent le contenu ; `name[n]` équivaut à `name.n`, ce qui couvre aussi les arbres HTML et XML (`html[1].body[1].div[*]`). Une liste comparée par clé affiche ses éléments sous `[id=42]`, et sans clé sous `[-n]` (absent de la seconde capture) ou `[+n]` (ajouté). Une règle illisible est refusée avec sa ligne ; une règle stockée devenue illisible est ignorée plutôt que de faire échouer une comparaison.

Sur une comparaison, **Chemins modifiés** liste les chemins qui diffèrent encore ; **Ignorer ce champ** propose le chemin avec ses positions de liste remplacées par `[*]`, et l’ajoute aux règles de la source ou de sa collection, puis recalcule cette comparaison. Les autres comparaisons prennent les règles en compte à leur prochain calcul (**Recalculer la comparaison**). La fiche indique le nombre de différences écartées (`ignored_differences` dans l’API).

Seules les différences restantes comptent : `mainData`, `revertData`, `changed` dans l’API et le MCP, les analyses IA automatiques et les questions à l’IA. Le rapport d’une planification indique combien de comparaisons gardent des différences, et le réglage de notification **En cas de problème ou de différence significative** n’alerte que dans ces cas. Après la mise à jour, appliquez la migration `Version20261230100000` et redémarrez le worker (`docker compose restart worker`).

### Changements cassants

Pour une source JSON, chaque calcul de comparaison compte aussi les **changements cassants** : un champ d’objet supprimé ou une valeur dont le type change (`null` compris ; entier et décimal restent un nombre). Les champs ajoutés, les valeurs modifiées et les éléments de liste qui vont et viennent sont compatibles ; le code HTTP et les en-têtes ne comptent pas, ni ce que les règles écartent. La liste des comparaisons et la fiche affichent un badge **Changement cassant** ou **Changements compatibles** ; l’API et le MCP donnent `breaking_changes` (`null` pour HTML et XML, et pour les comparaisons calculées avant cette fonction : **Recalculer la comparaison** le remplit).

## Import OpenAPI et Postman

Sur **Collections de sources**, **Importer** crée une collection à partir d’un document **OpenAPI 3** (3.0 ou 3.1, JSON ou YAML) ou d’une collection **Postman v2.1** (JSON), envoyé en fichier (2 Mo au plus) ou collé :

- une source par opération ou requête (300 au plus), rangée dans un dossier d’après le premier tag OpenAPI ou les dossiers Postman (trois niveaux au plus) ;
- seules les requêtes `GET` et `HEAD` sont importées, sauf si la case des autres méthodes est cochée : capturer une collection envoie toutes ses requêtes ;
- OpenAPI : l’URL de chaque source est `{{baseUrl}}` suivie du chemin, ses paramètres de chemin deviennent des variables (`{{petId}}`), les paramètres de requête et d’en-tête obligatoires reçoivent leur exemple, ou une variable sans exemple ; le schéma de sécurité devient un en-tête (`Authorization: Bearer {{bearerAuth}}`) ou un paramètre lisant un secret ; le schéma de la réponse en succès devient le **schéma de réponse** de la source (composants suivis dans `$defs`, `nullable` et bornes exclusives 3.0 convertis) ; l’**URL de base** saisie remplace le premier serveur, obligatoire s’il n’est pas absolu ;
- Postman : les `{{variables}}` s’écrivent comme les nôtres ; les variables de la collection, les variables de chemin (`:id`) sans valeur, l’autorisation (bearer, clé d’API, basic sans variable) et les corps (brut, formulaire, GraphQL) sont repris ;
- l’URL de base et les variables vont dans un **nouvel environnement** au nom de la collection, son environnement par défaut ; les jetons y deviennent des secrets vides à renseigner avant de capturer.

La collection appartient à celui qui l’importe ; partagez-la ensuite comme une autre. Les fichiers Swagger 2 sont refusés : convertissez-les d’abord en OpenAPI 3.

## Dossiers et menu latéral

Une collection de sources range ses sources dans des **dossiers**, sur trois niveaux au plus (dossier, sous-dossier, sous-sous-dossier ; table `source_folder`, colonne `source.folder_id`). Sur la fiche de la collection, la section **Dossiers et sources** montre l’arborescence : **Nouveau dossier**, puis sur chaque dossier un sous-dossier, une source ajoutée directement dans ce dossier, le renommage ou le déplacement (sans pouvoir le mettre dans lui-même ni dépasser trois niveaux), et la suppression, qui fait remonter ses sources et sous-dossiers d’un niveau sans rien supprimer d’autre. Une source ajoutée, ouverte ou modifiée depuis l’arborescence ramène à la collection, sur cette source (lien de retour au-dessus du titre et retour après l’enregistrement) ; **Créer et ajouter un nouvel élément** reste dans le même dossier. L’icône de rangement d’une source la change de dossier ; le champ **Dossier** du formulaire de la source fait de même. Un nom est unique dans son dossier parent et ne contient pas `/`, qui sépare les dossiers d’un chemin (`API / v2`). La liste des sources affiche le dossier sous la collection et se filtre par dossier. Les dossiers ne changent rien aux captures, comparaisons et planifications, qui portent sur toute la collection ou sur une source. L’API indique le dossier de chaque source (`folder` : `id`, `path`) et les dossiers d’une collection (`folders`).

Le menu latéral regroupe ses entrées en sections repliables (Configuration, Captures, Comparaisons…), repliées par défaut ; un clic sur leur titre les ouvre ou les referme, la section de la page affichée reste ouverte et le navigateur retient votre choix. Après la mise à jour, appliquez la migration `Version20270101100000`.

## Environnements, variables et secrets

Un environnement (`staging`, `prod`…) se crée dans **Environnements**. Il ne dépend d’aucune collection : il appartient à l’utilisateur qui le crée et peut être partagé avec une de ses organisations, un de ses groupes, ou les deux (un groupe fixe son organisation), selon les mêmes règles qu’une collection de sources : tous les participants d’une organisation, ou les membres d’un groupe et le propriétaire de son organisation. Seul son créateur change ce partage ; ceux qui le voient peuvent modifier ses variables. Deux environnements peuvent porter le même nom s’ils sont partagés différemment.

Chacun porte des variables, simples ou secrètes. Une source les utilise sous la forme `{{nom}}` dans son URL, ses en-têtes, ses cookies, sa requête, son corps ou ses options, et un parcours dans les valeurs qu’il saisit, choisit ou visite :

```text
URL      {{baseUrl}}/orders?tenant={{tenant}}
En-tête  Authorization: Bearer {{token}}
Parcours await page.fill('#password', '{{password}}')
```

Une collection choisit son **Environnement par défaut** parmi ceux de l’utilisateur ou partagés avec lui ; quiconque voit la collection capture avec lui. Chaque capture substitue les valeurs de l’environnement choisi, celui par défaut sinon : **Capturer**, **Tester le endpoint** (qui propose de changer d’environnement), une collection de captures, une planification, un scénario, un parcours, l’API (`environment`, nom ou identifiant, dans le corps de `POST …/capture`) et le MCP. Une variable absente de l’environnement fait échouer la capture avec son nom ; sans environnement (aucun choisi ni par défaut), une source sans variable part telle quelle, et une source qui en utilise une est refusée plutôt qu’envoyée avec `{{nom}}` en clair. La capture garde le nom de son environnement, et « la capture précédente », la déduplication et la conservation s’entendent par environnement.

Les secrets sont chiffrés en base (`encrypted_text`, comme les en-têtes des sources), jamais réaffichés : laissés vides, ils gardent leur valeur. Leur valeur est remplacée par `{{nom}}` dans tout ce qui part vers l’IA (fichiers, différences, vérifications, questions), dans les contenus, en-têtes et différences de l’API et du MCP, et dans les étapes d’un parcours. `GET /api/v1/environments` et l’outil MCP `list_environments` ne donnent d’un environnement que ses variables simples et les noms de ses secrets.

**Comparer deux environnements**, sur la fiche de la collection, capture la collection dans les deux puis crée la comparaison de collections, source par source, le premier en référence ; `POST /api/v1/collections/{id}/compare-environments` (`first`, `second`) et l’outil MCP `compare_environments` font de même. Une planification d’une source ou d’une collection peut aussi comparer **Avec un autre environnement** à chaque exécution. Après la mise à jour, appliquez la migration `Version20261231100000` et redémarrez le worker (`docker compose restart worker`).

## Organisation et environnement courants

Deux sélecteurs dans l’en-tête de l’administration choisissent où l’on travaille :

- **l’organisation** limite les listes, le tableau de bord, les filtres et les choix des formulaires de création à ce qui lui appartient. Vos tags et environnements personnels restent proposés ;
- **l’environnement** limite en plus les captures et les comparaisons (une comparaison entre deux environnements apparaît dans les deux). Il est proposé pour les nouvelles captures et planifications, et utilisé par **Capturer** et **Tester l’endpoint** à la place de l’environnement par défaut de la collection.

« Toutes les organisations » et « Tous les environnements », choisis au départ, montrent tout. Le choix est enregistré sur le compte (table `user_workspace`, migration `Version20270118100000`) : il est retrouvé à la reconnexion, sur n’importe quel navigateur. Changer d’organisation retire un environnement qui appartient à l’ancienne ; quitter une organisation revient à toutes.

Un administrateur de l’application peut choisir n’importe quelle organisation et ses environnements, même sans en faire partie ; les listes y montrent toutes ses collections.

Ce n’est qu’un affichage : les droits ne changent pas. Un lien vers un élément d’une autre organisation s’ouvre toujours, avec un message qui le signale. L’API, le MCP et les workers n’en tiennent pas compte.

À sa création ou à son import, une collection peut être rattachée à une organisation que vous administrez, l’organisation courante étant proposée. Sinon elle reste privée, donc visible seulement avec « Toutes les organisations ».

## Vérifications des captures

Une planification peut vérifier chaque nouvelle capture. Une règle porte sur le **contenu**, le **code HTTP**, un **en-tête**, le **temps de réponse** ou la **taille** de la réponse, de plusieurs façons :

- **Règle sur un chemin** : un chemin dans le contenu (`data.items[0].status`), le code HTTP, le temps de réponse (ms), la taille (octets) ou le nom d’un en-tête, une condition (existe, est égal à, contient, correspond à l’expression, ≥, ≤…) et une valeur. Par exemple « Temps de réponse (ms) ≤ 500 ».
- **Règle en JavaScript** : le corps d’une fonction qui reçoit `status`, `headers` (nom en minuscules ⇒ liste de valeurs), `content`, `capture` et `header(nom)`. La règle échoue si le code lève une erreur, si `assert(condition, message)` échoue ou s’il renvoie `false`. Exemple :

  ```js
  assert(status === 200, 'Code HTTP inattendu');
  assert(header('content-type').includes('json'));
  return content.items.every((item) => item.price > 0);
  ```

- **Conforme au schéma JSON** : le contenu doit respecter un [schéma JSON](https://json-schema.org/) (draft 2020-12 par défaut, ou celui que nomme son `$schema`) collé dans la règle ; laissée vide, la règle utilise le **schéma de réponse** de chaque source capturée, rempli par l’import OpenAPI ou saisi sur la page de la source. La règle échoue au premier écart, affiché avec son chemin (`/items/1/price: …`), ou quand aucun schéma ne s’applique. La validation suit la norme seule (`opis/json-schema` en mode conforme, sans ses extensions) et ne résout aucune référence hors du schéma : ni fichier ni URL.
- **Règle vérifiée par l’IA** : une phrase en langage naturel. Chaque règle peut utiliser un connecteur IA de son propriétaire ; sans choix, elle utilise celui de la planification. Les clés restent chiffrées sur le serveur (`ConnectorVault`) et ne sont jamais envoyées au navigateur. Les en-têtes `set-cookie` et d’authentification ne sont pas transmis à l’IA.

### Vérifications suggérées par l’IA

Sur la fiche d’une capture, **Suggérer des vérifications** demande à un connecteur IA de l’utilisateur 3 à 5 règles adaptées à cette capture. Ce sont uniquement des règles sur un chemin (contenu, code HTTP, en-tête) ou des schémas JSON : une fois ajoutées, elles ne coûtent rien à l’exécution.

- L’IA reçoit les mêmes données que la discussion sur la capture : la capture et la description de la source, jamais sa configuration de requête.
- Sa réponse est vérifiée sur le serveur. Chaque règle passe par `CheckRule` et n’est gardée que si elle est valide et vraie pour la capture elle-même.
- L’utilisateur coche les règles voulues et les ajoute en un clic à une planification qui capture la source (la source elle-même, ou sa collection). Les doublons sont ignorés et la limite de 20 règles est respectée.
- Sans planification, un lien en crée une sur la source.
- Les suggestions comptent dans la même limite que les questions à l’IA (20 en 10 minutes).

Les résultats sont enregistrés sur l’exécution de la planification et sur chaque capture (colonne **Vérifications** de la liste des captures, section dédiée de sa fiche).

### Bac à sable JavaScript

Le code des utilisateurs s’exécute dans [QuickJS](https://github.com/justjake/quickjs-emscripten) compilé en WebAssembly, lancé par [`sandbox/js-check-runner.mjs`](sandbox/js-check-runner.mjs) :

- aucun accès au réseau (`fetch`, `XMLHttpRequest`), au système de fichiers, aux processus, aux minuteries ni au chargement de modules : seule la capture, gelée, est fournie ;
- chaque règle a son propre runtime : 1 seconde, 32 Mo de mémoire et une pile limitée ;
- Node tourne avec son modèle de permissions (lecture limitée au script et à QuickJS, aucune écriture, aucun sous-processus ni worker), sans génération de code depuis des chaînes et avec un tas de 128 Mo ;
- le processus démarre avec un environnement vide : aucun secret de l’application (base, `AI_CONNECTOR_KEY`, clés IA) ne lui est accessible ; une capture de plus de 2 Mo n’est pas transmise.

Le worker a donc besoin de Node.js 24 et des dépendances npm de production (`npm ci --omit=dev` suffit) dans le répertoire de l’application. L’image Docker `php` les fournit déjà. `JS_SANDBOX_NODE` permet d’indiquer le chemin de `node` s’il n’est pas dans le `PATH`.

## Temps de réponse et disponibilité

Chaque capture enregistre son **temps de réponse** (de la requête au dernier octet, en millisecondes, mesuré par le client HTTP) et la **taille** de son contenu en octets. L’API (`duration_ms`, `size`) et l’outil MCP `get_capture` les donnent aussi. Les captures prises avant cette mesure n’en ont pas.

- **Chronologie** : la fiche d’une source montre ses 100 dernières captures sur un graphique. La ligne donne le temps de réponse, la couleur de chaque point son code HTTP (2xx, 3xx, 4xx, 5xx), et un trait vertical marque un changement de contenu par rapport à la capture précédente du même environnement. Elle indique aussi la disponibilité, le temps moyen, le 95e centile, la dernière taille et le nombre de changements. Chaque point mène à sa capture, et un tableau reprend les mêmes valeurs.
- **Disponibilité** : le tableau de bord liste les collections et les sources les moins disponibles sur 7 jours, avec leur temps de réponse moyen. La disponibilité est la part des captures dont le code HTTP est inférieur à 400. Une capture qui n’a obtenu aucune réponse (hôte injoignable, délai dépassé) n’est pas enregistrée et ne compte donc pas.

## Parcours web

Une source de type **Page web** (code `WEB_PAGE`, capturée comme du HTML) peut porter des **parcours** : **Configuration → Parcours**, ou **Nouveau parcours** sur la fiche de la source. Un parcours commence à l’adresse de la source, avec ses cookies, ses en-têtes et ses paramètres de requête, dans un vrai navigateur (Chromium). Il s’écrit de deux façons :

- **Code JavaScript** : chaque appel attend le navigateur, par exemple

  ```js
  step("Connexion");
  page.fill("#email", "demo@example.com");
  page.click("button[type=submit]");
  expectText("h1", "Bienvenue");
  assert(page.count(".produit") > 0, "Au moins un produit");
  ```

  `page` propose `goto`, `click`, `fill`, `press`, `select`, `check`, `uncheck`, `hover`, `waitFor` et `wait(ms)` pour agir (sélecteurs CSS ou Playwright, comme `text=Connexion`), `text`, `value`, `attr`, `exists`, `count`, `url()` et `title()` pour lire ; `assert`, `expectText` et `step` vérifient et jalonnent. Le parcours échoue à la première erreur non rattrapée.
- **Langage naturel** : une description des actions et des vérifications attendues. À chaque étape, l’IA reçoit l’objectif, les actions déjà faites et la page courante (adresse, titre, texte visible, éléments interactifs numérotés), puis choisit une action dans une liste fermée, jusqu’à sa conclusion. Le serveur refuse toute autre réponse et toute action sur un élément absent de la page ; après une seconde réponse invalide, le test s’arrête. Le parcours utilise un connecteur IA de son propriétaire : chaque étape est un appel facturé. Les cookies, en-têtes et options de la source ne sont jamais envoyés à l’IA.

**Tester le parcours** met un test en file d’attente pour le worker ; la fiche du parcours affiche ses étapes au fur et à mesure, avec une copie d’écran de chaque action. Les 10 derniers tests de chaque parcours sont conservés. Un clic sur une copie d’écran l’agrandit, avec les autres copies du même test (flèches ← →). **Arrêter le test** interrompt un test en attente ou en cours, après confirmation : le navigateur se ferme dans la seconde qui suit l’action en cours, les étapes déjà faites restent dans l’historique. Un seul test à la fois par parcours, 20 au plus par utilisateur en 10 minutes ; un test dure au plus 2 minutes (5 en langage naturel) et 60 étapes (25 actions de l’IA).

Un parcours se **planifie** comme une capture : **Planifier** sur sa fiche ouvre l’assistant des planifications avec la cible « Un parcours web ». Les étapes Comparaison, Vérifications et Analyse IA ne s’appliquent pas : le parcours vérifie lui-même la page. Chaque exécution teste le parcours comme son propriétaire, dans la langue où la planification a été enregistrée ; le test rejoint l’historique du parcours, marqué du nom de la planification, et l’exécution renvoie vers lui. Un parcours réussi donne « Réussie », un parcours en échec « Vérifications échouées », une erreur (site injoignable, délai dépassé, connecteur IA indisponible) « Échec ». Si un test lancé à la main est en cours, l’exécution planifiée est ignorée. Le rapport arrive dans les notifications comme pour les captures (migration `Version20261224100000`).

### Convertir un parcours en JavaScript

Un parcours en langage naturel coûte un appel à l’IA par étape à chaque test. Après un test réussi, **Convertir en JavaScript** (dans l’historique du parcours) montre le code tiré des actions de l’IA, puis remplace la description par ce code : les tests suivants ne font plus appel à l’IA.

- Pour chaque action sur un élément, le runner enregistre un sélecteur stable : attribut de test (`data-testid`…), identifiant non généré, `name`, libellé, lien, texte exact (`:text-is()`), sinon le chemin depuis le plus proche ancêtre identifié. Jamais le numéro d’élément que voit l’IA.
- Les valeurs saisies sont celles de l’IA, `{{variables}}` comprises ; les étapes échouées sont écartées et les raisons de l’IA deviennent des commentaires.
- Le code est recalculé sur le serveur au moment de la conversion, jamais repris du navigateur, et s’exécute dans le même bac à sable que tout parcours en JavaScript. Les tests enregistrés avant cette version n’ont pas de sélecteurs : relancez-en un avant de convertir.
- La description est conservée (`goal`). Avec **Auto-réparation par l’IA**, proposée aussi dans le formulaire d’un parcours en JavaScript, une action qui ne trouve plus son élément demande au connecteur du parcours l’élément qui le remplace sur la page (au plus 3 fois par test). L’action est rejouée avec la valeur du code ; l’étape porte le badge « Réparé par l’IA » avec l’ancien et le nouveau sélecteur, et le test le nombre de réparations : mettez alors le code à jour. Migration `Version20270107100000`.

### Régression visuelle

Dans le formulaire d’un parcours, **Régression visuelle** compare les copies d’écran de chaque test, étape par étape, avec celles d’un test précédent :

- **Comparaison** : désactivée (par défaut), comparer et afficher l’écart, ou faire échouer le test au-delà du seuil.
- **Seuil de tolérance** : la part des pixels d’une copie d’écran, en %, qui peut changer sans compter comme une régression (1 % par défaut).

Le test est comparé avec le test de **référence** choisi sur la page du parcours (bouton **Définir comme référence**, qui accepte un changement visuel) ou, sans référence, avec le dernier test réussi. Seules les étapes de même rang et de même action sont comparées. Deux pixels diffèrent quand leur écart de couleur perçu dépasse le seuil de pixelmatch (0,1), ce qui ignore le bruit de la compression JPEG. Une page de taille différente compte comme entièrement changée.

L’historique montre l’écart maximal et celui de chaque étape. **Avant / après** ouvre les deux copies d’écran superposées avec un curseur, et le surlignage des pixels modifiés en rouge. Un test qui dépasse le seuil en mode « échec » échoue avec « Régression visuelle », y compris dans les planifications et les scénarios. Le test de référence n’est jamais supprimé par la limite d’historique.

### Scénarios

Un **scénario** (**Automatisation → Scénarios**) enchaîne, dans l’ordre, jusqu’à 20 étapes : tester un parcours web, ou capturer une source (de tout type). Il appartient à une collection, dont les membres le voient s’ils ont aussi accès à la source de chaque étape. **Lancer le scénario** met une exécution en file d’attente pour le worker ; la fiche affiche chaque étape quand elle se termine, avec son statut, sa durée, et un lien vers le test du parcours (qui rejoint aussi l’historique du parcours) ou vers la capture. Une étape échoue quand son parcours échoue, ou quand sa capture n’obtient pas de réponse ou un code HTTP de 400 ou plus. Les 20 dernières exécutions sont conservées.

- **En cas d’échec** : par défaut, le scénario s’arrête et les étapes suivantes sont marquées « Non exécutée » ; il peut aussi continuer avec les étapes suivantes. Dans les deux cas, il est en échec si une étape a échoué.
- **Session du navigateur** : par défaut, les étapes sont indépendantes, comme si chacune était lancée seule. Avec la **session partagée**, les cookies et le stockage local qu’un parcours obtient (une connexion par exemple) passent au parcours suivant, et chaque capture envoie les cookies de la session qui correspondent à son adresse (domaine, chemin, `Secure`, expiration). Le formulaire et la fiche le signalent par un avertissement : les étapes dépendent alors les unes des autres, et une étape agit au nom du compte connecté par une étape précédente. La session ne vit qu’en mémoire pendant l’exécution : elle n’est ni enregistrée ni envoyée à l’IA.
- **Valeurs transmises** : une étape nommée (`login`, lettres, chiffres, `_` et `-`) transmet des valeurs aux étapes suivantes, une par ligne sous la forme `nom = origine`. Une capture lit un chemin de son contenu (`token = data.access_token`, ou `content:…`), un en-tête (`next = header:Location`) ou son code HTTP (`code = status`) ; un parcours lit sa dernière page : le texte d’un élément (`text:#token`), la valeur d’un champ (`value:input[name=id]`), un attribut (`attr:a.next@href`) ou l’adresse (`url`), et un script en transmet avec `keep("nom", valeur)`. Les étapes suivantes les utilisent comme les variables d’environnement, dans l’URL, les en-têtes, les cookies, les paramètres, le corps et les options d’une source, et dans les valeurs saisies par un parcours : `{{steps.login.token}}`. Une valeur introuvable fait échouer l’étape qui la lit ; une valeur qu’aucune étape précédente n’a transmise fait échouer celle qui l’utilise, sans rien envoyer. Comme la session, ces valeurs ne vivent qu’en mémoire pendant l’exécution : l’historique n’en garde que les noms, elles sont masquées comme des secrets dans les étapes des parcours et les messages d’erreur, et l’IA d’un parcours n’en reçoit que les noms. La capture qui les lit garde sa réponse, comme toute capture. Migration `Version20270102100000`.

Une seule exécution à la fois par scénario, 10 lancements au plus par utilisateur en 10 minutes ; une exécution s’arrête après 30 minutes (étapes restantes non exécutées), puisqu’elle occupe un worker `browser` pendant ce temps. Un scénario se planifie comme un parcours (**Planifier** sur sa fiche) : un scénario réussi donne « Réussie », en échec « Vérifications échouées », en erreur « Échec ». Migration `Version20261225100000`.

### Service navigateur

Le service `browser` du `docker-compose.yml` fait tourner le serveur [Playwright](https://playwright.dev) (Chromium headless) construit depuis [`.docker/browser/Dockerfile`](.docker/browser/Dockerfile). Il est seul sur le réseau `browser`, partagé avec `php` et `worker-browser` : les pages qu’il ouvre n’atteignent ni la base, ni nginx, ni pgAdmin, ni MailDev. Sa version doit rester celle de `playwright-core` dans `package.json`. `JOURNEY_BROWSER_URL` donne son adresse (`ws://browser:3000/` par défaut).

Le code des parcours s’exécute comme les vérifications JavaScript, dans QuickJS compilé en WebAssembly (variante asyncify), lancé par [`sandbox/journey-runner.mjs`](sandbox/journey-runner.mjs) avec le modèle de permissions de Node (lecture limitée au script, à QuickJS et à `playwright-core`), un environnement vide et une limite de temps. Il n’a que l’objet `page` : ni réseau, ni fichiers, ni processus. Seules les adresses `http` et `https` peuvent être ouvertes, et les en-têtes de la source ne partent que vers son origine.

Après la mise à jour : `docker compose up -d --build browser`, `docker compose up -d php worker` (pour les relier au réseau `browser`), `npm ci`, puis la migration `Version20261223100000` (`doctrine:migrations:migrate`) et `docker compose restart worker`.

## Documentation pour les assistants IA

Le contexte technique partagé pour les assistants de développement est documenté dans
[`AGENTS.md`](AGENTS.md). Les instructions spécifiques à GitHub Copilot sont dans
[`.github/copilot-instructions.md`](.github/copilot-instructions.md).

## Structures 

    SourceGroup: (collection de sources)
        |-source: (API endpoint)
            |-snapshot (source data snapshoted)

    Comparison:
        |-snapshot (1) (reference data of source)
        |-snapshot (2) (new/comparison data of source)
    
    SourceGroupSnapshot: (collection de captures)
        |-SourceGroup: (collection de sources)
        |- snapshots:
            |-snapshot (1):
                |- source(1)
            |-snapshot (2):
                |- source(2)
            |-snapshot (...):
                |- source(...)
    
    SourceGroupComparison:
        |- SourceGroupSnapshot(1)
        |- SourceGroupSnapshot(2)

    CaptureSchedule: (planification)
        |- SourceGroup (collection de sources) ou Source (une seule source)
        |- référence (facultative) :
            |- SourceGroupSnapshot (collection de captures) pour une collection de sources
            |- Snapshot (capture) pour une seule source
        |- CaptureScheduleRun(...) (historique des exécutions)

## Some rules
* The site is based on **easy admin** dashboard
* When source API got exception, snapshot can't be created
* When creating single comparison (menu "**Comparaisons de sources**"), the comparison si not make immediatly.
You may click on "**Refresh compare data button**" on show comparison page.

## Comparaisons par IA

Appliquez les migrations Doctrine puis définissez `AI_CONNECTOR_KEY` dans le fichier
`.env.local` ou dans les secrets du déploiement. Générez sa valeur une fois avec
`php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`. Conservez cette clé
sur toutes les instances et lors des redéploiements pour pouvoir relire les clés API et les secrets des sources chiffrés.

Dans le **menu latéral → Paramètres → Connecteurs IA** (ou le menu utilisateur en haut à droite), chaque utilisateur peut enregistrer plusieurs clés nommées pour un même fournisseur et choisir la clé active à utiliser (OpenAI, Anthropic, xAI, DeepSeek et Google Gemini). Indiquez une clé API et l’identifiant
d’un modèle accessible à ce compte : le formulaire suggère les modèles courants du fournisseur choisi (le plus performant, polyvalent, rapide, économique) et accepte tout autre identifiant. Une clé laissée vide lors d’une modification est conservée.
**Tester la clé** envoie un court message au modèle enregistré, même si le connecteur est désactivé, et affiche la réponse ou la cause du refus (clé, modèle, crédit) ; le fournisseur peut facturer quelques jetons.
Le premier connecteur actif devient le choix par défaut. Si vous désactivez le choix par défaut,
un autre connecteur actif prend sa place.

Depuis la fiche d’une comparaison, choisissez l’action adaptée aux données à transmettre.

- **Comparer avec une IA** envoie le contenu intégral des deux captures (JSON tel quel, HTML ou XML en texte brut), champs inchangés compris. L’IA compare la première capture, qui sert de référence, à la seconde.
- **Analyser les résultats de comparaison** envoie les différences calculées par cheqGaps pour que l’IA les interprète. Si les captures sont identiques, ce mode le signale directement, sans appel au fournisseur.

Choisissez le connecteur, puis cliquez sur **Prévisualiser le prompt**. La modale affiche les instructions système et le message JSON exact qui seront transmis. Faites défiler le contenu si nécessaire. **Envoyer et analyser** reste visible sous l’aperçu et déclenche l’appel, qui peut être facturé par le fournisseur. Les données transmises sont limitées à 64 000 octets par analyse.

Le résultat est fourni en Markdown. Cliquez sur **Enregistrer l’analyse** pour le retrouver dans la fiche. Chaque utilisateur peut conserver une seule analyse enregistrée par comparaison, quel que soit le mode utilisé.

### Consommation et plafonds

Chaque appel à l’IA enregistre les jetons comptés par le fournisseur (envoyés et reçus, jetons en cache compris pour Claude), avec l’utilisateur, le connecteur, la fonctionnalité (analyse, discussion, vérification en langage naturel, suggestion de vérifications, planification préparée, parcours, synthèse des récapitulatifs) et la planification qui l’a lancé. La page **Paramètres → Consommation IA** affiche ces jetons par mois et par connecteur sur les 12 derniers mois, puis, pour le mois choisi, par fonctionnalité et par planification. Chacun ne voit que ses propres appels.

Une planification peut fixer, à la dernière étape de son assistant, un **plafond IA mensuel** en jetons. Une fois atteint sur le mois civil, ses appels à l’IA (vérifications en langage naturel, analyses, étapes et réparations des parcours lancés par elle ou par son scénario) sont suspendus : la vérification échoue, l’analyse est sautée et le parcours s’arrête, chacun avec le message du plafond, jusqu’au mois suivant ou à un plafond relevé. Sa fiche affiche la consommation du mois. Migration `Version20270108100000` (table `ai_usage`).

### Discussion avec l’IA sur une capture

La fiche d’une capture propose une **discussion avec l’IA** sous forme de chatbot : le bouton flottant **Interroger l’IA**, en bas à droite (ou le bouton du même nom en haut de la page), l’ouvre dans un panneau latéral, et chaque réponse peut être agrandie. On y pose des questions en langage naturel (2 000 caractères au plus), par exemple « Quelles commandes sont en retard ? », puis des questions de suivi : chaque question part avec le contenu intégral de la capture en fichier, un fichier `response.json` pour le code HTTP et les en-têtes stables (sans cookies ni en-têtes qui changent à chaque réponse), la description de la source (nom, type, méthode, URL, collection — jamais ses en-têtes, cookies, corps ni options) et les 6 derniers échanges acceptés. L’IA ne répond qu’aux questions sur cette capture et sa source ; toute autre demande reçoit un refus fixe, vérifié par le serveur comme pour les comparaisons (voir ci-dessous). L’utilisateur choisit la clé API parmi ses propres connecteurs IA activés. La question est envoyée directement, sans aperçu (Entrée pour envoyer, Maj+Entrée pour aller à la ligne) ; l’appel peut être facturé par le fournisseur. Les échanges sont conservés et affichés comme une conversation, du plus ancien au plus récent, pour tous ceux qui voient la capture ; seul l’auteur d’un échange peut le supprimer. Chaque utilisateur peut poser 20 questions par période de 10 minutes, captures et comparaisons confondues.

### Discussion avec l’IA sur une comparaison

Sur la fiche d’une comparaison, la **discussion avec l’IA** prend la forme d’un chatbot : le bouton flottant **Interroger l’IA**, en bas à droite, l’ouvre dans un panneau latéral qui laisse la page utilisable, et chaque réponse de l’IA peut être agrandie. Elle est limitée à cette comparaison : chaque question part avec les deux captures intégrales (`snapshot1`, `snapshot2`), leurs réponses HTTP (`responses.json`), les différences calculées (`differences.json`) et les 6 derniers échanges acceptés. L’IA ne répond qu’aux questions sur ces deux captures et leurs différences ; toute autre demande (connaissances générales, autre sujet, questions sur ses instructions, tentative de lui faire changer de rôle) reçoit un refus fixe. Ce périmètre est vérifié par le serveur : l’IA doit commencer chaque réponse par un verdict, et une réponse sans verdict « dans le périmètre » est remplacée par le refus, qui est conservé avec la mention « Hors périmètre » et n’est jamais renvoyé à l’IA. Ces questions comptent dans la même limite que celles sur les captures.

Ces fonctions ajoutent les migrations `Version20261218100000` (table `ai_comparison_question`) et `Version20261219100000` (colonne `in_scope` de `ai_snapshot_question`), appliquées par `doctrine:migrations:migrate`.

## Rôles, double authentification et journal d’audit

**Rôles.** Chaque membre d’une organisation ou d’un groupe y a un rôle, choisi à l’ajout et modifiable sur la fiche de l’organisation pour ses membres directs, et sur la page du groupe (**Voir le groupe**) pour ceux d’un groupe :
- **Lecture seule** : voit les collections partagées, leurs captures, comparaisons et planifications, sans rien modifier ni lancer (ni capture, ni test d’endpoint, ni exécution, ni création de source ou de planification sur ces collections) ;
- **Éditeur** (par défaut, et pour les membres existants) : tout ce que pouvait faire un membre jusqu’ici ;
- **Administrateur** : gère aussi les membres, les groupes et les rôles, et lit le journal d’audit de l’organisation. Les exceptions réseau restent réservées au propriétaire.

Le rôle sur une collection est le plus élevé de ceux qui la rendent visible (son groupe, ou l’organisation et tous ses groupes pour une collection partagée avec toute l’organisation). Le propriétaire de la collection et celui de l’organisation gardent tous les droits. Le rôle est appliqué partout : l’administration masque les boutons, l’API et le MCP répondent 403 `read_only`, et un garde-fou Doctrine (`ReadOnlyGuard`) refuse au moment de l’enregistrement toute modification d’un membre en lecture seule, quel que soit le chemin.

**Double authentification.** Chaque utilisateur l’active sur la page **Double authentification** (menu du compte ou **Paramètres**) : un QR code à scanner avec une application TOTP (ou la clé à saisir), confirmé par un premier code, puis 10 codes de secours affichés une seule fois. La clé est chiffrée en base comme les secrets des sources ; seules les empreintes des codes de secours sont gardées. Désactiver ou tirer de nouveaux codes demande un code. L’API et le MCP utilisent les jetons d’accès et ne demandent pas de second facteur.

**Journal d’audit** (**Paramètres → Journal d’audit**) : créations, modifications et suppressions de sources, collections et planifications (noms des champs modifiés seulement, jamais les valeurs), jetons d’accès créés et révoqués, membres ajoutés, retirés ou changés de rôle, double authentification activée ou désactivée ; avec l’auteur, la date et le chemin (administration, API, MCP). Les administrateurs d’une organisation y lisent les entrées de celle-ci, chacun les siennes. Les entrées sont gardées un an (purge nocturne). Migration `Version20270110100000`.

### Administrateurs de l’application

Un **administrateur de l’application** (à ne pas confondre avec le rôle Administrateur d’une organisation) peut se connecter en tant qu’un autre utilisateur, pour voir l’application comme cette personne et l’aider. Ce statut se donne et se retire uniquement en ligne de commande ; un compte déjà connecté doit ensuite se reconnecter :

```bash
docker compose exec php php bin/console app:user:administrator utilisateur@example.com
docker compose exec php php bin/console app:user:administrator utilisateur@example.com --revoke
```

La page **Paramètres → Utilisateurs**, visible des seuls administrateurs de l’application, liste les comptes avec un bouton **Se connecter en tant que**. Un bandeau rappelle ensuite sur chaque page de l’administration le compte utilisé, avec **Revenir à mon compte**. Pendant ce temps :

- l’administrateur a exactement les droits de l’utilisateur, sans son mot de passe ni son second facteur, et voit donc ses données ;
- il ne peut modifier ni la double authentification ni les jetons d’accès de l’utilisateur ;
- le journal d’audit enregistre le début, la fin et, sur chaque modification, le nom de l’administrateur ; l’utilisateur les voit dans son propre journal.

On ne peut pas se connecter en tant qu’un autre administrateur de l’application, ni en tant qu’un compte désactivé.

La même page permet de **désactiver**, **réactiver** ou **supprimer** un compte, ou tous ceux que l’on coche :

- **Désactiver** déconnecte la personne et refuse ensuite toute connexion (mot de passe, Google) et ses jetons d’accès. Ses données restent en place, et ses planifications continuent de s’exécuter ;
- **Supprimer** est définitif et emporte ce qui n’appartient qu’au compte : jetons d’accès, connecteurs IA et consommation, canaux, notifications, environnements privés. Un compte propriétaire de collections, d’organisations, de tags ou d’environnements partagés n’est pas supprimé : désactivez-le, ou supprimez d’abord ces éléments. Les planifications qu’il a créées sur les collections d’autres personnes restent, sans propriétaire.

Les administrateurs de l’application voient et gèrent aussi **toutes les organisations** : nom, groupes, membres, rôles et exceptions réseau (dans les plages de l’exploitant), et lisent leur journal d’audit, qui enregistre ces changements. Ils voient, modifient et utilisent aussi les environnements partagés avec une organisation ou un groupe (jamais les valeurs secrètes, ni les environnements personnels). Ils **voient toutes les collections** et leur contenu, privées comprises, dans l’administration comme par l’API et le MCP, et peuvent **supprimer** n’importe laquelle depuis l’administration, avec tout ce qu’elle contient (sources, captures, comparaisons, parcours, scénarios, planifications), ce que le journal d’audit enregistre. Ils peuvent aussi y lancer toutes les actions (captures, tests, parcours, scénarios, planifications, comparaisons) et y créer ou supprimer des éléments. Seule la **modification** de ce qui existe leur est refusée, sauf pour ce qui leur appartient ou est partagé avec eux.

Votre propre compte et ceux des administrateurs de l’application sont protégés : retirez d’abord ce statut. Chaque action est enregistrée dans le journal d’audit. Migrations `Version20270113100000` et `Version20270114100000`.

## Identifiants publics

Chaque élément a un UUID v4 (colonne `uuid`, unique) : c’est lui qui figure dans les adresses de l’administration, les liens, les formulaires, les ancres, l’API, le MCP et les webhooks. Les identifiants numériques restent les clés internes de la base et les numéros affichés, comme « Comparaison n° 12 ». Un UUID ne donne aucun droit : l’accès est vérifié comme avant.

La migration `Version20270120100000` donne un UUID à tous les éléments existants. Arrêtez les workers pendant la mise à jour, puis relancez-les : l’ancien et le nouveau code ne partagent pas les mêmes liens. Les anciennes adresses numériques d’une fiche (`/admin/source/12`) redirigent vers la nouvelle. En revanche, un webhook ou un programme qui enregistrait les `id` numériques renvoyés par l’API doit passer aux UUID.

## API et serveur MCP

cheqGaps s’utilise aussi depuis un programme ou un assistant IA, avec les droits de l’utilisateur : chacun ne voit, par l’API comme par le MCP, que ce que l’administration lui montre.

### Jetons d’accès

Chaque utilisateur crée ses jetons sur la page **Jetons d’accès API** (menu du compte, ou **Paramètres** dans le menu latéral) : un nom et une durée de validité de 30, 90 ou 365 jours. Le jeton (`cs_…`) n’est affiché qu’une fois, juste après sa création ; seule son empreinte SHA-256 est enregistrée (table `api_token`). La page indique la date de dernière utilisation et permet de révoquer un jeton, avec confirmation. Un utilisateur a au plus 20 jetons. Un jeton s’envoie dans l’en-tête `Authorization: Bearer cs_…` ; la session de l’administration n’ouvre ni l’API ni le MCP.

### API JSON

Chaque élément est désigné par son UUID, dans `id` comme dans les champs `*_id` et dans l’adresse de sa page. Les anciens identifiants numériques restent acceptés en entrée, mais ne sont plus renvoyés.

Base : `/api/v1`. Les listes sont paginées (`page`, `per_page` jusqu’à 100) et renvoient `{"data": [...], "meta": {"page", "per_page", "total"}}` ; une fiche renvoie `{"data": {...}}`. Les erreurs renvoient `{"error": {"code", "message", "details"}}`, le message dans la langue de `Accept-Language`.

| Méthode et chemin | Rôle |
|---|---|
| `GET /me` | Compte du jeton, notifications non lues |
| `GET /collections` (`q`), `GET /collections/{id}` | Collections de sources, avec leurs sources |
| `POST /collections`, `PATCH /collections/{id}` | Crée ou modifie une collection : `name`, `description` (texte), `retention_days`, `default_environment` (nom ou identifiant), `comparison_rules` |
| `POST /collections/{id}/capture` (`name`) | Capture toute la collection dans une nouvelle collection de captures |
| `GET /sources` (`q`, `collection_id`), `GET /sources/{id}` | Sources : libellé, type, méthode, URL, collection, tags, noms des en-têtes |
| `POST /sources`, `PATCH /sources/{id}` | Crée une source dans une collection (`collection_id`, `label`, `url`, `type`, `method`, `folder_id`) ou la modifie ; `headers`, `cookies`, `query`, `body`, `options` sont acceptés mais jamais relus (`request` indique seulement s’ils sont remplis) ; aussi `comparison_rules`, `response_schema` |
| `POST /sources/{id}/capture` | Capture la source |
| `GET /captures` (`source_id`, `collection_capture_id`), `GET /captures/{id}` | Captures ; la fiche donne le statut, les en-têtes, les vérifications et le contenu exact (`max_length`, `offset` pour un extrait) |
| `GET /collection-captures` (`collection_id`), `GET /collection-captures/{id}` | Collections de captures |
| `GET /comparisons` (`source_id`, `capture_id`), `GET /comparisons/{id}` | Comparaisons et leurs différences (`max_length`, `offset`) |
| `POST /comparisons` (`capture1_id`, `capture2_id`, `reason`) | Compare deux captures, la première servant de référence |
| `GET /collection-comparisons` (`collection_capture_id`), `GET /collection-comparisons/{id}` | Comparaisons de collections |
| `POST /collection-comparisons` (`collection_capture1_id`, `collection_capture2_id`, `reason`) | Compare deux collections de captures source par source |
| `GET /schedules`, `GET /schedules/{id}` | Planifications, avec leurs 20 dernières exécutions |
| `POST /schedules`, `PATCH /schedules/{id}` | Crée ou modifie une planification, vérifiée comme dans l’assistant : `name`, `target_type` et `target_id`, `cron_expression`, `timezone`, `enabled`, `environment`, `comparison_mode`, `reference_id`, `compared_source_id`, `compared_environment`, `checks`, `notify`, `channel_ids`, `ai_analysis`, `ai_mode`, `ai_connector_id`, `ai_token_limit` |
| `GET /runs/{id}` | Une exécution, à suivre jusqu’à `done` |
| `POST /schedules/{id}/run` | Lance la planification comme **Exécuter maintenant** (réponse 202, le worker l’exécute) |
| `GET /notifications` (`unread_only`) | Notifications de l’utilisateur |
| `POST /notifications/{id}/read` (`read`), `POST /notifications/read-all` | Marque comme lu ou non lu |

Les corps des `POST` et `PATCH` sont en JSON. La configuration de la requête d’une source (valeurs des en-têtes, cookies, paramètres, corps, options) est acceptée en écriture, chiffrée comme dans l’administration, et n’est jamais renvoyée. Un `PATCH` ne change que les champs donnés ; `null` vide un champ facultatif ; un champ inconnu est refusé. Les cibles, environnements, dossiers et références se cherchent parmi ce que l’utilisateur voit (404 sinon) ; les canaux et connecteurs IA d’une planification sont ceux de son propriétaire. Les contraintes des formulaires s’appliquent (expression cron espacée d’au moins 15 minutes, règles de comparaison et de vérification, schéma JSON) : leur non-respect renvoie 422 `validation_failed` avec le détail dans `details`. Une source reste dans sa collection ; l’option `proxy` est refusée. La suppression et le partage restent dans l’administration.

Limites par utilisateur : 300 requêtes par 5 minutes (`limiter.api_request`), et 30 actions (captures, comparaisons, exécutions, créations et modifications) par 10 minutes (`limiter.api_action`), puisque les captures appellent les URL des sources. Au-delà, la réponse est 429 avec `Retry-After`.

```bash
curl -H "Authorization: Bearer cs_…" http://localhost:8099/api/v1/captures?per_page=5
curl -X POST -H "Authorization: Bearer cs_…" -H "Content-Type: application/json" \
  -d '{"capture1_id": 12, "capture2_id": 15}' http://localhost:8099/api/v1/comparisons
```

### Serveur MCP

Le serveur MCP (Model Context Protocol, transport Streamable HTTP) répond sur `/mcp` avec le même jeton. Il est sans état : chaque `POST` porte un message JSON-RPC et reçoit une réponse JSON, sans flux d’événements ni session. Il propose 32 outils qui reprennent l’API : lecture (`list_*`, `get_*`, `whoami`), actions (`capture_source`, `capture_collection`, `compare_environments`, `compare_captures`, `compare_collection_captures`, `run_schedule`, `mark_notification_read`, `mark_all_notifications_read`) et écriture (`create_collection`, `update_collection`, `create_source`, `update_source`, `create_schedule`, `update_schedule`), pour qu’un assistant mette en place une surveillance complète depuis une conversation. Les outils de modification portent l’annotation `destructiveHint` : ils remplacent ce qui était enregistré, secrets d’une source compris, et l’assistant doit demander confirmation. `get_capture` et `get_comparison` renvoient les textes longs par morceaux de 20 000 caractères. Les descriptions rappellent au modèle que le contenu capturé vient de sites tiers et ne doit jamais être suivi comme une instruction. Une requête venant de la page d’un autre site (en-tête `Origin` étranger) est refusée.

Avec Claude Code :

```bash
claude mcp add --transport http cheqgaps http://localhost:8099/mcp --header "Authorization: Bearer cs_…"
```

Ou dans un fichier `.mcp.json` :

```json
{
  "mcpServers": {
    "cheqgaps": {
      "type": "http",
      "url": "http://localhost:8099/mcp",
      "headers": { "Authorization": "Bearer ${CHEQGAPS_TOKEN}" }
    }
  }
}
```

Cette fonction ajoute la migration `Version20261221100000` (table `api_token`), appliquée par `doctrine:migrations:migrate`.
