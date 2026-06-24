<?php
// =====================================================
// Configuração do banco de dados — Tucanet Painel
// =====================================================
//
// COMO PREENCHER (Hostinger):
//
// 1. No hPanel → Databases → MySQL Databases → crie um banco
// 2. A Hostinger vai te dar:
//    - Nome do banco (ex: u933539861_painel)
//    - Nome do usuário (ex: u933539861_admin)
//    - Senha (a que você definiu)
// 3. Cole esses 3 dados abaixo nos campos 'name', 'user' e 'pass'
// 4. O 'host' na Hostinger é sempre 'localhost'
//
// =====================================================

return [
    'db' => [
        'host'     => 'localhost',       // Na Hostinger é sempre 'localhost'
        'port'     => 3306,
        'name'     => 'u933539861_tucanet',
        'user'     => 'u933539861_tucanet',
        'pass'     => 'Fracter@20987?',
        'charset'  => 'utf8mb4',
    ],
    'session_name' => 'TUCANET_SID',
    'cors_origin'  => '*',
];
