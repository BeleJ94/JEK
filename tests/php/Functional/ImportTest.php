<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Core\XlsxReader;
use Tests\DatabaseTestCase;

/** Administration → Import des référentiels : vérification à blanc, import, liaisons, mise à jour, erreurs, accès. */
final class ImportTest extends DatabaseTestCase
{
    private const HEADERS = [
        'Sites' => ['Code *', 'Nom *', 'Ville', 'Adresse', 'Actif'],
        'Dépôts' => ['Code *', 'Nom *', 'Site *', 'Nom du site', 'Ville', 'Actif'],
        'Catégories' => ['Nom *', 'Actif'],
        'Caisses' => ['Code *', 'Nom *', 'Type *', 'Monnaie', 'Site *', 'Nom du site', 'Numéro (compte, téléphone)', 'Solde d\'ouverture', 'Date d\'ouverture *', 'Actif'],
        'Utilisateurs' => ['Identifiant *', 'E-mail', 'Prénom *', 'Nom *', 'Rôle *', 'Langue', 'Actif'],
        'Accès sites' => ['Utilisateur *', 'Nom complet', 'Site *', 'Nom du site'],
        'Accès dépôts' => ['Utilisateur *', 'Nom complet', 'Dépôt *', 'Nom du dépôt'],
        'Accès caisses' => ['Utilisateur *', 'Nom complet', 'Caisse *', 'Nom de la caisse'],
        'Articles' => ['Référence', 'Désignation *', 'Catégorie', 'Unité *', 'Code-barres', 'Coût d\'achat', 'Monnaie du coût', 'Prix de vente', 'Monnaie du prix', 'TVA', 'Taux TVA %', 'Seuil d\'alerte', 'Notes', 'Actif'],
        'Stock initial' => ['Article (référence) *', 'Désignation', 'Dépôt *', 'Nom du dépôt', 'Quantité *', 'Coût unitaire', 'État'],
        'Clients' => ['Nom *', 'Contact', 'Téléphone', 'E-mail', 'Adresse', 'Notes', 'Actif'],
        'Fournisseurs' => ['Nom *', 'Contact', 'Téléphone', 'E-mail', 'Adresse', 'Notes', 'Actif'],
    ];

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    public function testTheTemplateMatchesTheImporter(): void
    {
        $book = XlsxReader::read(dirname(__DIR__, 3) . '/docs/J-HESABU-Modele-referentiels.xlsx');
        foreach (self::HEADERS as $sheet => $headers) {
            self::assertSame($headers, array_values($book[$sheet][3]), $sheet);
        }
        self::assertSame('2026-12-21', XlsxReader::toDate('46377'));
        self::assertSame('2026-01-05', XlsxReader::toDate('05/01/2026'));
    }

