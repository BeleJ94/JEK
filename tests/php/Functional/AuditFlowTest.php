<?php

declare(strict_types=1);

namespace Tests\Functional;

use Tests\DatabaseTestCase;

/** Audit des mouvements : contrôles calculés sur des mouvements connus, filtres, fiche de contrôle. */
final class AuditFlowTest extends DatabaseTestCase
{
    private int $product;
    private int $author;
    private string $day;

    protected function setUp(): void
    {
        parent::setUp();
        // Un mercredi d'il y a deux à trois semaines : saisies à 10 h dans les heures ouvrées, délai de justificatif écoulé.
        $this->day = date('Y-m-d', strtotime('wednesday last week -7 days'));
        $this->product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-A1', 'Ciment', 'sac', 10, 15)");
        $this->author = $this->createUser('clerk');
    }

    private function move(string $type, string $reason, float $qty, array $extra = []): int
    {
        static $n = 0;
        $n++;

        return $this->db->insert(
            'INSERT INTO stock_movements (reference, voucher_id, type, state, reason, product_id, warehouse_id, quantity, unit_cost, balance_after,
                                          supplier_id, document, moved_on, notes, created_by, created_at)
             VALUES (:ref, :voucher, :type, :state, :reason, :p, 1, :q, :cost, 0, NULL, :doc, :moved, :notes, :u, :created)',
            [
                'ref' => sprintf('MV-T-%04d', $n), 'voucher' => $extra['voucher'] ?? null, 'type' => $type, 'state' => $extra['state'] ?? 'good',
                'reason' => $reason, 'p' => $this->product, 'q' => $qty, 'cost' => $extra['cost'] ?? null, 'doc' => $extra['doc'] ?? null,
                'moved' => $extra['moved'] ?? $this->day, 'notes' => $extra['notes'] ?? null, 'u' => $extra['user'] ?? $this->author,
                'created' => $extra['created'] ?? $this->day . ' 10:00:00',
            ]
        );
    }

    private function voucher(string $ref, bool $signed): int
    {
        return $this->db->insert(
            "INSERT INTO stock_vouchers (reference, type, reason, warehouse_id, moved_on, signed_file, signed_name)
             VALUES (:r, 'out', 'consumption', 1, :d, :f, :n)",
            ['r' => $ref, 'd' => $this->day, 'f' => $signed ? 'proof.pdf' : null, 'n' => $signed ? 'M. Test' : null]
        );
    }

    public function testChecksSummaryTrailAndSheet(): void
    {
        $purchase = $this->move('in', 'purchase', 10, ['cost' => 10]);                                   // achat sans pièce, forte valeur (100)
        $this->move('adjust', 'inventory', -2);                                                         // écart d'inventaire
        $late = $this->move('out', 'consumption', 1, ['moved' => date('Y-m-d', strtotime($this->day . ' -10 days'))]); // saisie tardive
        $this->move('out', 'loss', 1, ['created' => $this->day . ' 22:30:00']);                         // perte, hors heures
        $unsigned = $this->voucher('BS-T-0001', false);
        $signed = $this->voucher('BS-T-0002', true);
        $noProof = $this->move('out', 'consumption', 1, ['voucher' => $unsigned]);                       // bon sans justificatif
        $this->move('out', 'consumption', 1, ['voucher' => $unsigned]);                                  // même bon
        $this->move('out', 'consumption', 1, ['voucher' => $signed]);                                    // justifié : conforme
        $this->move('out', 'other', 1, ['notes' => 'Échantillon client']);                               // « Autre » expliqué : conforme
        $other = $this->move('out', 'other', 1, ['user' => $this->createUser('manager')]);               // « Autre » sans note
        $this->move('transfer', 'transfer', 1);                                                          // conforme

        $auditor = $this->sessionFor($this->createUser('audit'));
        $range = 'from=' . date('Y-m-d', strtotime($this->day . ' -30 days')) . '&to=' . $this->day;
        $s = json_decode($this->http($auditor, 'GET', '/audit/summary?' . $range)->body, true);

        self::assertSame(10, $s['total']);
        $counts = array_column($s['checks'], 'count', 'key');
        self::assertSame(['adjust' => 1, 'backdated' => 1, 'losses' => 1, 'large' => 1, 'no_proof' => 2, 'purchase_doc' => 1, 'other_reason' => 1, 'off_hours' => 1], $counts);
        // Valeur moyenne 20 (200 / 10) : seuil de forte valeur 100 ; seul l'achat (10 × 10) l'atteint.
        self::assertEqualsWithDelta(100.0, $s['large_min'], 0.001);
        // Exceptions (gravité haute ou moyenne) : achat, inventaire, tardif, perte = 4. Les observations (bon sans
        // justificatif, « Autre » sans note, hors heures) restent comptées par contrôle mais pas dans l'indice.
        self::assertSame(4, $s['flagged']);
        self::assertSame(60.0, (float) $s['compliance']);
        self::assertSame('alert', $s['grade']);
        self::assertSame(2, $s['users']);
        $authors = array_column($s['authors'], null, 'user_id');
        self::assertSame(9, $authors[$this->author]['total']);
        self::assertSame(4, $authors[$this->author]['flagged']);
        self::assertSame(2, $authors[$this->author]['high']);

        // Piste d'audit filtrée par contrôle, par auteur, conformes seulement.
        $data = fn (string $q): array => json_decode($this->http($auditor, 'GET', '/audit/data?draw=1&' . $range . '&' . $q)->body, true);
        $backdated = $data('check=backdated');
        self::assertSame(1, $backdated['recordsFiltered']);
        self::assertSame($late, (int) $backdated['data'][0]['id']);
        self::assertSame(10, (int) $backdated['data'][0]['delay']);
        $purchaseRow = $data('check=large')['data'][0];
        self::assertSame($purchase, (int) $purchaseRow['id']);
        self::assertSame(['large', 'purchase_doc'], explode(',', $purchaseRow['flags']));
        self::assertSame(6, $data('check=clean')['recordsFiltered']);
        self::assertSame(4, $data('check=any')['recordsFiltered']);
        self::assertSame(0, $data('check=other_reason&user_id=' . $this->author)['recordsFiltered'], 'Le « Autre » sans note vient d’un autre auteur');
        self::assertSame($other, (int) $data('check=other_reason')['data'][0]['id']);
        self::assertSame(1, $data('check=inconnu&type=adjust')['recordsFiltered'], 'Contrôle inconnu ignoré : seul le filtre de type reste');

        // Fiche de contrôle : signalements, justificatif et autres lignes du même bon.
        $sheet = json_decode($this->http($auditor, 'GET', "/audit/movements/$noProof?$range")->body, true);
        self::assertSame('no_proof', $sheet['flags']);
        self::assertSame('BS-T-0001', $sheet['voucher_reference']);
        self::assertSame(0, (int) $sheet['has_proof']);
        self::assertCount(1, $sheet['siblings']);
        self::assertSame(404, $this->http($auditor, 'GET', '/audit/movements/999999')->status);

        // La page s'affiche avec ses filtres et le menu Audit ; le gestionnaire ne l'a pas.
        $page = $this->http($auditor, 'GET', '/audit')->body;
        self::assertStringContainsString('data-table="audit"', $page);
        self::assertStringContainsString('name="check"', $page);
        self::assertStringNotContainsString('/movements/create', $page, 'Aucun raccourci de saisie pour l\'audit');
        self::assertSame(403, $this->http($this->sessionFor($this->createUser('manager')), 'GET', '/audit/summary')->status);
    }

    public function testEmptyPeriodIsFullyCompliant(): void
    {
        $s = json_decode($this->http($this->sessionFor($this->createUser('admin')), 'GET', '/audit/summary?from=2001-01-01&to=2001-01-31')->body, true);
        self::assertSame(0, $s['total']);
        self::assertSame(100.0, (float) $s['compliance']);
        self::assertSame('good', $s['grade']);
        self::assertSame([], $s['authors']);
        // Dates inversées : remises dans l'ordre.
        $swapped = json_decode($this->http($this->sessionFor($this->createUser('audit')), 'GET', '/audit/summary?from=2001-01-31&to=2001-01-01')->body, true);
        self::assertSame(['2001-01-01', '2001-01-31'], [$swapped['filters']['from'], $swapped['filters']['to']]);
    }
}
