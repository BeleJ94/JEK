<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Currency;
use App\Domain\Movement;
use App\Repositories\ProductRepository;
use App\Repositories\ReferenceRepository;
use App\Security\Auth;

final class ProductService
{
    public function __construct(
        private readonly Database $db,
        private readonly ProductRepository $products,
        private readonly ReferenceRepository $reference,
        private readonly StockService $stock,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
        private readonly RateService $rates,
    ) {
    }

    /**
     * Crée un article. « initial_quantity » et « initial_warehouse_id » enregistrent en même temps son stock de départ
     * (mouvement d'entrée, motif « stock initial »).
     */
    public function create(array $input): int
    {
        $data = $this->prepare($input, null);
        $initial = Validator::validate($input, ['initial_quantity' => 'numeric|min:0|max:99999999', 'initial_warehouse_id' => 'int|min:1']);
        if ((float) ($initial['initial_quantity'] ?? 0) > 0 && $initial['initial_warehouse_id'] === null) {
            throw Validator::fail('initial_warehouse_id', 'required');
        }

        return $this->db->transaction(function () use ($data, $initial): int {
            $id = $this->products->create($data);
            $this->logger->log('create', 'product', $id, null, $data, $data['sku'] . ' — ' . $data['name']);
            if ((float) ($initial['initial_quantity'] ?? 0) > 0) {
                $this->stock->record([
                    'type' => Movement::IN, 'reason' => 'initial', 'product_id' => $id, 'warehouse_id' => $initial['initial_warehouse_id'],
                    'quantity' => $initial['initial_quantity'], 'unit_cost' => $data['cost'], 'moved_on' => date('Y-m-d'),
                ]);
            }

            return $id;
        });
    }

    public function update(int $id, array $input): void
    {
        $data = $this->prepare($input, $id);
        $this->db->transaction(function () use ($id, $data): void {
            $before = $this->products->find($id) ?? throw HttpException::notFound();
            $this->products->update($id, $data);
            $this->logger->log('update', 'product', $id, $before, $data, $data['sku'] . ' — ' . $data['name']);
        });
    }

    /** Active ou retire un article du catalogue : un article désactivé garde son stock et son historique. */
    public function setActive(int $id, bool $active): void
    {
        $this->db->transaction(function () use ($id, $active): void {
            $product = $this->products->find($id) ?? throw HttpException::notFound();
            $this->products->setActive($id, $active);
            $this->logger->log('update', 'product', $id, ['is_active' => $product['is_active']], ['is_active' => $active ? 1 : 0], $product['sku'] . ' — ' . $product['name']);
        });
    }

    /** Supprime un article créé par erreur : possible seulement tant qu'il n'a aucun mouvement. */
    public function delete(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $product = $this->products->find($id) ?? throw HttpException::notFound();
            if ($this->products->hasMovements($id)) {
                throw ValidationException::withMessage('name', t('products.error_has_movements'));
            }
            $this->products->delete($id);
            $this->logger->log('delete', 'product', $id, ['sku' => $product['sku'], 'name' => $product['name']], null, $product['sku'] . ' — ' . $product['name']);
        });
    }

    /**
     * Champs d'un article. Le prix de vente se fixe dans price_currency (sans précision : la monnaie déjà fixée, sinon le dollar) ;
     * le coût d'achat se saisit dans cost_currency et est aussitôt converti en dollars au taux du jour.
     */
    private function prepare(array $input, ?int $id): array
    {
        $data = Validator::validate($input, [
            'sku' => 'string|max:40',
            'name' => 'required|string|max:150',
            'category_id' => 'int|min:1',
            'unit' => 'required|string|max:20',
            'barcode' => 'string|max:60',
            'cost' => 'numeric|min:0|max:99999999',
            'cost_currency' => 'string|in:' . implode(',', Currency::codes()),
            'price' => 'numeric|min:0|max:99999999',
            'price_currency' => 'string|in:' . implode(',', Currency::codes()),
            'tax_enabled' => 'bool',
            'tax_rate' => 'numeric|min:0|max:100',
            'alert_threshold' => 'numeric|min:0|max:99999999',
            'notes' => 'string|max:500',
            'is_active' => 'bool',
        ]);
        if ($data['category_id'] !== null && $this->reference->category($data['category_id']) === null) {
            throw Validator::fail('category_id', 'in');
        }
        $data['sku'] = $data['sku'] !== null ? mb_strtoupper($data['sku']) : $this->products->nextSku();
        if ($this->products->exists('sku', $data['sku'], $id)) {
            throw Validator::fail('sku', 'unique');
        }
        if ($data['barcode'] !== null && $this->products->exists('barcode', $data['barcode'], $id)) {
            throw Validator::fail('barcode', 'unique');
        }
        $data['alert_threshold'] ??= 0;
        // TVA activée : il faut un taux. Désactivée : le taux saisi est gardé pour le jour où on la réactive.
        if (!empty($data['tax_enabled']) && ($data['tax_rate'] === null || (float) $data['tax_rate'] <= 0)) {
            throw Validator::fail('tax_rate', 'required');
        }
        $data['tax_rate'] = round((float) ($data['tax_rate'] ?? ($id !== null ? $this->products->find($id)['tax_rate'] ?? 0 : 0)), 2);
        // Le coût d'achat n'est modifiable que par ceux qui le voient ; sinon la valeur enregistrée est conservée.
        $user = $this->auth->user();
        $costCurrency = $data['cost_currency'] ?? Currency::REFERENCE;
        unset($data['cost_currency']);
        if ($user !== null && !$user->can('costs.view')) {
            $costCurrency = Currency::REFERENCE;
            $data['cost'] = $id !== null ? (float) ($this->products->find($id)['cost'] ?? 0) : 0;
        }
        $costRate = $this->rates->rate($costCurrency, date('Y-m-d'), 'cost');
        $data['cost'] = Currency::unitUsd($costCurrency, (float) ($data['cost'] ?? 0), $costRate);

        $currency = $data['price_currency'] ?? ($id !== null ? (string) ($this->products->find($id)['price_currency'] ?? Currency::REFERENCE) : Currency::REFERENCE);
        $data['price_amount'] = null;
        $data['price_currency'] = Currency::REFERENCE;
        if ($data['price'] !== null && $currency !== Currency::REFERENCE) {
            $data['price_currency'] = $currency;
            $data['price_amount'] = Currency::round($currency, (float) $data['price']);
            $data['price'] = Currency::unitUsd($currency, $data['price_amount'], $this->rates->rate($currency, date('Y-m-d'), 'price'));
        } elseif ($data['price'] !== null) {
            $data['price'] = round((float) $data['price'], 2);
        }

        return $data;
    }
}
