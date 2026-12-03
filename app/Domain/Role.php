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

    /* admin = Direction, manager = Gestionnaire de stock, clerk = Magasinier, viewer = Consultation. */
    private const PERMISSIONS = [
        'dashboard.view' => ['admin', 'manager', 'clerk', 'viewer'],
        'stock.view' => ['admin', 'manager', 'clerk', 'viewer'],  // articles, niveaux de stock, mouvements (lecture)
        'stock.move' => ['admin', 'manager', 'clerk'],            // entrées, sorties, transferts et déclassements
        'stock.adjust' => ['admin', 'manager'],                   // ajustements d'inventaire et remises en état
        'products.manage' => ['admin', 'manager'],                // création et modification des articles
        'suppliers.manage' => ['admin', 'manager'],               // fournisseurs
        'costs.view' => ['admin', 'manager'],                     // coûts d'achat et valeur du stock
        'reports.view' => ['admin', 'manager'],                   // rapports (ils montrent les valeurs : mêmes rôles que costs.view)
        'reservations.view' => ['admin', 'manager', 'clerk', 'viewer'], // réservations des clients (lecture)
        'reservations.manage' => ['admin', 'manager', 'clerk'],   // réserver, encaisser, livrer, annuler
        'customers.manage' => ['admin', 'manager', 'clerk'],      // clients
        'settings.manage' => ['admin'],                           // catégories et dépôts
        'activity.view' => ['admin', 'manager'],
        'users.manage' => ['admin'],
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
