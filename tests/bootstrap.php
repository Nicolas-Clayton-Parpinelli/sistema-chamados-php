<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

date_default_timezone_set('America/Sao_Paulo');

// Banco exclusivo de testes. No CI vem do serviço PostgreSQL do GitHub Actions.
if (getenv('TEST_DATABASE_URL') === false) {
    putenv('TEST_DATABASE_URL=postgres://postgres:postgres@127.0.0.1:5432/chamados_test');
}
