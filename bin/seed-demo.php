<?php

declare(strict_types=1);

/**
 * Jeu de démonstration : php bin/seed-demo.php [date de début AAAA-MM-JJ]
 *
 * Simule l'activité d'un dépôt jour après jour, du 1er janvier de l'année (ou de la date donnée) à aujourd'hui :
 * stock de départ, ventes, achats aux fournisseurs, transferts vers le magasin, déclassements, sorties du mauvais
 * état, inventaires mensuels, réservations de clients (payées, livrées, annulées, encore en cours).
 * Tout passe par les services métier (mêmes contrôles et même journal qu'à l'écran) ; les lignes sont ensuite datées
 * du jour simulé. Le tirage est fixe : deux exécutions donnent les mêmes données.
 * Refuse de s'exécuter si la base contient déjà des articles : il ne se mélange jamais à des données réelles.
 */

use App\Core\App;
use App\Core\Database;
use App\Core\Request;
use App\Core\Session;
use App\Core\ValidationException;
use App\Services\ProductService;
use App\Services\ReferenceService;
use App\Services\ReservationService;
use App\Services\StockService;

$config = require dirname(__DIR__) . '/app/bootstrap.php';
$db = new Database($config['db']);
if ((int) $db->fetchValue('SELECT COUNT(*) FROM products') > 0) {
    fwrite(STDERR, "La base contient déjà des articles : jeu de démonstration non créé.\n");
    exit(1);
}
$start = DateTimeImmutable::createFromFormat('!Y-m-d', $argv[1] ?? date('Y-01-01'));
$today = new DateTimeImmutable('today');
if ($start === false || $start > $today) {
    fwrite(STDERR, "Date de début invalide (AAAA-MM-JJ, au plus tard aujourd'hui).\n");
    exit(1);
}

// Les opérations sont enregistrées au nom du premier compte de direction, s'il existe.
$admin = $db->fetchValue("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1");
$session = Session::memory($admin ? ['auth_user_id' => (int) $admin] : []);
$c = App::create($config, $session, $db, new Request('CLI', '/'))->container();
$reference = $c->get(ReferenceService::class);
$products = $c->get(ProductService::class);
$stock = $c->get(StockService::class);
$reservations = $c->get(ReservationService::class);

mt_srand(2026);
$rand = static fn (int $min, int $max): int => mt_rand($min, $max);
$chance = static fn (float $p): bool => mt_rand(1, 10000) <= $p * 10000;
$pick = static fn (array $list): mixed => $list[mt_rand(0, count($list) - 1)];

// ------------------------------------------------------------------ Référentiels
$categories = [];
foreach (['Entretien', 'Boissons', 'Épicerie', 'Quincaillerie', 'Papeterie'] as $name) {
    $categories[$name] = $reference->saveCategory(null, ['name' => $name, 'is_active' => '1']);
}
$main = (int) $db->fetchValue('SELECT id FROM warehouses ORDER BY id LIMIT 1');
$shop = $reference->saveWarehouse(null, ['code' => 'MG', 'name' => 'Magasin', 'city' => 'Kolwezi', 'is_active' => '1']);

$suppliers = [];
foreach ([
    'Entretien' => ['Kat Distribution', 'Mme Ilunga', '0970 000 101'],
    'Boissons' => ['Brasseries du Sud', 'M. Mwamba', '0970 000 103'],
    'Épicerie' => ['Lualaba Négoce', 'M. Kasongo', '0970 000 102'],
    'Quincaillerie' => ['Matériaux Kolwezi', 'M. Tshibangu', '0970 000 104'],
    'Papeterie' => ['Bureau Plus', 'Mme Ngoy', '0970 000 105'],
] as $category => [$name, $contact, $phone]) {
    $suppliers[$category] = $reference->saveSupplier(null, ['name' => $name, 'contact' => $contact, 'phone' => $phone, 'is_active' => '1']);
}

