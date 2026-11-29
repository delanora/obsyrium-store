<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Config\Env;
use Tests\Support\Database;

Env::load(dirname(__DIR__) . '/.env');

// Esconde credenciais reais da loja: chave vazia aqui volta para getenv(),
// que é como cada teste liga o Google quando precisa.
Env::load(dirname(__DIR__) . '/tests/env.testing', true);

// Sessão de CLI: sem cache de headers, para login/logout nos testes não
// dependerem de resposta HTTP.
ini_set('session.cache_limiter', '');
ini_set('session.save_path', sys_get_temp_dir());

// Recomeça o schema do banco de teste a cada execução: as migrations são a
// única fonte de verdade, então a suíte pega uma migration nova sem passo extra.
Database::migrateFresh();
