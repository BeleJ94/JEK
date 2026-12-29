<?php

declare(strict_types=1);

namespace App\Repositories;

/** Taux de change (exchange_rates) : jamais modifiés, un nouveau taux s'ajoute. */
final class ExchangeRateRepository extends Repository
{
    /** Taux en vigueur ce jour-là : date la plus récente, puis dernier saisi. */
    public function current(string $currency, string $day): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, currency, rate, effective_on, created_at FROM exchange_rates WHERE currency = :c AND effective_on <= :d ORDER BY effective_on DESC, id DESC LIMIT 1',
            ['c' => $currency, 'd' => $day]
        );
    }

    /** Derniers taux d'une monnaie, du plus récent au plus ancien, avec leur auteur. */
    public function history(string $currency, int $limit = 30): array
    {
        return $this->db->fetchAll(
            "SELECT e.id, e.rate, e.effective_on, e.created_at, CONCAT(u.first_name, ' ', u.last_name) AS user_name
               FROM exchange_rates e LEFT JOIN users u ON u.id = e.created_by WHERE e.currency = :c ORDER BY e.effective_on DESC, e.id DESC LIMIT " . $limit,
            ['c' => $currency]
        );
    }

    public function insert(string $currency, float $rate, string $day, ?int $userId): int
    {
        return $this->db->insert('INSERT INTO exchange_rates (currency, rate, effective_on, created_by) VALUES (:c, :r, :d, :u)',
            ['c' => $currency, 'r' => $rate, 'd' => $day, 'u' => $userId]);
    }
}
