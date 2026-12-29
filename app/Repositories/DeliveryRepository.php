<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;
use App\Core\Database;
use App\Security\SiteScope;

/**
 * Bons de livraison. Un bon est créé à chaque remise de marchandise d'une réservation (ReservationService::deliver) ;
 * une réservation peut en avoir plusieurs. Après la remise, le bon signé par le client y est déposé (DeliveryService).
 */
final class DeliveryRepository extends Repository
{
    public function __construct(Database $db, private readonly SiteScope $scope)
    {
        parent::__construct($db);
    }

    public const SORTABLE = [
        'reference' => 'd.reference',
        'delivered_on' => 'd.delivered_on',
        'customer_name' => 'c.name',
        'reservation_reference' => 'r.reference',
        'items' => 'items',
        'received_by' => 'd.received_by',
        'signed_at' => 'd.signed_at',
    ];

    private const ARTICLES = "(SELECT GROUP_CONCAT(p.name ORDER BY x.id SEPARATOR ', ') FROM delivery_lines x JOIN reservation_lines l ON l.id = x.line_id JOIN products p ON p.id = l.product_id WHERE x.delivery_id = d.id)";

    private const SELECT = "d.id, d.reference, d.reservation_id, d.delivered_on, d.proof, d.received_by, d.signed_name, d.signed_mime, d.signed_at, d.created_at,
        r.reference AS reservation_reference, r.status AS reservation_status, c.id AS customer_id, c.name AS customer_name, c.phone AS customer_phone, w.name AS warehouse_name,
        CONCAT(u.first_name, ' ', u.last_name) AS user_name, CONCAT(s.first_name, ' ', s.last_name) AS signed_by_name";

    private const FROM = 'deliveries d
        JOIN reservations r ON r.id = d.reservation_id
        JOIN customers c ON c.id = r.customer_id
        JOIN warehouses w ON w.id = r.warehouse_id
        LEFT JOIN users u ON u.id = d.created_by
        LEFT JOIN users s ON s.id = d.signed_by';

    /** Filtres : signed (yes | no), customer_id, reservation_id, from, to. */
    public function datatable(DataTableRequest $dt, array $filters): array
    {
        [$where, $params] = $this->conditions($filters);

        return $this->paginate($dt, self::SELECT . ', (SELECT COUNT(*) FROM delivery_lines x WHERE x.delivery_id = d.id) AS items, ' . self::ARTICLES . ' AS articles',
            self::FROM, [], [], $where, $params, ['d.reference', 'r.reference', 'c.name', 'd.received_by', 'd.proof', self::ARTICLES]);
    }

    /** @return array{count: int, signed: int, unsigned: int} */
    public function totals(array $filters): array
    {
        [$where, $params] = $this->conditions($filters);
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n, COALESCE(SUM(d.signed_at IS NOT NULL), 0) AS signed FROM ' . self::FROM . ' WHERE ' . implode(' AND ', $where ?: ['1=1']),
            $params
        ) ?? [];

        return ['count' => (int) ($row['n'] ?? 0), 'signed' => (int) ($row['signed'] ?? 0), 'unsigned' => (int) ($row['n'] ?? 0) - (int) ($row['signed'] ?? 0)];
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} */
    private function conditions(array $filters): array
    {
        // Documents d'un dépôt affiché : App\Security\SiteScope.
        $where = [$this->scope->sql('r.warehouse_id')];
        $params = [];
        foreach (['customer_id' => 'r.customer_id', 'reservation_id' => 'd.reservation_id'] as $key => $column) {
            if (!empty($filters[$key])) {
                $where[] = "$column = :f_$key";
                $params["f_$key"] = $filters[$key];
            }
        }
        if (in_array($filters['signed'] ?? null, ['yes', 'no'], true)) {
            $where[] = 'd.signed_at IS ' . ($filters['signed'] === 'yes' ? 'NOT NULL' : 'NULL');
        }
        if (!empty($filters['from'])) {
            $where[] = 'd.delivered_on >= :f_from';
            $params['f_from'] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'd.delivered_on <= :f_to';
            $params['f_to'] = $filters['to'];
        }

        return [$where, $params];
    }

    /** Un bon, avec son fichier signé (signed_file : nom de rangement, jamais montré). */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT ' . self::SELECT . ', d.signed_file FROM ' . self::FROM . ' WHERE d.id = :id AND ' . $this->scope->allowedSql('r.warehouse_id'), ['id' => $id]);
    }

    /** Lignes d'un bon : commandé sur la réservation, livré par ce bon, déjà livré en tout. */
    public function lines(int $id): array
    {
        return $this->db->fetchAll(
            'SELECT x.quantity, l.quantity AS ordered, l.delivered_quantity AS delivered_total, l.product_id, p.sku, p.name AS product_name, p.unit
               FROM delivery_lines x JOIN reservation_lines l ON l.id = x.line_id JOIN products p ON p.id = l.product_id WHERE x.delivery_id = :id ORDER BY x.id',
            ['id' => $id]
        );
    }

    public function setSigned(int $id, string $file, string $name, string $mime, ?string $receivedBy, ?int $userId): void
    {
        $this->db->execute(
            'UPDATE deliveries SET signed_file = :f, signed_name = :n, signed_mime = :m, received_by = :r, signed_at = NOW(), signed_by = :u WHERE id = :id',
            ['f' => $file, 'n' => $name, 'm' => $mime, 'r' => $receivedBy, 'u' => $userId, 'id' => $id]
        );
    }
}