    public function testCheckThenImportWithLinksAndUpdates(): void
    {
        $session = $this->sessionFor($this->createUser('admin'));
        $rows = [
            'Sites' => [['GOM', 'Goma', 'Goma', '', 'Oui']],
            'Dépôts' => [['GOM-D1', 'Dépôt Goma', 'GOM', '', '', '']],
            'Catégories' => [['Ciments', '']],
            'Caisses' => [['GC1', 'Caisse Goma', 'Caisse', '', 'GOM', '', '', '250', '01/12/2026', ''], ['GC2', 'Caisse francs', 'Caisse', 'CDF', 'GOM', '', '', '140000', '01/12/2026', '']],
            'Utilisateurs' => [['mkasongo', 'm.kasongo@test.local', 'Marie', 'Kasongo', 'Financier', 'fr', ''], ['pmbala', '', 'Paul', 'Mbala', 'Magasinier', '', '']],
            'Accès sites' => [['mkasongo', '', 'GOM', '']],
            'Accès dépôts' => [['pmbala', '', 'GOM-D1', '']],
            'Accès caisses' => [['mkasongo', '', 'GC1', '']],
            'Articles' => [['CIM-50', 'Ciment 50 kg', 'Ciments', 'sac', '', '8', '', '12', '', 'Non', '', '10', '', ''], ['CIM-FC', 'Ciment en francs', 'Ciments', 'sac', '', '14000', 'FC', '28000', 'CDF', 'Non', '', '10', '', '']],
            'Stock initial' => [['CIM-50', '', 'GOM-D1', '', '40', '', 'Bon']],
            'Clients' => [['Bâtisseurs SARL', 'M. Ilunga', '0990000000', '', '', '', '']],
            'Fournisseurs' => [['Cimenterie du Kivu', '', '', '', '', '', '']],
        ];
        self::assertSame(422, $this->upload($session, $rows)->status, 'Caisse en francs refusée tant qu\'aucun taux n\'est saisi');
        $this->db->execute("INSERT INTO exchange_rates (currency, rate, effective_on) VALUES ('CDF', 2800, '2026-12-01')");
        $check = $this->upload($session, $rows);
        self::assertSame(200, $check->status);
        self::assertStringContainsString(t('import.check_ok'), $check->body);
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM sites WHERE code = 'GOM'"), 'La vérification n\'enregistre rien');

        $run = $this->http($session, 'POST', '/settings/import/run');
        self::assertSame(200, $run->status);
        self::assertStringContainsString(t('import.done'), $run->body);
        self::assertStringContainsString('mkasongo', $run->body);
        $site = (int) $this->value("SELECT id FROM sites WHERE code = 'GOM'");
        $warehouse = (int) $this->value("SELECT id FROM warehouses WHERE code = 'GOM-D1' AND site_id = :s", ['s' => $site]);
        self::assertGreaterThan(0, $warehouse);
        $account = $this->row("SELECT * FROM treasury_accounts WHERE code = 'GC1'");
        self::assertSame([$site, 'cash', 250.0, '2026-12-01'], [(int) $account['site_id'], $account['kind'], (float) $account['balance'], $account['opened_on']]);
        self::assertSame(['USD', ['CDF', '140000.00']], [$account['currency'], array_values($this->row("SELECT currency, balance FROM treasury_accounts WHERE code = 'GC2'"))]);
        $user = (int) $this->value("SELECT id FROM users WHERE username = 'mkasongo' AND role = 'finance'");
        self::assertSame([$site], array_map('intval', array_column($this->db->fetchAll('SELECT site_id FROM user_sites WHERE user_id = :u', ['u' => $user]), 'site_id')));
        self::assertSame((int) $account['id'], (int) $this->value('SELECT account_id FROM user_accounts WHERE user_id = :u', ['u' => $user]));
        self::assertSame('clerk', $this->value("SELECT role FROM users WHERE username = 'pmbala'"));
        self::assertSame($warehouse, (int) $this->value("SELECT uw.warehouse_id FROM user_warehouses uw JOIN users u ON u.id = uw.user_id WHERE u.username = 'pmbala'"));
        $product = $this->row("SELECT p.*, c.name AS category FROM products p JOIN categories c ON c.id = p.category_id WHERE p.sku = 'CIM-50'");
        self::assertSame(['Ciments', 12.0, 10.0], [$product['category'], (float) $product['price'], (float) $product['alert_threshold']]);
        self::assertSame(40.0, (float) $this->value('SELECT quantity FROM stock_levels WHERE product_id = :p AND warehouse_id = :w', ['p' => $product['id'], 'w' => $warehouse]));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM customers WHERE name = 'Bâtisseurs SARL'"));

        self::assertSame(['5.0000', '10.000000', 'CDF', '28000.00'], array_values($this->row("SELECT cost, price, price_currency, price_amount FROM products WHERE sku = 'CIM-FC'")));

        // Réimport du même fichier modifié : mise à jour, pas de doublon, stock initial non doublé.
        $rows['Articles'][0][7] = '13';
        // Ancien modèle, sans la colonne « Monnaie » : accepté, la monnaie des caisses ne change pas.
        $rows['@Caisses'] = array_values(array_diff(self::HEADERS['Caisses'], ['Monnaie']));
        $rows['Caisses'] = [['GC2', 'Caisse francs', 'Caisse', 'GOM', '', '', '140000', '01/12/2026', '']];
        $this->upload($session, $rows);
        $this->http($session, 'POST', '/settings/import/run');
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM products WHERE sku = 'CIM-50'"));
        self::assertSame('CDF', $this->value("SELECT currency FROM treasury_accounts WHERE code = 'GC2'"));
        self::assertSame(13.0, (float) $this->value("SELECT price FROM products WHERE sku = 'CIM-50'"));
        self::assertSame(40.0, (float) $this->value('SELECT quantity FROM stock_levels WHERE product_id = :p AND warehouse_id = :w', ['p' => $product['id'], 'w' => $warehouse]));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM users WHERE username = 'mkasongo'"));
    }

    public function testErrorsAreListedAndNothingIsSaved(): void
    {
        $session = $this->sessionFor($this->createUser('admin'));
        $check = $this->upload($session, [
            'Sites' => [['NEW', 'Nouveau site', '', '', '']],
            'Dépôts' => [['X-D1', 'Dépôt X', 'ZZZ', '', '', '']],
            'Utilisateurs' => [['jo', '', 'Jo', '', 'Inconnu', '', '']],
            'Stock initial' => [['NOPE', '', 'X-D1', '', '5', '', '']],
        ]);
        self::assertSame(422, $check->status);
        self::assertStringContainsString('Dépôts, ligne 4', $check->body);
        self::assertStringContainsString('ZZZ', $check->body);
        self::assertStringContainsString('Utilisateurs, ligne 4', $check->body);
        self::assertStringContainsString('Stock initial, ligne 4', $check->body);
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM sites WHERE code = 'NEW'"));
        // Rien en attente : l'import est refusé.
        self::assertSame(422, $this->http($session, 'POST', '/settings/import/run')->status);
    }

