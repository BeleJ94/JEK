<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Rôles et permissions. Chaque route déclare la permission qu'elle exige (app/routes.php) ;
 * un nouveau module ajoute ses permissions ici, et un nouveau rôle une valeur à l'ENUM users.role (migration).
 */
enum Role: string
{
    case Admin = 'admin';
    case Manager = 'manager';
    case Clerk = 'clerk';
    case Viewer = 'viewer';
    case Finance = 'finance';
    case Audit = 'audit';

    /*
     * admin = Direction, manager = Gestionnaire de stock, clerk = Magasinier, viewer = Consultation, finance = Financier,
     * audit = Audit.
     * Magasinier : le stock en quantités (articles, mouvements, bons, réservations et livraisons à préparer), sans aucun
     * montant ; il livre, mais ne réserve, n'encaisse ni ne facture.
     * Financier : tous les chiffres (coûts, valeur du stock, prix, factures, paiements, rapports) ; il réserve, encaisse et
     * modifie les prix d'une facture, mais ne livre pas et ne touche pas au stock. Il ne voit ni les
     * articles, ni le stock, ni les mouvements et bons de stock (menus Articles & stock et Mouvements masqués).
     * Audit : lecture seule de tout (stock, montants, coûts, ventes, rapports, journal) et page d'audit des mouvements ;
     * n'enregistre rien. Le Gestionnaire de stock n'a pas l'audit : on ne contrôle pas ses propres saisies.
     */
    private const PERMISSIONS = [
        'dashboard.view' => ['admin', 'manager', 'clerk', 'viewer', 'finance', 'audit'],
        'stock.view' => ['admin', 'manager', 'clerk', 'viewer', 'audit'], // articles, niveaux de stock, mouvements et bons (lecture) ; pas le Financier
        'stock.move' => ['admin', 'manager', 'clerk'],            // entrées, sorties, transferts et déclassements
        'exits.approve' => ['admin'],                             // sortie hors vente ou entrée : enregistrer directement, et accorder ou refuser les demandes du dépôt
        'stock.adjust' => ['admin', 'manager'],                   // ajustements d'inventaire et remises en état
        'products.manage' => ['admin', 'manager'],                // création et modification des articles
        'suppliers.manage' => ['admin', 'manager'],               // fournisseurs
        'purchases.view' => ['admin', 'manager', 'clerk', 'viewer', 'finance', 'audit'], // commandes fournisseurs (sans montant pour le magasinier)
        'purchases.manage' => ['admin', 'manager'],               // commander, annuler, clôturer (réception : stock.move ; paiement : treasury.manage)
        'amounts.view' => ['admin', 'manager', 'viewer', 'finance', 'audit'], // prix de vente, totaux, paiements : tout montant
        'costs.view' => ['admin', 'manager', 'finance', 'audit'],          // coûts d'achat et valeur du stock
        'reports.view' => ['admin', 'manager', 'finance', 'audit'],        // rapports (ils montrent les valeurs : mêmes rôles que costs.view)
        'stock_reports.view' => ['admin', 'manager', 'audit'],           // rapports de stock (bon état, mauvais état, mouvements) : pas le Financier
        'reservations.view' => ['admin', 'manager', 'clerk', 'viewer', 'finance', 'audit'], // réservations (sans montant pour le magasinier)
        'reservations.manage' => ['admin', 'manager', 'finance'], // réserver, annuler (le Financier aussi, depuis le 2026-12-14)
        'deliveries.view' => ['admin', 'manager', 'clerk', 'viewer', 'audit'], // menu Livraisons (listes) ; pas le Financier, qui voit les bons depuis ses réservations et factures
        'deliveries.manage' => ['admin', 'manager', 'clerk'],     // livrer, retour client, dépôt du bon de livraison signé
        'invoices.view' => ['admin', 'manager', 'viewer', 'finance', 'audit'], // factures
        'invoices.manage' => ['admin', 'manager', 'finance'],     // émettre une facture, modifier ses prix et remises
        'payments.manage' => ['admin', 'manager', 'finance'],     // encaisser un paiement
        'credit.approve' => ['admin', 'finance'],                 // autoriser la livraison d'une réservation pas encore soldée
        'returns.approve' => ['admin', 'finance'],                // accorder l'avoir d'un retour client constaté par le dépôt
        'customers.view' => ['admin', 'manager', 'finance', 'audit'],      // clients et leur compte
        'customers.manage' => ['admin', 'manager'],               // créer et modifier un client
        'settings.manage' => ['admin'],                           // catégories et dépôts
        'rates.manage' => ['admin'],                              // taux de change
        'activity.view' => ['admin', 'manager', 'audit'],
        'treasury.view' => ['admin', 'manager', 'finance', 'audit'],  // trésorerie : soldes, journal, clôtures, rapports
        'treasury.manage' => ['admin', 'finance'],                     // recettes, dépenses, virements, clôture de caisse, justificatifs
        'treasury.accounts' => ['admin'],                               // créer et modifier les comptes de trésorerie
        'audit.view' => ['audit'],                               // audit des mouvements : le compte Audit seul (la Direction non plus, depuis le 2026-12-14)
        'users.manage' => ['admin'],
        'data.import' => ['admin'],                               // importer les référentiels depuis le modèle Excel
        'data.reset' => ['admin'],                                // réinitialiser les données (Administration → Réinitialisation)
    ];

    public function can(string $permission): bool
    {
        return in_array($this->value, self::PERMISSIONS[$permission] ?? [], true);
    }

    /** Page d'accueil après connexion. */
    public function homePath(): string
    {
        return '/';
    }

    public function labelKey(): string
    {
        return 'role.' . $this->value;
    }

    /** @return list<string> */
    public static function permissions(): array
    {
        return array_keys(self::PERMISSIONS);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $r): string => $r->value, self::cases());
    }
}
