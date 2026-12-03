# JEK — gestion de stock

Logiciel de gestion de stock : articles, dépôts, mouvements (entrées, sorties, transferts, inventaires), alertes de
seuil, fournisseurs, comptes et journal d'activité. Interface en français et en anglais.

## Pile technique

| Couche | Choix |
| --- | --- |
| Serveur | PHP ≥ 8.2 sans framework (noyau maison dans `app/Core`), MariaDB / MySQL via PDO (requêtes préparées natives) |
| Navigateur | jQuery, DataTables (côté serveur), SweetAlert2, Lucide (icônes), Chart.js, ExcelJS et pdfmake (exports) — tous servis localement depuis `public/assets/vendor` |
| Style | Une feuille `public/assets/css/app.css`, police IBM Plex Sans locale |
| Tests | PHPUnit 11 (`tests/php`) et `node --test` (`tests/js`) |

Aucune dépendance PHP à l'exécution, aucun CDN : l'application fonctionne hors ligne sur un poste XAMPP.

## Installation (XAMPP)

```bash
cp .env.example .env            # adapter APP_COMPANY, APP_BASE_PATH (/JEK sous XAMPP), accès à la base
# créer la base indiquée par DB_NAME (jek_db), encodage utf8mb4
php bin/migrate.php             # crée les tables
php bin/create-admin.php vous@exemple.com "MotDePasse-Long" Prénom Nom
```

Puis ouvrir `http://localhost/JEK`. Pour découvrir le logiciel avec des données d'exemple sur une base vide :
`php bin/seed-demo.php` (refuse de s'exécuter si des articles existent déjà).

Sans Apache : `composer serve` (http://127.0.0.1:8080, laisser `APP_BASE_PATH` vide).

### Commandes

| Commande | Rôle |
| --- | --- |
| `php bin/migrate.php [--status]` | applique les migrations en attente |
| `php bin/create-admin.php <email> <mot de passe> [prénom] [nom]` | crée un compte Direction |
| `php bin/build-lang.php` | régénère `lang/fr.php` et `lang/en.php` |
| `php bin/backup.php` | sauvegarde la base dans `storage/backups` |
| `php bin/seed-demo.php` | jeu de démonstration (base vide uniquement) |
| `php vendor/bin/phpunit` · `node --test "tests/js/*.test.js"` | tests (la base `jek_db_test` est recréée à chaque exécution) |

## Ce que fait le logiciel

- **Articles & stock** — catalogue (référence automatique `ART-0001`, code-barres, catégorie, unité, prix), stock total
  et par dépôt, seuil d'alerte, coût moyen pondéré et valeur du stock. Liste filtrable, triable, exportable en Excel
  et en PDF.
- **Mouvements** — entrée, sortie, transfert entre dépôts, inventaire (on saisit la quantité comptée, l'écart est
  calculé). Chaque mouvement porte une référence `MV-AAAAMM-0001`, un motif, une pièce justificative, son auteur et le
  stock après. Un mouvement ne se modifie pas : une erreur se corrige par un mouvement inverse ou un inventaire.
- **Règles** — une sortie supérieure au stock est refusée (`STOCK_ALLOW_NEGATIVE=true` pour l'autoriser) ; pas de date
  future ; un dépôt qui contient du stock ne se désactive pas ; un article qui a des mouvements ne se supprime pas.
- **Alertes** — ruptures et stocks bas dans la cloche, en pastille dans le menu et sur l'accueil.
- **Rôles**

| Rôle | Peut |
| --- | --- |
| Direction (`admin`) | tout, dont dépôts, catégories, comptes |
| Gestionnaire de stock (`manager`) | articles, mouvements, inventaires, fournisseurs, coûts, journal |
| Magasinier (`clerk`) | entrées, sorties et transferts — sans coûts ni inventaire |
| Consultation (`viewer`) | lecture des articles et des mouvements, sans les coûts |

## Organisation du code

```
app/Core          noyau : App (chaîne HTTP), Router, Request/Response, Database, Validator, View, I18n, Csrf, Session
app/Domain        règles pures : Role (permissions), Movement (types et motifs), StockSettings
app/Repositories  tout le SQL (une classe par agrégat, pagination DataTables commune)
app/Services      règles métier et transactions (StockService, ProductService, ReferenceService…)
app/Controllers   une action = lire la requête, appeler un service, rendre une vue ou du JSON
app/Views         gabarits PHP (layouts/, partials/, un dossier par écran)
public/assets/js  jek-core (utilitaires purs), jek-tables (colonnes), jek-export (Excel/PDF), app (interactions),
                  jek-command (Ctrl+K), live-page (enregistrement sans rechargement), smart-select, un script par écran
database/migrations  fichiers SQL numérotés, appliqués dans l'ordre
lang              catalogues générés par bin/build-lang.php
```

Une requête traverse : routage → langue → jeton CSRF (toute méthode autre que GET) → session → permission de la route
→ contrôleur. Une erreur de validation renvoie au formulaire avec la saisie (ou un JSON 422 pour un envoi en
arrière-plan).

## Conventions d'interface

- **Aucun script dans les pages** (CSP stricte) : les comportements se déclarent par attributs `data-*`, les données
  passent par des blocs `<script type="application/json">`.
- **Toute soumission est confirmée** dans une fenêtre sobre qui résume la saisie (`data-confirm-title`,
  `data-confirm`, `data-confirm-kind` ; `data-no-confirm` pour s'en passer). Suppression : bouton rouge, focus sur
  « Annuler ».
- **Listes** : `<table data-table="nom" data-source="/…/data" data-row-link="/…/{id}">` + une définition dans
  `jek-tables.js` ; filtres dans `<form class="filters" data-filters-for="nom">` avec `data-filter` ; exports par
  `partials/export_buttons`. Une colonne `perm: 'costs'` n'est montrée (et exportée) qu'à qui en a le droit ; le
  serveur retire lui-même la donnée.
- **Enregistrement sur place** : entourer la fiche de `data-live-page`, marquer le formulaire `data-live` ; le
  contrôleur termine par `$this->saved(...)`.
- **Indicateurs cliquables** : `drill(...)` ouvre une fenêtre de détail filtrable et exportable ; `data-set-filter`
  applique un filtre à la liste de la page.
- **Recherche rapide** : Ctrl + K (pages du menu, articles, fournisseurs, comptes) — `SearchController`.
- Toute donnée affichée passe par `e()` ; tout texte par `t('groupe.cle')`.

## Ajouter un module

1. Migration `database/migrations/000N_….sql`.
2. Permission dans `App\Domain\Role`, routes dans `app/routes.php`.
3. Repository (SQL + `SORTABLE`), service (validation, transaction, journal), contrôleur, vues.
4. Définition du tableau dans `jek-tables.js`, entrée du menu dans `app/Views/layouts/app.php`.
5. Textes dans `bin/build-lang.php` puis `php bin/build-lang.php`.
6. Type d'élément dans `ActivityController::ENTITY_TYPES` s'il est journalisé.
7. Tests : les tests du socle vérifient déjà que chaque route a une permission, que chaque clé de texte existe dans
   les deux langues et que chaque colonne triable existe côté serveur.

## Mise en ligne

`APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE=true` (HTTPS), mot de passe de base dédié, et de préférence
un hôte virtuel pointé sur `public/`. À défaut, le `.htaccess` de la racine redirige vers `public/` et bloque les
dossiers internes.
