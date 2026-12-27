#!/usr/bin/env php
<?php

declare(strict_types=1);

$payload = [
    'version' => 1,
    'ok' => true,
    'status' => 'bootstrap_unimplemented',
    'arms' => [],
    'exact_resolver_preserved' => false,
    'similarity_authorizes_edges' => false,
];

echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
