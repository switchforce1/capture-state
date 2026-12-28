# Données de démonstration

Les fixtures créent le minimum pour utiliser l’application dès l’installation : un compte et un exemple de chaque notion de base, puis une seconde organisation, Atlas Retail, avec des groupes métier et des API publiques.

## Les charger

Une fois les services démarrés, les dépendances installées et les migrations appliquées :

```bash
make fixtures
```

Connectez-vous ensuite sur <http://localhost:8099/login> avec `demo@example.com` et le mot de passe `cheqgaps-demo`.

- Si le compte existe déjà, la commande s’arrête avec un message et rien n’est modifié ni ajouté.
- `make fixtures` lance `hautelook:fixtures:load --append --no-bundles`. **Sans `--append`, cette commande vide d’abord la base.**
- `make clean-db` **supprime toute la base**, la recrée et recharge les fixtures (les workers sont arrêtés pendant l’opération).
- Le chargement n’utilise ni le réseau ni `AI_CONNECTOR_KEY`.

## Réservées au développement et aux tests

Le mot de passe est public : rien de tout cela ne doit être accessible en production.

- `hautelook/alice-bundle` est une dépendance `require-dev`, et ses bundles ne sont activés que pour `dev` et `test` (`config/bundles.php`).
- Le dossier `fixtures/` est hors de `src/` : ses classes sont chargées par `autoload-dev` et déclarées sous `when@dev` et `when@test` (`config/services.yaml`).

## Organisation

| Emplacement | Rôle |
| --- | --- |
| `fixtures/data/01_accounts.yaml` | Compte, organisation, groupes |
| `fixtures/data/02_sources.yaml` | Environnement, collection de sources, dossier, tags, sources |
| `fixtures/data/03_captures.yaml` | Captures et comparaisons |
| `fixtures/data/04_schedules.yaml` | Planification |
| `fixtures/data/05_atlas_retail.yaml` | Organisation Atlas Retail : comptes, groupes, environnement, collections, sources et une adresse interdite |
| `fixtures/responses/` | Réponses capturées, nommées dans `rawData` |
| `fixtures/DemoProcessor.php` | Hache le mot de passe, analyse les réponses et calcule les comparaisons |

## Fixtures principales

| Notion | Donnée | Contenu |
| --- | --- | --- |
| Compte | `demo@example.com` | Propriétaire de tout ce qui suit |
| Administrateur de l’application | `admin@example.com` | Gère toutes les organisations et peut se connecter en tant qu’un autre utilisateur (**Paramètres → Utilisateurs**) |
| Organisation | MyCompany | Appartient au compte de démonstration |
| Groupe | Developers | Membres : `developer1@example.com`, `developer2@example.com` |
| Groupe | Quality Analyst | Membres : `quality1@example.com`, `quality2@example.com` |
| Groupe | Product Owners | Membres : `product1@example.com`, `product2@example.com` |
| Environnement | Démo | Variable `baseUrl` = `https://jsonplaceholder.typicode.com` |
| Collection de sources | Démo | Utilise l’environnement Démo par défaut |
| Collection de sources | Partagée | Visible par toute l’organisation MyCompany |
| Dossier | API | Range les deux sources JSON |
| Tag | démo | Au compte de démonstration seulement ; porté par les sources |
| Tag | référence | Créé par l’administrateur de l’application : utilisable par tous |
| Tag | mycompany | Créé par le propriétaire de MyCompany : utilisable par toute l’organisation |
| Tag | développement | Créé par `developer1@example.com` : utilisable et modifiable par le groupe Developers |
| Source JSON | Utilisateur | `{{baseUrl}}/users/1` |
| Source JSON | Tâche | `{{baseUrl}}/todos/1` |
| Source JSON | Articles | Dans Partagée : `{{baseUrl}}/posts/1`, droits hérités |
| Source JSON | Commentaires | Dans Partagée : `{{baseUrl}}/comments/1`, visible par le groupe Developers, modifiable par le compte de démonstration seulement |
| Source « Page web » | Page d’exemple | `https://example.com/`, prête à recevoir un parcours |
| Collections de captures | Démo : hier, Démo : aujourd’hui | Trois captures chacune |
| Comparaison de collections | Démo : hier et aujourd’hui | Utilisateur et Tâche ont changé, Page d’exemple est inchangée |
| Planification | Démo : chaque jour à 8 h | **Désactivée** ; compare avec la capture précédente et vérifie le code HTTP 200 |

