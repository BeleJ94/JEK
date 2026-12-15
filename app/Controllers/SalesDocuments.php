<?php

declare(strict_types=1);

namespace App\Controllers;

/**
 * Contenu des PDF qui accompagnent une réservation : bon de livraison et avoir. Même forme que la facture
 * (JEKExport.invoiceDocDefinition), textes déjà traduits et formatés ; la vue y ajoute le nom de l'entreprise.
 */
final class SalesDocuments
{
    /** Bon de livraison : ce qui est remis ce jour-là, à faire signer par le client. */
    public static function delivery(array $r, array $note): array
    {
        $rows = [];
        $total = 0.0;
        foreach ($note['lines'] as $i => $line) {
            $total += (float) $line['quantity'];
            $rows[] = ['no' => (string) ($i + 1), 'label' => $line['product_name'], 'sub' => $line['sku'],
                'visits' => format_qty($line['ordered']) . ' ' . $line['unit'], 'amount' => format_qty($line['quantity']) . ' ' . $line['unit']];
        }

        return self::base($r, t('deliveries.word'), (string) $note['reference'], t('deliveries.stamp'), 'due', t('deliveries.delivered_to')) + [
            'meta' => array_values(array_filter([
                [t('fields.delivered_on'), format_date($note['delivered_on']), true],
                [t('entity.reservation'), $r['reference'], false],
                $r['customer_ref'] ? [t('fields.customer_ref'), $r['customer_ref'], false] : null,
                [t('fields.warehouse_id'), $r['warehouse_name'], false],
            ])),
            'head' => ['#', t('fields.product_id'), t('deliveries.ordered'), t('deliveries.delivered')],
            'lines' => $rows,
            'notes' => [t('deliveries.sign_note')],
            'totals' => [[t('deliveries.items'), (string) count($rows)]],
            'due' => [t('deliveries.total_qty'), format_qty($total)],
            'footer' => $note['reference'] . ' · ' . format_date($note['delivered_on']),
        ] + self::signatures([[t('sign.delivered_by'), $r['warehouse_name']], [t('sign.received_by_customer'), $r['customer_name']]]);
    }

    /** Avoir : marchandise reprise et montant déduit de ce que le client doit. */
    public static function credit(array $r, array $note): array
    {
        $rows = [];
        foreach ($note['lines'] as $i => $line) {
            $rows[] = ['no' => (string) ($i + 1), 'label' => $line['product_name'], 'sub' => $line['sku'] . ' · ' . t('stock_state.' . $line['state']),
                'visits' => format_qty($line['quantity']) . ' ' . $line['unit'], 'amount' => '− ' . format_money($line['amount']), 'credit' => true];
        }

        return self::base($r, t('credits.word'), (string) $note['reference'], t('credits.stamp'), 'paid', t('invoices.billed_to')) + [
            'meta' => array_values(array_filter([
                [t('fields.returned_on'), format_date($note['returned_on']), false],
                [t('entity.reservation'), $r['reference'], false],
                $r['invoice_reference'] ? [t('entity.invoice'), $r['invoice_reference'], false] : null,
                [t('credits.amount'), format_money($note['amount']), true],
            ])),
            'head' => ['#', t('fields.product_id'), t('credits.returned'), t('js.amount')],
            'lines' => $rows,
            'notes' => [t('credits.reason_is', ['reason' => $note['reason']]), t('credits.pdf_note')],
            'signatures' => self::signatures([[t('sign.issued_by'), $r['warehouse_name']], [t('sign.customer'), $r['customer_name']]])['signatures'],
            'sign' => self::signatures([])['sign'],
            'totals' => [[t('credits.lines'), (string) count($rows)]],
            'due' => [t('credits.amount'), format_money($note['amount'])],
            'footer' => $note['reference'] . ' · ' . format_date($note['returned_on']),
        ];
    }