$customers = [];
foreach ([
    ['Hôtel Lualaba', 'Mme Banza', '0970 000 201'], ['Restaurant Chez Maman Odia', 'Mme Odia', '0970 000 202'],
    ['École Les Bâtisseurs', 'M. Kabamba', '0970 000 203'], ['Chantier Mutombo & Fils', 'M. Mutombo', '0970 000 204'],
    ['Alimentation du Centre', 'M. Kalenga', '0970 000 205'], ['Clinique Sainte-Anne', 'Sœur Thérèse', '0970 000 206'],
    ['Boutique Mama Régine', 'Mme Régine', '0970 000 207'], ['Entreprise Kazadi Construction', 'M. Kazadi', '0970 000 208'],
    ['Paroisse Saint-Joseph', 'Abbé Paul', '0970 000 209'], ['Cantine Minière du Lac', 'M. Lumbala', '0970 000 210'],
    ['M. Jean Kabongo', null, '0970 000 211'], ['Mme Sarah Mbuyi', null, '0970 000 212'],
] as [$name, $contact, $phone]) {
    $customers[] = $reference->saveCustomer(null, ['name' => $name, 'contact' => $contact, 'phone' => $phone, 'is_active' => '1']);
}

// [désignation, catégorie, unité, coût, prix, seuil d'alerte, vente moyenne d'un jour de vente, pas de quantité]
$catalogue = [
    ['Savon liquide 1 L', 'Entretien', 'bidon', 2.5, 4, 30, 8, 1],
    ['Eau de Javel 5 L', 'Entretien', 'bidon', 3.2, 5.5, 15, 4, 1],
    ['Éponge double face', 'Entretien', 'pièce', 0.4, 1, 60, 18, 1],
    ['Détergent en poudre 5 kg', 'Entretien', 'sac', 6.8, 9.5, 12, 3, 1],
    ['Balai brosse', 'Entretien', 'pièce', 2.1, 3.5, 10, 2, 1],
    ['Eau minérale 1,5 L', 'Boissons', 'carton', 4.8, 7, 40, 12, 1],
    ['Jus d\'orange 1 L', 'Boissons', 'carton', 9, 13.5, 15, 4, 1],
    ['Soda cola 33 cl', 'Boissons', 'casier', 7.5, 10.5, 25, 7, 1],
    ['Bière locale 65 cl', 'Boissons', 'casier', 11, 15, 30, 9, 1],
    ['Riz parfumé 25 kg', 'Épicerie', 'sac', 21, 28, 15, 4, 1],
    ['Huile végétale 5 L', 'Épicerie', 'bidon', 8.5, 12, 15, 4, 1],
    ['Sucre 50 kg', 'Épicerie', 'sac', 38, 46, 8, 2, 1],
    ['Farine de maïs 25 kg', 'Épicerie', 'sac', 14, 18.5, 20, 6, 1],
    ['Lait en poudre 2,5 kg', 'Épicerie', 'boîte', 12.5, 16, 12, 3, 1],
    ['Sel fin 1 kg', 'Épicerie', 'sachet', 0.35, 0.7, 50, 14, 1],
    ['Tomate concentrée 400 g', 'Épicerie', 'boîte', 0.9, 1.5, 40, 11, 1],
    ['Ciment 50 kg', 'Quincaillerie', 'sac', 11, 14.5, 60, 20, 1],
    ['Clous 70 mm', 'Quincaillerie', 'kg', 1.9, 3, 25, 6, 0.5],
    ['Tôle ondulée 3 m', 'Quincaillerie', 'pièce', 9.5, 13, 30, 8, 1],
    ['Peinture blanche 20 L', 'Quincaillerie', 'seau', 32, 42, 6, 1, 1],
    ['Fer à béton 12 mm', 'Quincaillerie', 'barre', 7.2, 9.8, 40, 10, 1],
    ['Rame de papier A4', 'Papeterie', 'rame', 4.2, 6, 20, 5, 1],
    ['Cahier 200 pages', 'Papeterie', 'pièce', 0.8, 1.4, 60, 15, 1],
    ['Stylo bille bleu', 'Papeterie', 'boîte', 3, 4.5, 10, 2, 1],
];
$items = [];
foreach ($catalogue as [$name, $category, $unit, $cost, $price, $threshold, $demand, $step]) {
    $id = $products->create(['name' => $name, 'category_id' => $categories[$category], 'unit' => $unit, 'cost' => $cost, 'price' => $price, 'alert_threshold' => $threshold, 'is_active' => '1']);
    $items[$id] = ['name' => $name, 'supplier' => $suppliers[$category], 'cost' => $cost, 'price' => $price, 'threshold' => $threshold, 'demand' => $demand, 'step' => $step, 'order' => null];
}
$ids = array_keys($items);

