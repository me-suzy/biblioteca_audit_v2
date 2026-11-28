<?php
// Copiati in config.php, in afara directorului public (sau protejati-l de acces HTTP).
return [
    'report_csv' => __DIR__ . '/raport_linkuri.csv',
    'audit_log' => __DIR__ . '/jurnal_reparatii.jsonl',
    // Parola se seteaza in variabila de mediu AUDIT_ADMIN_PASSWORD.
    'db' => [
        // Exemplu pentru MySQL: mysql:host=localhost;dbname=biblioteca;charset=utf8mb4
        'dsn' => getenv('AUDIT_DB_DSN') ?: '',
        'user' => getenv('AUDIT_DB_USER') ?: '',
        'password' => getenv('AUDIT_DB_PASSWORD') ?: '',
        'table' => 'publicatii',           // ADAPTATI dupa schema reala
        'column' => 'download_url',        // ADAPTATI dupa schema reala
        'value_type' => 'url',              // 'url' sau 'filename'
    ],
    // Optional: folderul real cu PDF-uri, numai pentru administratori.
    // Se verifica existenta exacta in folderul configurat, fara a scrie fisiere.
    'pdf_root' => '',
];
