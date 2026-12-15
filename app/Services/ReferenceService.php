<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Repositories\CustomerRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\SupplierRepository;

/** Référentiel : catégories d'articles, dépôts, fournisseurs et clients. */
final class ReferenceService
{
    public function __construct(
        private readonly Database $db,
        private readonly ReferenceRepository $reference,
        private readonly SupplierRepository $suppliers,
        private readonly ActivityLogger $logger,
        private readonly CustomerRepository $customers,
    ) {
    }

    public function saveCategory(?int $id, array $input): int
    {
        $data = Validator::validate($input, ['name' => 'required|string|max:80', 'is_active' => 'bool']);
        if ($this->reference->categoryNameExists($data['name'], $id)) {
            throw Validator::fail('name', 'unique');
        }
        $data['is_active'] = $data['is_active'] ? 1 : 0;

        return $this->db->transaction(function () use ($id, $data): int {
            if ($id === null) {
                $id = $this->reference->createCategory($data);
                $this->logger->log('create', 'category', $id, null, $data, $data['name']);

                return $id;
            }
            $before = $this->reference->category($id) ?? throw HttpException::notFound();
            $this->reference->updateCategory($id, $data);
            $this->logger->log('update', 'category', $id, $before, $data, $data['name']);

            return $id;
        });
    }

    /** Site : code et nom uniques ; un site qui a encore un dépôt actif ne peut pas être désactivé. */
    public function saveSite(?int $id, array $input): int
    {
        $data = Validator::validate($input, [
            'code' => 'required|string|max:10', 'name' => 'required|string|max:80', 'city' => 'string|max:80',
            'address' => 'string|max:255', 'is_active' => 'bool',
        ]);
        $data['code'] = mb_strtoupper($data['code']);
        // Le code peut entrer dans les numéros de documents (FAC-LSH-2026-0001) : lettres et chiffres seulement.
        if (preg_match('/^[A-Z0-9]{1,10}$/', $data['code']) !== 1) {
            throw ValidationException::withMessage('code', t('settings.error_site_code'));
        }
        foreach (['code', 'name'] as $column) {
            if ($this->reference->siteExists($column, $data[$column], $id)) {
                throw Validator::fail($column, 'unique');
            }
        }
        $data['is_active'] = $data['is_active'] ? 1 : 0;
        if ($id !== null && $data['is_active'] === 0 && $this->reference->siteHasActiveWarehouse($id)) {
            throw ValidationException::withMessage('is_active', t('settings.error_site_warehouses'));
        }

        return $this->db->transaction(function () use ($id, $data): int {
            if ($id === null) {
                $id = $this->reference->createSite($data);
                $this->logger->log('create', 'site', $id, null, $data, $data['name']);

                return $id;
            }
            $before = $this->reference->site($id) ?? throw HttpException::notFound();
            $this->reference->updateSite($id, $data);
            $this->logger->log('update', 'site', $id, $before, $data, $data['name']);

            return $id;
        });
    }

    public function saveWarehouse(?int $id, array $input): int
    {
        $data = Validator::validate($input, [
            'site_id' => 'required|int|min:1', 'code' => 'required|string|max:10', 'name' => 'required|string|max:80',
            'city' => 'string|max:80', 'is_active' => 'bool',
        ]);
        $site = $this->reference->site($data['site_id']);
        $current = $id !== null ? $this->reference->warehouse($id) : null;
        // Un dépôt peut rester sur un site désactivé, mais un nouveau rattachement vise un site actif.
        if ($site === null || ((int) $site['is_active'] !== 1 && (int) ($current['site_id'] ?? 0) !== $data['site_id'])) {
            throw Validator::fail('site_id', 'in');
        }
        $data['code'] = mb_strtoupper($data['code']);
        foreach (['code', 'name'] as $column) {
            if ($this->reference->warehouseExists($column, $data[$column], $id)) {
                throw Validator::fail($column, 'unique');
            }
        }
        $data['is_active'] = $data['is_active'] ? 1 : 0;
        if ($id !== null && $data['is_active'] === 0 && $this->reference->warehouseHasStock($id)) {
            throw ValidationException::withMessage('is_active', t('settings.error_warehouse_stock'));
        }

        return $this->db->transaction(function () use ($id, $data): int {
            if ($id === null) {
                $id = $this->reference->createWarehouse($data);
                $this->logger->log('create', 'warehouse', $id, null, $data, $data['name']);

                return $id;
            }
            $before = $this->reference->warehouse($id) ?? throw HttpException::notFound();
            $this->reference->updateWarehouse($id, $data);
            $this->logger->log('update', 'warehouse', $id, $before, $data, $data['name']);

            return $id;
        });
    }

    public function saveCustomer(?int $id, array $input): int
    {
        $data = Validator::validate($input, [
            'name' => 'required|string|max:120', 'contact' => 'string|max:120', 'phone' => 'string|max:30', 'email' => 'email|max:190',
            'address' => 'string|max:255', 'notes' => 'string|max:500', 'is_active' => 'bool',
        ]);
        if ($this->customers->nameExists($data['name'], $id)) {
            throw Validator::fail('name', 'unique');
        }

        return $this->db->transaction(function () use ($id, $data): int {
            if ($id === null) {
                $id = $this->customers->create($data);
                $this->logger->log('create', 'customer', $id, null, $data, $data['name']);

                return $id;
            }
            $before = $this->customers->find($id) ?? throw HttpException::notFound();
            $this->customers->update($id, $data);
            $this->logger->log('update', 'customer', $id, $before, $data, $data['name']);

            return $id;
        });
    }

    public function saveSupplier(?int $id, array $input): int
    {
        $data = Validator::validate($input, [
            'name' => 'required|string|max:120', 'contact' => 'string|max:120', 'phone' => 'string|max:30', 'email' => 'email|max:190',
            'address' => 'string|max:255', 'notes' => 'string|max:500', 'is_active' => 'bool',
        ]);
        if ($this->suppliers->nameExists($data['name'], $id)) {
            throw Validator::fail('name', 'unique');
        }

        return $this->db->transaction(function () use ($id, $data): int {
            if ($id === null) {
                $id = $this->suppliers->create($data);
                $this->logger->log('create', 'supplier', $id, null, $data, $data['name']);

                return $id;
            }
            $before = $this->suppliers->find($id) ?? throw HttpException::notFound();
            $this->suppliers->update($id, $data);
            $this->logger->log('update', 'supplier', $id, $before, $data, $data['name']);

            return $id;
        });
    }
}
