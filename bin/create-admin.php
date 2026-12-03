<?php

declare(strict_types=1);

/**
 * Crée un compte administrateur : php bin/create-admin.php <email> <mot de passe> [prénom] [nom]
 * Passe par le service métier (validation, mot de passe haché, journal d'activité).
 */

use App\Core\App;
use App\Core\Database;
use App\Core\Request;
use App\Core\Session;
use App\Core\ValidationException;
use App\Services\UserService;

$config = require dirname(__DIR__) . '/app/bootstrap.php';

[, $email, $password, $first, $last] = array_pad($argv, 5, null);
if ($email === null || $password === null) {
    fwrite(STDERR, "Usage : php bin/create-admin.php <email> <mot de passe> [prénom] [nom]\n");
    exit(1);
}

$app = App::create($config, Session::memory(), new Database($config['db']), new Request('CLI', '/'));
try {
    $id = $app->container()->get(UserService::class)->create([
        'email' => $email, 'password' => $password, 'first_name' => $first ?? 'Admin', 'last_name' => $last ?? 'JEK',
        'role' => 'admin', 'locale' => 'fr', 'is_active' => '1',
    ]);
} catch (ValidationException $e) {
    foreach ($e->errors as $field => $message) {
        fwrite(STDERR, "$field : $message\n");
    }
    exit(1);
}
echo "Administrateur créé (#$id) : $email\n";
