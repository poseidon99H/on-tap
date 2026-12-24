<?php

declare(strict_types=1);

function db(): PDO
{
    return new PDO(
        getenv('TINCHI_DSN') ?: 'mysql:host=127.0.0.1;port=33307;dbname=tinchi;charset=utf8mb4',
        getenv('TINCHI_USER') ?: 'root',
        getenv('TINCHI_PASS') ?: 'tinchi_demo',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ],
    );
}