Les adresses sont publiques : le bouton **Capturer** fonctionne sur ces sources avec un accès à Internet.

La collection Démo reste privée : elle n’est rattachée ni à MyCompany ni à ses groupes, dont les membres ne la voient donc pas. Tous les comptes ont le même mot de passe, et les membres le rôle par défaut (éditeur).

## Atlas Retail

Cette organisation ne dépend d’aucune autre fixture. Elle appartient à `atlas@example.com` ; tous ses comptes ont le mot de passe `cheqgaps-demo`.

| Groupe | Membres |
| --- | --- |
| Quality Analysts | `atlas-quality1@example.com`, `atlas-quality2@example.com` |
| Financial Services | `atlas-finance1@example.com` à `atlas-finance3@example.com` |
| Merchandising | `atlas-merchandising1@example.com` à `atlas-merchandising3@example.com` |
| Supply Chain | `atlas-supply1@example.com`, `atlas-supply2@example.com` |
| Marketing | `atlas-marketing1@example.com`, `atlas-marketing2@example.com` |

| Collection de sources | Visible par | Sources |
| --- | --- | --- |
| Finance | Financial Services | Taux de l’euro ([Frankfurter](https://frankfurter.dev/)), Taux de référence de la BCE (XML), Inflation et PIB de la France (Banque mondiale) |
| Merchandising | Merchandising et Marketing | Fiche produit et Catégories ([DummyJSON](https://dummyjson.com/)), Produit alimentaire (Open Food Facts), page web Vitrine de la librairie ([Books to Scrape](https://books.toscrape.com/)) |
| Logistique | Supply Chain | Commande (DummyJSON), Jours fériés en France ([Nager.Date](https://date.nager.at/)) |
| Recette | Toute l’organisation | Page web Boutique de test ([Sauce Demo](https://www.saucedemo.com/)) |

L’environnement « API publiques », partagé avec l’organisation, contient les adresses de base. Les tags `finance` et `catalogue` sont utilisables par toute l’organisation. Une adresse est interdite au groupe Quality Analysts (`*.saucedemo.com/admin/*`), sans bloquer aucune source. Aucune de ces API ne demande de clé ; les produits et commandes de DummyJSON sont fictifs. Aucune capture n’est fournie : utilisez **Capturer**, avec un accès à Internet.

## Notions non fournies

Ne sont pas fournis : parcours, scénarios, connecteurs IA, canaux de notification et jetons d’API.

## Les modifier

Mettez les fixtures à jour lors de tout changement important : nouvelle notion de base, champ obligatoire ajouté à une entité ci-dessus, relation ou règle de validation modifiée, constructeur ou service utilisé par `DemoProcessor` modifié.

1. Modifiez les fichiers de `fixtures/data/` (syntaxe [Alice](https://github.com/nelmio/alice)). Gardez le minimum : un exemple par notion, sans secret ni donnée personnelle, et une planification désactivée.
2. Pour une nouvelle capture, ajoutez sa réponse dans `fixtures/responses/`.
3. Mettez à jour le tableau ci-dessus et `tests/Functional/Fixtures/DemoFixturesCest.php`.
4. Vérifiez :

   ```bash
   docker compose exec -T php ./vendor/bin/codecept run Functional Fixtures/DemoFixturesCest.php
   ```

Un compte déjà chargé ne reçoit pas les modifications : repartez d’une base vide avec `make clean-db`.
