<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\PrintSettings;

/** Administration › Impression : format des documents (A4 ou ticket) par caisse et par dépôt, avec un ticket d'essai. */
final class PrintController extends Controller
{
    public function __construct(ControllerContext $ctx, private readonly PrintSettings $settings)
    {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        // Ticket d'essai : un reçu inventé, sans rien lire ni enregistrer.
        $sale = ['reference' => 'RES-0000', 'invoice_reference' => 'FAC-0000', 'warehouse_name' => t('printing.sample_warehouse'),
            'customer_name' => t('printing.sample_customer'), 'customer_contact' => null, 'customer_phone' => '+243 800 000 000', 'customer_address' => null];
        $payment = ['receipt' => 'REC-0000', 'paid_on' => date('Y-m-d'), 'amount' => 125.5, 'currency' => 'USD', 'received' => 125.5, 'rate' => null, 'method' => 'cash',
            'reference' => null, 'account_name' => null, 'user_name' => $this->user()->name(), 'partial' => ['balance' => 74.5]];

        return $this->render('settings/printing', [
            'title' => t('nav.settings_printing'),
            'groups' => $this->settings->all(),
            'sample' => ['stamp' => t('printing.sample_stamp'), 'title' => t('printing.test')] + SalesDocuments::receipt($sale, $payment),
        ]);
    }

    public function save(Request $request): Response
    {
        $this->settings->save($request->body);

        return $this->saved($request, '/settings/printing', t('flash.updated'));
    }
}
