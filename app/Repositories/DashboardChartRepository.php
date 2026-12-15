<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Security\SiteScope;

/**
 * Données des graphiques de l'accueil (DashboardService) : stock par dépôt, variation quotidienne de la valeur du stock,
 * montants réservés, facturés et encaissés par jour.
 */
final class DashboardChartRepository extends Repository
{
    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

    /** Stock de chaque dépôt actif : bon état, dont réservé, mauvais état (sommes de quantités) et valeur du bon état. */
    public function stockByWarehouse(): array
    {
        return $this->db->fetchAll(
            'SELECT w.id, w.name,
                    COALESCE(SUM(sl.quantity), 0) AS good, COALESCE(SUM(sl.reserved_quantity), 0) AS reserved,
                    COALESCE(SUM(sl.bad_quantity), 0) AS bad, COALESCE(SUM(sl.quantity * p.cost), 0) AS value,
                    COALESCE(SUM(sl.quantity > 0), 0) AS products
               FROM warehouses w
               LEFT JOIN stock_levels sl ON sl.warehouse_id = w.id
               LEFT JOIN products p ON p.id = sl.product_id
              WHERE w.is_active = 1 AND ' . $this->scope->sql('w.id') . '
              GROUP BY w.id, w.name
              ORDER BY good DESC, w.name'
        );
    }

    /**
     * Variation de la valeur du stock en bon état, par jour depuis $since, au coût actuel de chaque article :
     * entrées, sorties et écarts d'inventaire du bon état ; un déclassement la diminue, une remise en état l'augmente ;
     * un transfert ne la change pas.
     *
     * @return array<string, float> [AAAA-MM-JJ => variation]
     */
    public function valueChanges(string $since): array
    {
        $rows = $this->db->fetchAll(
            "SELECT m.moved_on AS day, SUM(p.cost * CASE
                        WHEN m.type = 'in' AND m.state = 'good' THEN m.quantity
                        WHEN m.type = 'out' AND m.state = 'good' THEN -m.quantity
                        WHEN m.type = 'adjust' AND m.state = 'good' THEN m.quantity
                        WHEN m.type = 'downgrade' THEN -m.quantity
                        WHEN m.type = 'restore' THEN m.quantity
                        ELSE 0 END) AS delta
               FROM stock_movements m JOIN products p ON p.id = m.product_id
              WHERE m.moved_on >= :since AND " . $this->scope->sql('m.warehouse_id') . "
              GROUP BY m.moved_on",
            ['since' => $since]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['day']] = (float) $row['delta'];
        }

        return $out;
    }

    /**
     * Montants par jour depuis $since : réservé (date de réservation), facturé (date de facture), encaissé (date du
     * paiement). Les réservations annulées et leurs factures ne comptent pas.
     *
     * @return list<array{day: string, kind: string, n: float|string}>
     */
    public function salesDaily(string $since): array
    {
        $r = $this->scope->sql('r.warehouse_id');

        return $this->db->fetchAll(
            "SELECT r.reserved_on AS day, 'reserved' AS kind, SUM(r.total) AS n FROM reservations r
              WHERE r.status <> 'cancelled' AND $r AND r.reserved_on >= :s1 GROUP BY r.reserved_on
             UNION ALL
             SELECT i.invoiced_on, 'invoiced', SUM(r.total) FROM invoices i JOIN reservations r ON r.id = i.reservation_id
              WHERE r.status <> 'cancelled' AND $r AND i.invoiced_on >= :s2 GROUP BY i.invoiced_on
             UNION ALL
             SELECT p.paid_on, 'collected', SUM(p.amount) FROM reservation_payments p JOIN reservations r ON r.id = p.reservation_id
              WHERE $r AND p.paid_on >= :s3 GROUP BY p.paid_on",
            ['s1' => $since, 's2' => $since, 's3' => $since]
        );
    }

    /** Reste à encaisser aujourd'hui : total moins payé des réservations non annulées. */
    public function outstanding(): float
    {
        return (float) $this->db->fetchValue(
            "SELECT COALESCE(SUM(GREATEST(total - paid_amount, 0)), 0) FROM reservations r WHERE status <> 'cancelled' AND " . $this->scope->sql('r.warehouse_id')
        );
    }
}
