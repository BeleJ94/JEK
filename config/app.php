<?php

declare(strict_types=1);

use App\Core\Env;

return [
    // Nom du logiciel et de l'entreprise qui l'exploite (écran de connexion, en-tête des exports).
    'name' => Env::get('APP_NAME', 'J-HESABU'),
    'company' => Env::get('APP_COMPANY', 'J-HESABU'),
    'env' => Env::get('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG'),
    'base_path' => Env::get('APP_BASE_PATH', ''),
    'default_locale' => 'fr',
    'locales' => ['fr', 'en'],
    'timezone' => Env::get('APP_TIMEZONE', 'Africa/Lubumbashi'),
    'session' => [
        'name' => 'jek_session',
        'lifetime' => 60 * 60 * 8,
        'secure' => Env::bool('SESSION_SECURE'),
    ],
    'security' => [
        'max_login_attempts' => 5,
        'lockout_minutes' => 15,
    ],
    // Règles du stock.
    'stock' => [
        // false : une sortie ou un transfert supérieur au stock disponible est refusé.
        'allow_negative' => Env::bool('STOCK_ALLOW_NEGATIVE'),
        // Taux de taxe (%) proposé sur les réservations et les factures ; 0 : pas de taxe.
        'tax_rate' => (float) Env::get('TAX_RATE', '16'),
    ],
    'db' => [
        'host' => Env::get('DB_HOST', '127.0.0.1'),
        'port' => (int) Env::get('DB_PORT', '3306'),
        'name' => Env::get('DB_NAME', 'jek_db'),
        'user' => Env::get('DB_USER', 'root'),
        'pass' => Env::get('DB_PASS', ''),
    ],
];
