<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\CommercialTerms;
use App\Support\Session;
use PDO;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = Database::pdo();
        Database::resetData();

        // A leitura das condições comerciais é guardada por requisição; entre
        // testes o banco foi limpo, então a memória também precisa ser.
        CommercialTerms::forget();

        Session::start();
        $_SESSION = [];
    }
}