    public function testAjaxPreviewShowsEachRowThenImports(): void
    {
        $session = $this->sessionFor($this->createUser('admin'));
        $this->db->execute("INSERT INTO categories (name) VALUES ('Boissons')");
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $res = $this->upload($session, [
            'Catégories' => [['Boissons', ''], ['Épicerie', '']],
            'Articles' => [['EAU-1', 'Eau 1,5 L', 'Boissons', 'bouteille', '', '', '', '1', '', '', '', '', '', ''], ['X-1', 'Article perdu', 'Inconnue', 'pièce', '', '', '', '', '', '', '', '', '', '']],
        ], $ajax);
        self::assertSame(200, $res->status);
        $json = json_decode($res->body, true);
        self::assertFalse($json['ok']);
        self::assertSame(['update', 'create'], array_column($json['preview']['Catégories']['rows'], 'status'));
        self::assertSame(['create', 'error'], array_column($json['preview']['Articles']['rows'], 'status'));
        $why = $json['preview']['Articles']['rows'][1]['messages'][0];
        self::assertStringContainsString('Inconnue', $why['text']);
        self::assertStringContainsString('Catégories', $why['text']);
        self::assertSame(['category', 2, 'Catégorie'], [$why['column'], $why['col'], $why['header']]);
        self::assertNotEmpty($why['hint']);
        self::assertSame('Nom', $json['preview']['Catégories']['columns'][0]);
        self::assertSame(422, $this->http($session, 'POST', '/settings/import/run', [], $ajax)->status, 'Fichier avec erreurs : rien en attente');

        // Fichier corrigé : aperçu prêt, puis import en JSON.
        $json = json_decode($this->upload($session, ['Catégories' => [['Épicerie', '']], 'Utilisateurs' => [['akabeya', '', 'Anne', 'Kabeya', 'Audit', '', '']]], $ajax)->body, true);
        self::assertTrue($json['ok']);
        $done = json_decode($this->http($session, 'POST', '/settings/import/run', [], $ajax)->body, true);
        self::assertTrue($done['committed']);
        self::assertSame('akabeya', $done['passwords'][0]['login']);
        self::assertTrue(password_verify($done['passwords'][0]['password'], (string) $this->value("SELECT password_hash FROM users WHERE username = 'akabeya'")));
    }

    public function testOnlyTheDirectionImports(): void
    {
        foreach (['manager', 'finance', 'clerk'] as $role) {
            $session = $this->sessionFor($this->createUser($role));
            self::assertSame(403, $this->http($session, 'GET', '/settings/import')->status, $role);
            self::assertSame(403, $this->http($session, 'GET', '/settings/import/template')->status, $role);
        }
        $admin = $this->sessionFor($this->createUser('admin'));
        self::assertSame(200, $this->http($admin, 'GET', '/settings/import')->status);
        $template = $this->http($admin, 'GET', '/settings/import/template');
        self::assertSame(200, $template->status);
        self::assertStringStartsWith('PK', $template->body);
    }

    /** Dépose un classeur construit à la volée (en-têtes en ligne 3, données dès la ligne 4). */
    private function upload(\App\Core\Session $session, array $rows, array $headers = []): \App\Core\Response
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'imp');
        $this->files[] = $path;
        $this->writeXlsx($path, $rows);

        return $this->http($session, 'POST', '/settings/import', [], $headers, ['file' => ['name' => 'import.xlsx', 'tmp_name' => $path, 'size' => filesize($path), 'error' => UPLOAD_ERR_OK, 'type' => '']]);
    }

    private function writeXlsx(string $path, array $rows): void
    {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $sheets = '';
        $rels = '';
        $types = '';
        $i = 0;
        foreach (self::HEADERS as $name => $headers) {
            $i++;
            $xmlRows = '';
            $lines = [3 => $rows['@' . $name] ?? $headers];
            foreach ($rows[$name] ?? [] as $k => $line) {
                $lines[4 + $k] = $line;
            }
            foreach ($lines as $r => $cells) {
                $xmlRows .= '<row r="' . $r . '">';
                foreach (array_values($cells) as $c => $v) {
                    if ($v !== '') {
                        $xmlRows .= '<c r="' . chr(65 + $c) . $r . '" t="inlineStr"><is><t>' . $esc((string) $v) . '</t></is></c>';
                    }
                }
                $xmlRows .= '</row>';
            }
            $zip->addFromString("xl/worksheets/sheet$i.xml", '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $xmlRows . '</sheetData></worksheet>');
            $sheets .= '<sheet name="' . $esc($name) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
            $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
            $types .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $sheets . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/>' . $types . '</Types>');
        $zip->close();
    }

    public function testRetiredRolesAreRefused(): void
    {
        $session = $this->sessionFor($this->createUser('admin'));
        foreach (['Gestionnaire de stock', 'Consultation', 'manager', 'viewer'] as $role) {
            $json = json_decode($this->upload($session, ['Utilisateurs' => [['akabeya', '', 'Anne', 'Kabeya', $role, '', '']]], ['X-Requested-With' => 'XMLHttpRequest'])->body, true);
            self::assertFalse($json['ok'], $role);
            self::assertSame('role', $json['preview']['Utilisateurs']['rows'][0]['messages'][0]['column'], $role);
        }
    }
}
