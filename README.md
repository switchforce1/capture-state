# capture-state
## Introduction

Capture et stocke un etat d'une donnée à un instant T.

## MailDev en local

La stack Docker inclut MailDev pour recevoir les e-mails de test. Depuis la machine hôte, ouvrez [la boîte de réception](http://127.0.0.1:18099) et utilisez `127.0.0.1:15498` pour le SMTP. Depuis un service de la stack Docker, utilisez `maildev:1025` pour le SMTP.

En cas de conflit, définissez `MAILDEV_HOST_WEB_PORT` et `MAILDEV_HOST_SMTP_PORT` pour changer les ports hôte.

## pgAdmin en local

Lancez le service avec `docker compose up -d pgadmin`, puis ouvrez [pgAdmin](http://127.0.0.1:18098). Le compte local initial est `admin@example.com` avec le mot de passe `capture-state-local`. Vous pouvez définir `PGADMIN_DEFAULT_EMAIL` et `PGADMIN_DEFAULT_PASSWORD` avant le premier démarrage, ainsi que `PGADMIN_HOST_PORT` pour changer le port hôte.

Dans **Servers → Capture State**, saisissez le mot de passe PostgreSQL configuré dans `.docker/.env`. Le serveur préconfiguré accède à la base `snapshot` via `db:5432`. Le volume `pgadmin-data` conserve vos réglages pgAdmin.

## Comptes et partage

Après application des migrations, créez un compte pour chaque personne qui doit accéder à l’administration. La commande demande le mot de passe de façon interactive.

```bash
docker compose exec php php bin/console app:user:create utilisateur@example.com
```

Sur la page de connexion, **Mot de passe oublié ?** permet de demander un lien en saisissant son adresse e-mail. Le lien expire après 30 minutes et devient inutilisable après le changement du mot de passe. En local, le message arrive dans MailDev.

Sur une instance déployée, définissez `MAILER_DSN` avec le transport SMTP, `PASSWORD_RESET_FROM` avec l’adresse d’expédition et `PASSWORD_RESET_BASE_URL` avec l’URL publique HTTPS de l’application.

Pour inviter une personne à créer son compte, générez un lien temporaire et transmettez-le directement à son titulaire. L’option `--reset` permet aussi de générer un lien de réinitialisation manuellement.

```bash
docker compose exec php php bin/console app:user:link utilisateur@example.com
docker compose exec php php bin/console app:user:link utilisateur@example.com --reset
```

Utilisez `--base-url` si l’instance se trouve à une autre adresse que `http://localhost:8099`.

Connectez-vous sur [Capture State](http://localhost:8099/login). Dans **Sécurité → Organisations**, vous pouvez ajouter un utilisateur à plusieurs organisations, directement ou via leurs groupes. Chaque groupe relève d’une seule organisation.

Une collection de sources peut rester privée, être rattachée directement à une organisation, ou être rattachée à un groupe de cette organisation. Les ressources rattachées uniquement à l’organisation sont partagées avec ses membres. Les ressources rattachées à un groupe sont partagées avec les membres de ce groupe et le propriétaire de l’organisation. Le propriétaire de la collection conserve son accès.

Les nouvelles collections de sources sont privées jusqu’à leur rattachement. Pour récupérer les données créées avant l’ajout des comptes, attribuez-les explicitement au compte chargé de les gérer.

```bash
docker compose exec php php bin/console app:captures:claim-legacy utilisateur@example.com
```

### Migration sur PostgreSQL 9.6

Sur une base où les migrations précédentes sont déjà appliquées, exécutez la migration de sécurité avec Doctrine. Si DBAL bloque sur la colonne système `a.attidentity` de PostgreSQL 9.6, cette commande applique le SQL de la même migration et consigne sa version dans une seule transaction. À exécuter une fois par base.

```bash
set -o pipefail
docker compose exec -T php php <<'PHP' | docker compose exec -T db sh -c 'psql -X -v ON_ERROR_STOP=1 -1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
<?php
require 'vendor/autoload.php';
require 'src/Migrations/Version20261207120000.php';
$connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_pgsql', 'serverVersion' => '9.6']);
$migration = new App\Migrations\Version20261207120000($connection, new Psr\Log\NullLogger());
$migration->up(new Doctrine\DBAL\Schema\Schema());
foreach ($migration->getSql() as $query) {
  echo $query->getStatement(), ";\n";
}
echo "INSERT INTO doctrine_migration_versions (version, executed_at, execution_time) VALUES ('App\\Migrations\\Version20261207120000', CURRENT_TIMESTAMP, 0);\n";
PHP
```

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
    
    SourceGroupSnapshot: (capture d’une collection)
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

## Some rules
* The site is based on **easy admin** dashboard
* When source API got exception, snapshot can't be created
* When creating single comparison (menu "**Comparaisons de sources**"), the comparison si not make immediatly.
You may click on "**Refresh compare data button**" on show comparison page.

## Comparaisons par IA

Appliquez les migrations Doctrine puis définissez `AI_CONNECTOR_KEY` dans le fichier
`.env.local` ou dans les secrets du déploiement. Générez sa valeur une fois avec
`php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`. Conservez cette clé
sur toutes les instances et lors des redéploiements pour pouvoir relire les clés API chiffrées.

Dans le **menu latéral → Paramètres → Connecteurs IA** (ou le menu utilisateur en haut à droite), chaque utilisateur peut enregistrer plusieurs clés nommées pour un même fournisseur et choisir la clé active à utiliser (OpenAI, Anthropic, xAI et DeepSeek). Indiquez une clé API et l’identifiant
d’un modèle accessible à ce compte. Une clé laissée vide lors d’une modification est conservée.
Le premier connecteur actif devient le choix par défaut. Si vous désactivez le choix par défaut,
un autre connecteur actif prend sa place.

Depuis la fiche d’une comparaison, choisissez l’action adaptée aux données à transmettre.

- **Comparer avec une IA** envoie le contenu intégral des deux captures (JSON tel quel, HTML ou XML en texte brut), champs inchangés compris. L’IA compare la première capture, qui sert de référence, à la seconde.
- **Analyser les résultats de comparaison** envoie les différences calculées par Capture State pour que l’IA les interprète. Si les captures sont identiques, ce mode le signale directement, sans appel au fournisseur.

Choisissez le connecteur, puis cliquez sur **Prévisualiser le prompt**. La modale affiche les instructions système et le message JSON exact qui seront transmis. Faites défiler le contenu si nécessaire. **Envoyer et analyser** reste visible sous l’aperçu et déclenche l’appel, qui peut être facturé par le fournisseur. Les données transmises sont limitées à 64 000 octets par analyse.

Le résultat est fourni en Markdown. Cliquez sur **Enregistrer l’analyse** pour le retrouver dans la fiche. Chaque utilisateur peut conserver une seule analyse enregistrée par comparaison, quel que soit le mode utilisé.
