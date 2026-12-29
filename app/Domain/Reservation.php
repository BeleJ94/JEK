<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Réservation : des quantités d'articles en bon état retenues pour un client (une ligne par article, remise par ligne,
 * taxe sur l'ensemble). Elle se livre en une ou plusieurs fois, s'encaisse en un ou plusieurs versements et se facture une fois.
 * Statut (cycle de vie) : open → delivered | cancelled. Le paiement est indépendant : paid_on renseigné ou non.
 */
final class Reservation
{
    public const OPEN = 'open';
    public const DELIVERED = 'delivered';
    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::OPEN, self::DELIVERED, self::CANCELLED];
    public const PAYMENTS = ['paid', 'unpaid'];

    /** Modes de paiement d'un versement (payment_method.*). */
    public const PAYMENT_METHODS = ['cash', 'mobile', 'bank', 'cheque', 'other'];

    /** États affichés (reservation_state.*) : statut et paiement réunis. */
    public const STATES = ['unpaid', 'paid', 'delivered', 'delivered_unpaid', 'cancelled'];

    /**
     * Avoir d'une quantité reprise : différence du TTC de la ligne avant et après le retour (aucun écart d'arrondi avec le total).
     * $line : billed (quantité facturée), unit_price, discount, tax_rate.
     */
    public static function creditAmount(array $line, float $quantity): float
    {
        $ttc = static fn (float $q): float => round(round($q * (float) $line['unit_price'] * (1 - (float) $line['discount'] / 100), 2) * (1 + (float) $line['tax_rate'] / 100), 2);

        return round($ttc((float) $line['billed']) - $ttc((float) $line['billed'] - $quantity), 2);
    }

    /** Livrable : entièrement payée, ou livraison à crédit autorisée par le Financier ou la Direction. $r : en-tête de la réservation. */
    public static function deliverable(array $r): bool
    {
        return $r['paid_on'] !== null || $r['credit_at'] !== null || round((float) $r['total'] - (float) $r['paid_amount'], 2) <= 0;
    }

    public static function state(string $status, ?string $paidOn): string
    {
        return match ($status) {
            self::CANCELLED => 'cancelled',
            self::DELIVERED => $paidOn !== null ? 'delivered' : 'delivered_unpaid',
            default => $paidOn !== null ? 'paid' : 'unpaid',
        };
    }
}