    /**
     * Bon de stock (entrée, sortie, transfert, inventaire, changement d'état) : articles mouvementés et zones de signature.
     *
     * @param list<array> $lines mouvements du bon  @param bool $costs afficher le montant de chaque ligne (bon d'entrée)
     */
    public static function voucher(array $v, array $lines, bool $costs): array
    {
        $type = (string) $v['type'];
        $word = t('voucher_type.' . $type);
        $rows = [];
        $total = 0.0;
        $value = 0.0;
        foreach ($lines as $i => $line) {
            $q = (float) $line['quantity'];
            $total += abs($q);
            $value += round(abs($q) * (float) $line['unit_cost'], 2);
            $sign = $type === 'adjust' ? ($q < 0 ? '− ' : '+ ') : '';
            $rows[] = ['no' => (string) ($i + 1), 'label' => $line['product_name'], 'sub' => $line['sku'],
                'visits' => $sign . format_qty(abs($q)) . ' ' . $line['unit'],
                'amount' => $costs ? format_money(abs($q) * (float) $line['unit_cost']) : format_qty($line['balance_after']) . ' ' . $line['unit']];
        }
        $reason = in_array($type, ['in', 'out', 'downgrade', 'restore'], true) ? t('movement_reason.' . $v['reason']) : null;
        $party = $type === 'transfer'
            ? [t('vouchers.route'), [$v['warehouse_name'] . ' → ' . $v['to_warehouse_name']]]
            : ($v['supplier_name'] ? [t('fields.supplier_id'), [$v['supplier_name']]] : [t('fields.warehouse_id'), [$v['warehouse_name']]]);

        return [
            'doc' => 'invoice', 'site' => '', 'word' => $word, 'number' => (string) $v['reference'], 'stamp' => t('movement_type.' . $type), 'state' => 'due',
            'customer' => ['title' => $party[0], 'lines' => $party[1]],
            'payments' => ['title' => '', 'rows' => []],
            'file' => strtolower((string) $v['reference']) . '.pdf',
            'title' => $word . ' ' . $v['reference'],
            'meta' => array_values(array_filter([
                [t('fields.moved_on'), format_date($v['moved_on']), true],
                $reason !== null ? [t('fields.reason'), $reason, false] : null,
                [t('fields.warehouse_id'), $v['warehouse_name'], false],
                [t('vouchers.goods_state'), t('stock_state.' . $v['state']), false],
                $v['document'] ? [t('fields.document'), $v['document'], false] : null,
            ])),
            'head' => ['#', t('fields.product_id'), t($type === 'adjust' ? 'vouchers.gap' : 'fields.quantity'), $costs ? t('vouchers.amount') : t('js.balance_after')],
            'lines' => $rows,
            'notes' => array_values(array_filter([$v['notes'], t('vouchers.sign_note')])),
            'totals' => $costs ? [[t('vouchers.items'), (string) count($rows)], [t('vouchers.value'), format_money($value)]] : [[t('vouchers.items'), (string) count($rows)]],
            'due' => [t('deliveries.total_qty'), format_qty($total)],
            'footer' => $v['reference'] . ' · ' . format_date($v['moved_on']),
        ] + self::signatures(match ($type) {
            'in' => [[t('sign.handed_by'), $v['supplier_name'] ?: null], [t('sign.received_by'), $v['warehouse_name']], [t('sign.approved_by'), null]],
            'out' => [[t('sign.handed_by'), $v['warehouse_name']], [t('sign.received_by'), null], [t('sign.approved_by'), null]],
            'transfer' => [[t('sign.sent_by'), $v['warehouse_name']], [t('sign.received_by'), $v['to_warehouse_name']], [t('sign.approved_by'), null]],
            'adjust' => [[t('sign.counted_by'), $v['warehouse_name']], [t('sign.approved_by'), null]],
            default => [[t('sign.noted_by'), $v['warehouse_name']], [t('sign.approved_by'), null]],
        });
    }

    /**
     * Bon de transfert entre sites (PDF) : il accompagne la marchandise ; le site d'arrivée y note les quantités reçues.
     *
     * @param list<array> $lines lignes du bon (envoyé, reçu)
     */
    public static function transfer(array $t, array $lines): array
    {
        $word = t('transfers.document');
        $rows = [];
        $total = 0.0;
        foreach ($lines as $i => $line) {
            $total += (float) $line['quantity'];
            $rows[] = ['no' => (string) ($i + 1), 'label' => $line['product_name'], 'sub' => $line['sku'],
                'visits' => format_qty($line['quantity']) . ' ' . $line['unit'],
                'amount' => $line['received_quantity'] !== null ? format_qty($line['received_quantity']) . ' ' . $line['unit'] : '……………'];
        }

        return [
            'doc' => 'invoice', 'site' => '', 'word' => $word, 'number' => (string) $t['reference'], 'stamp' => t('transfer_state.' . $t['status']), 'state' => 'due',
            'customer' => ['title' => t('vouchers.route'), 'lines' => [$t['from_site'] . ' · ' . $t['from_name'], '→ ' . $t['to_site'] . ' · ' . $t['to_name']]],
            'payments' => ['title' => '', 'rows' => []],
            'file' => strtolower((string) $t['reference']) . '.pdf',
            'title' => $word . ' ' . $t['reference'],
            'meta' => array_values(array_filter([
                [t('transfers.shipped_on'), format_date($t['shipped_on']), true],
                $t['received_on'] ? [t('transfers.received_on'), format_date($t['received_on']), false] : null,
                [t('vouchers.goods_state'), t('stock_state.' . $t['state']), false],
                $t['carrier'] ? [t('transfers.carrier'), $t['carrier'], false] : null,
            ])),
            'head' => ['#', t('fields.product_id'), t('transfers.sent'), t('transfers.received')],
            'lines' => $rows,
            'notes' => array_values(array_filter([$t['notes'], $t['receipt_notes'], t('transfers.sign_note')])),
            'totals' => [[t('vouchers.items'), (string) count($rows)]],
            'due' => [t('deliveries.total_qty'), format_qty($total)],
            'footer' => $t['reference'] . ' · ' . format_date($t['shipped_on']),
        ] + self::signatures([
            [t('sign.sent_by'), $t['from_site'] . ' · ' . $t['from_name']], [t('transfers.carrier'), $t['carrier'] ?: null], [t('sign.received_by'), $t['to_site'] . ' · ' . $t['to_name']],
        ]);
    }