// ------------------------------------------------------------------ Outils de la simulation
$level = static function (int $product, int $warehouse) use ($db): array {
    $row = $db->fetchOne('SELECT quantity, reserved_quantity, bad_quantity FROM stock_levels WHERE product_id = :p AND warehouse_id = :w', ['p' => $product, 'w' => $warehouse]) ?? [];

    return ['good' => (float) ($row['quantity'] ?? 0), 'reserved' => (float) ($row['reserved_quantity'] ?? 0), 'bad' => (float) ($row['bad_quantity'] ?? 0)];
};
$free = static function (int $product, int $warehouse) use ($level): float {
    $l = $level($product, $warehouse);

    return $l['good'] - $l['reserved'];
};
$stats = ['mouvements' => 0, 'réservations' => 0, 'refus' => 0];
$refusals = [];
$move = static function (array $input) use ($stock, &$stats, &$refusals): bool {
    try {
        $stock->record($input);
        $stats['mouvements']++;

        return true;
    } catch (ValidationException $e) {
        $stats['refus']++;
        $refusals[] = $input['type'] . ' ' . $input['moved_on'] . ' : ' . implode(' ', array_map('strval', $e->errors));

        return false;
    }
};
// Quantité autour de $base, arrondie au pas de l'article (0,5 kg pour le vrac, 1 sinon).
$quantity = static function (array $item, float $low, float $high) use ($rand): float {
    $q = $item['demand'] * $rand((int) ($low * 100), (int) ($high * 100)) / 100;

    return max($item['step'], round($q / $item['step']) * $item['step']);
};
$counters = ['BL' => 1000, 'FAC' => 100];
$document = static function (string $prefix) use (&$counters): string {
    return $prefix . '-' . sprintf('%04d', ++$counters[$prefix]);
};
$maxId = static fn (string $table): int => (int) $db->fetchValue("SELECT COALESCE(MAX(id), 0) FROM $table");
$dated = ['stock_movements', 'reservations', 'activity_log', 'products', 'customers', 'suppliers', 'categories'];

/** @var list<array{id: int, pay: ?string, deliver: ?string, cancel: ?string}> $open Réservations en cours et leurs échéances. */
$open = [];

