<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Security\SiteScope;

/**
 * Demande des articles : quantités livrées aux clients (sorties « vente ») moins les retours clients (entrées « retour »),
 * lues dans le journal des mouvements. Le classement lui-même est fait par App\Domain\Demand.
 */
final class DemandRepository extends Repository
{
    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

    /**
     * Colonnes du classement que l'on peut trier. Le tri se fait en PHP sur les lignes calculées (ProductController::demand) :
     * la valeur est la clé de ligne utilisée ; la classe se trie comme le rang.
     */
    public const SORTABLE = [
        'rank' => 'rank',
        'name' => 'name',
        'category_name' => 'category_name',
        'class' => 'rank',
        'sold' => 'sold',
        'share' => 'share',
        'previous' => 'previous',
        'change' => 'change',
        'available' => 'available',
        'cover_days' => 'cover_days',
    ];

    /** Mouvements qui comptent comme demande, avec leur signe : livraison +, retour −. */
    private const SALES = "((m.type = 'out' AND m.reason = 'sale') OR (m.type = 'in' AND m.reason = 'return'))";
    private const SIGNED = "CASE WHEN m.type = 'out' THEN m.quantity ELSE -m.quantity END";

    /**
     * Articles actifs avec leurs ventes nettes sur la période et la période précédente, et leur stock disponible
     * (bon état non réservé). Filtres : category_id, warehouse_id.
     *
     * @param array{from: string, to: string, prev_from: string, prev_to: string} $period dates AAAA-MM-JJ
     * @return list<array<string, mixed>>
     */
    public function totals(array $period, array $filters): array
    {
        $where = ['p.is_active = 1'];
        $params = [
            'f1' => $period['from'], 't1' => $period['to'],
            'f2' => $period['prev_from'], 't2' => $period['prev_to'],
            'f3' => $period['prev_from'], 't3' => $period['to'],
        ];
        // Dépôts affichés (App\Security\SiteScope), puis le dépôt choisi dans le filtre.
        $mWarehouse = ' AND ' . $this->scope->sql('m.warehouse_id');
        $lWarehouse = ' WHERE ' . $this->scope->sql('warehouse_id');
        if (!empty($filters['warehouse_id'])) {
            $mWarehouse .= ' AND m.warehouse_id = :w1';
            $lWarehouse .= ' AND warehouse_id = :w2';
            $params['w1'] = $params['w2'] = (int) $filters['warehouse_id'];
        }
        if (!empty($filters['category_id'])) {
            $where[] = 'p.category_id = :cat';
            $params['cat'] = (int) $filters['category_id'];
        }

        $sql = 'SELECT p.id, p.sku, p.name, p.unit, c.name AS category_name,
                COALESCE(s.sold, 0) AS sold, COALESCE(s.previous, 0) AS previous, COALESCE(l.available, 0) AS available
            FROM products p
            LEFT JOIN categories c ON c.id = p.category_id
            LEFT JOIN (
                SELECT m.product_id,
                    SUM(CASE WHEN m.moved_on BETWEEN :f1 AND :t1 THEN ' . self::SIGNED . ' ELSE 0 END) AS sold,
                    SUM(CASE WHEN m.moved_on BETWEEN :f2 AND :t2 THEN ' . self::SIGNED . ' ELSE 0 END) AS previous
                FROM stock_movements m
                WHERE ' . self::SALES . ' AND m.moved_on BETWEEN :f3 AND :t3' . $mWarehouse . '
                GROUP BY m.product_id
            ) s ON s.product_id = p.id
            LEFT JOIN (
                SELECT product_id, SUM(GREATEST(quantity - reserved_quantity, 0)) AS available
                FROM stock_levels' . $lWarehouse . '
                GROUP BY product_id
            ) l ON l.product_id = p.id
            WHERE ' . implode(' AND ', $where);

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Ventes nettes par article et par mois, de $from (premier jour d'un mois) à $to.
     *
     * @return array<int, array<string, float>> [idArticle => ['AAAA-MM' => quantité]]
     */
    public function monthly(string $from, string $to, array $filters): array
    {
        $params = ['f' => $from, 't' => $to];
        $warehouse = ' AND ' . $this->scope->sql('m.warehouse_id');
        if (!empty($filters['warehouse_id'])) {
            $warehouse .= ' AND m.warehouse_id = :w';
            $params['w'] = (int) $filters['warehouse_id'];
        }
        $rows = $this->db->fetchAll(
            "SELECT m.product_id, DATE_FORMAT(m.moved_on, '%Y-%m') AS month, SUM(" . self::SIGNED . ') AS qty
             FROM stock_movements m
             WHERE ' . self::SALES . ' AND m.moved_on BETWEEN :f AND :t' . $warehouse . '
             GROUP BY m.product_id, month',
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['product_id']][$row['month']] = (float) $row['qty'];
        }

        return $out;
    }
}