    /** Bon de commande fournisseur : articles, quantités, coûts (si $amounts), total ; reçu à date. */
    public static function purchaseOrder(array $o, array $lines, bool $amounts): array
    {
        $word = t('purchases.document');
        $rows = [];
        foreach ($lines as $i => $line) {
            $rows[] = ['no' => (string) ($i + 1), 'label' => $line['product_name'],
                'sub' => $line['sku'] . ($amounts ? ' · ' . format_money((float) $line['unit_cost']) . ' / ' . $line['unit'] : ''),
                'visits' => format_qty($line['quantity']) . ' ' . $line['unit'],
                'amount' => $amounts ? format_money((float) $line['amount']) : format_qty($line['received_quantity']) . ' ' . $line['unit']];
        }

        return [
            'doc' => 'invoice', 'site' => '', 'word' => $word, 'number' => (string) $o['reference'], 'stamp' => t('purchase_state.' . $o['status']), 'state' => 'due',
            'customer' => ['title' => t('purchases.supplier'), 'lines' => array_values(array_filter([$o['supplier_name'], $o['supplier_phone']]))],
            'payments' => ['title' => '', 'rows' => []],
            'file' => strtolower((string) $o['reference']) . '.pdf',
            'title' => $word . ' ' . $o['reference'],
            'meta' => array_values(array_filter([
                [t('purchases.ordered_on'), format_date($o['ordered_on']), true],
                $o['expected_on'] ? [t('purchases.expected_on'), format_date($o['expected_on']), false] : null,
                [t('purchases.deliver_to'), $o['site_name'] . ' · ' . $o['warehouse_name'], false],
                $o['supplier_ref'] ? [t('purchases.supplier_ref'), $o['supplier_ref'], false] : null,
            ])),
            'head' => ['#', t('fields.product_id'), t('fields.quantity'), $amounts ? t('vouchers.amount') : t('purchases.received')],
            'lines' => $rows,
            'notes' => array_values(array_filter([$o['notes']])),
            'totals' => [[t('vouchers.items'), (string) count($rows)]],
            'due' => $amounts ? [t('purchases.total'), format_money((float) $o['total'])] : [t('vouchers.items'), (string) count($rows)],
            'footer' => $o['reference'] . ' · ' . format_date($o['ordered_on']),
        ] + self::signatures([[t('sign.issued_by'), null], [t('purchases.supplier'), $o['supplier_name']]]);
    }

    /**
     * Cadres de signature d'un document : chaque signataire a son cadre (nom, date, signature et cachet).
     *
     * @param list<array{0: string, 1: ?string}> $signers [rôle, précision (entreprise, dépôt, client…)]
     */
    public static function signatures(array $signers): array
    {
        return [
            'signatures' => array_map(static fn (array $s): array => [$s[0], $s[1] ?? ''], $signers),
            'sign' => ['name' => t('sign.name'), 'date' => t('sign.date'), 'mark' => t('sign.mark')],
        ];
    }

    private static function base(array $r, string $word, string $number, string $stamp, string $state, string $customerTitle): array
    {
        return [
            'doc' => 'invoice', 'site' => '', 'word' => $word, 'number' => $number, 'stamp' => $stamp, 'state' => $state,
            'customer' => ['title' => $customerTitle, 'lines' => array_values(array_filter([$r['customer_name'], $r['customer_contact'], $r['customer_phone'], $r['customer_address']]))],
            'payments' => ['title' => '', 'rows' => []],
            'file' => strtolower($number) . '.pdf',
            'title' => $word . ' ' . $number,
        ];
    }
}