// ------------------------------------------------------------------ Jour après jour
$marks = array_fill_keys($dated, 0);
for ($date = $start; $date <= $today; $date = $date->modify('+1 day')) {
    $day = $date->format('Y-m-d');
    $weekday = (int) $date->format('N');
    $first = $date == $start;
    if ($weekday === 7 && !$first) {
        continue; // fermé le dimanche
    }

    if ($first) {
        // Stock de départ : six à dix semaines de vente au dépôt principal, deux semaines au magasin.
        foreach ($items as $id => $item) {
            $move(['type' => 'in', 'reason' => 'initial', 'product_id' => $id, 'warehouse_id' => $main, 'quantity' => $quantity($item, 18, 30), 'unit_cost' => $item['cost'], 'moved_on' => $day]);
            $move(['type' => 'in', 'reason' => 'initial', 'product_id' => $id, 'warehouse_id' => $shop, 'quantity' => $quantity($item, 5, 8), 'unit_cost' => $item['cost'], 'moved_on' => $day]);
        }
    } else {
        // Réceptions des commandes arrivées à échéance.
        foreach ($items as $id => &$item) {
            if ($item['order'] !== null && $item['order'] <= $day) {
                $item['cost'] = round($item['cost'] * (1 + $rand(-20, 45) / 1000), 2); // prix d'achat qui bouge un peu, plutôt à la hausse
                $move(['type' => 'in', 'reason' => 'purchase', 'product_id' => $id, 'warehouse_id' => $main, 'quantity' => $quantity($item, 9, 15), 'unit_cost' => $item['cost'],
                    'supplier_id' => $item['supplier'], 'document' => $document('BL'), 'moved_on' => $day]);
                $item['order'] = null;
            }
        }
        unset($item);

        // Échéances des réservations : paiement, livraison ou annulation.
        foreach ($open as $k => &$r) {
            try {
                if ($r['pay'] !== null && $r['pay'] <= $day) {
                    $reservations->pay($r['id'], ['paid_on' => $day]);
                    $r['pay'] = null;
                }
                if ($r['cancel'] !== null && $r['cancel'] <= $day) {
                    $reservations->cancel($r['id'], ['cancel_reason' => $pick(['Le client renonce', 'Commande passée ailleurs', 'Budget non accordé', 'Erreur de saisie'])]);
                    unset($open[$k]);
                } elseif ($r['deliver'] !== null && $r['deliver'] <= $day) {
                    $reservations->deliver($r['id'], ['delivered_on' => $day]);
                    $stats['mouvements']++;
                    $r['deliver'] = null;
                    if ($r['pay'] === null) {
                        unset($open[$k]);
                    }
                }
            } catch (ValidationException $e) {
                $stats['refus']++;
                $refusals[] = "réservation {$r['id']} $day : " . implode(' ', array_map('strval', $e->errors));
                unset($open[$k]);
            }
        }
        unset($r);

        // Réassort du magasin, le lundi et le jeudi.
        if ($weekday === 1 || $weekday === 4) {
            foreach ($items as $id => $item) {
                $q = $quantity($item, 5, 7);
                if ($free($id, $shop) < $item['demand'] * 3 && $free($id, $main) >= $q) {
                    $move(['type' => 'transfer', 'product_id' => $id, 'warehouse_id' => $main, 'to_warehouse_id' => $shop, 'quantity' => $q, 'moved_on' => $day]);
                }
            }
        }

        // Ventes et consommations du jour (le samedi est plus calme).
        foreach ($items as $id => $item) {
            if (!$chance($weekday === 6 ? 0.25 : 0.42)) {
                continue;
            }
            $q = $quantity($item, 0.4, 1.8);
            $from = $free($id, $shop) >= $q ? $shop : ($free($id, $main) >= $q ? $main : null);
            if ($from === null) {
                continue; // rupture : vente manquée
            }
            $sale = $chance(0.92);
            $move(['type' => 'out', 'reason' => 'consumption', 'product_id' => $id, 'warehouse_id' => $from, 'quantity' => $q,
                'document' => $sale && $chance(0.6) ? $document('FAC') : null, 'moved_on' => $day]);
        }

        // Retour d'un client, de temps en temps.
        if ($chance(0.05)) {
            $id = $pick($ids);
            $move(['type' => 'in', 'reason' => 'return', 'product_id' => $id, 'warehouse_id' => $shop, 'quantity' => $quantity($items[$id], 0.2, 0.5), 'notes' => 'Retour d\'un client', 'moved_on' => $day]);
        }

        // Marchandise abîmée, périmée ou défectueuse : elle passe en mauvais état.
        if ($chance(0.2)) {
            $id = $pick($ids);
            $warehouse = $pick([$main, $main, $shop]);
            $q = $quantity($items[$id], 0.15, 0.6);
            if ($free($id, $warehouse) >= $q) {
                $reason = $pick(['damaged', 'damaged', 'expired', 'defect']);
                $move(['type' => 'downgrade', 'reason' => $reason, 'product_id' => $id, 'warehouse_id' => $warehouse, 'quantity' => $q, 'moved_on' => $day,
                    'notes' => ['damaged' => 'Abîmé à la manutention', 'expired' => 'Date dépassée', 'defect' => 'Défaut constaté à l\'ouverture'][$reason]]);
            }
        }

        // Deux fois par mois, on traite le mauvais état : destruction, retour au fournisseur, ou remise en état d'une partie.
        if (in_array((int) $date->format('j'), [15, 16, 28, 29], true) && $weekday !== 6) {
            foreach ($db->fetchAll('SELECT product_id, warehouse_id, bad_quantity FROM stock_levels WHERE bad_quantity > 0') as $row) {
                $id = (int) $row['product_id'];
                $bad = (float) $row['bad_quantity'];
                $base = ['product_id' => $id, 'warehouse_id' => (int) $row['warehouse_id'], 'moved_on' => $day];
                if ($chance(0.15)) {
                    $q = max($items[$id]['step'], floor($bad / 2 / $items[$id]['step']) * $items[$id]['step']);
                    $move($base + ['type' => 'restore', 'reason' => $pick(['repaired', 'sorting_error']), 'quantity' => $q]);
                } elseif ($chance(0.6)) {
                    $reason = $pick(['destruction', 'destruction', 'supplier_return', 'loss']);
                    $move($base + ['type' => 'out', 'state' => 'bad', 'reason' => $reason, 'quantity' => $bad] + ($reason === 'supplier_return' ? ['supplier_id' => $items[$id]['supplier']] : []));
                }
            }
        }

        // Inventaire du premier samedi du mois : quelques articles comptés au dépôt principal, avec de petits écarts.
        if ($weekday === 6 && (int) $date->format('j') <= 7) {
            for ($i = 0; $i < 5; $i++) {
                $id = $pick($ids);
                $l = $level($id, $main);
                $counted = max($l['reserved'], $l['good'] + $rand(-3, 1) * $items[$id]['step']);
                if ($counted !== $l['good']) {
                    $move(['type' => 'adjust', 'product_id' => $id, 'warehouse_id' => $main, 'counted' => $counted, 'moved_on' => $day, 'notes' => 'Inventaire mensuel']);
                }
            }
        }

        // Réservations de clients.
        // Les trois dernières semaines sont plus chargées et livrées plus tard : il reste des réservations en cours à la fin.
        $recent = $date >= $today->modify('-21 days');
        for ($i = 0; $i < 2; $i++) {
            if (!$chance($recent ? 0.45 : 0.2)) {
                continue;
            }
            $id = $pick($ids);
            $q = $quantity($items[$id], 1.5, 5);
            $warehouse = $free($id, $main) >= $q ? $main : ($free($id, $shop) >= $q ? $shop : null);
            if ($warehouse === null) {
                continue;
            }
            $paid = $chance(0.35);
            try {
                $reservation = $reservations->create(['customer_id' => $pick($customers), 'product_id' => $id, 'warehouse_id' => $warehouse, 'quantity' => $q,
                    'unit_price' => $items[$id]['price'], 'reserved_on' => $day, 'paid' => $paid ? '1' : '0']);
            } catch (ValidationException $e) {
                $stats['refus']++;
                $refusals[] = "réservation $day : " . implode(' ', array_map('strval', $e->errors));
                continue;
            }
            $stats['réservations']++;
            $after = static fn (int $min, int $max): string => $date->modify('+' . $rand($min, $max) . ' days')->format('Y-m-d');
            $cancel = !$paid && $chance(0.12);
            $open[] = ['id' => $reservation, 'pay' => !$paid && !$cancel && $chance(0.8) ? $after(1, 9) : null, 'deliver' => $cancel ? null : ($recent ? $after(10, 30) : $after(3, 14)), 'cancel' => $cancel ? $after(2, 8) : null];
        }

        // Commandes aux fournisseurs : dès que le stock vendable passe sous le seuil, livraison quelques jours plus tard.
        foreach ($items as $id => &$item) {
            if ($item['order'] === null && $free($id, $main) + $free($id, $shop) <= $item['threshold'] * 0.9) {
                $item['order'] = $date->modify('+' . ($chance(0.3) ? $rand(8, 15) : $rand(2, 6)) . ' days')->format('Y-m-d');
            }
        }
        unset($item);
    }

    // Les lignes créées pendant ce jour simulé sont datées de ce jour (heures de bureau), sauf pour aujourd'hui.
    foreach ($dated as $table) {
        $from = $marks[$table];
        $marks[$table] = $maxId($table);
        if ($date < $today && $marks[$table] > $from) {
            $span = max(1, $marks[$table] - $from);
            $db->execute(
                "UPDATE $table SET created_at = ADDTIME(:day, SEC_TO_TIME(28800 + FLOOR((id - :from) * 32400 / :span))) WHERE id > :from2",
                ['day' => $day . ' 00:00:00', 'from' => $from, 'span' => $span + 1, 'from2' => $from]
            );
        }
    }
}

printf(
    "%d articles, %d clients, %d fournisseurs ; %d mouvements et %d réservations du %s au %s (%d opérations refusées par les contrôles).\n",
    count($items), count($customers), count($suppliers), $stats['mouvements'], $stats['réservations'], $start->format('d/m/Y'), $today->format('d/m/Y'), $stats['refus']
);
foreach (array_slice($refusals, 0, 8) as $line) {
    echo '  refus : ' . $line . "\n";
}
