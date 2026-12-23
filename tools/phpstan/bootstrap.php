<?php

declare(strict_types=1);

// Autoloader e aliases do Adianti, com o ambiente de teste (sem ele a configuração não carrega).
putenv('APP_ENV=test');
putenv('APP_SEED=phpstan');
putenv('REST_KEY=phpstan');
chdir(dirname(__DIR__, 2));
require 'init.php';
