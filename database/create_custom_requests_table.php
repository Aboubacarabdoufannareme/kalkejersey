<?php

// CLI-only migration: creates the kj_custom_requests table.
// Safe to re-run (CREATE TABLE IF NOT EXISTS). Never reachable
// through a web server.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/config/database.php';

$connection = (new Database())->connect();

$sql = "
    CREATE TABLE IF NOT EXISTS kj_custom_requests (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        request_number varchar(50) NOT NULL,
        user_id bigint(20) unsigned DEFAULT NULL,
        customer_name varchar(150) NOT NULL,
        customer_email varchar(150) NOT NULL,
        customer_phone varchar(30) NOT NULL,
        jersey_type enum('home','away','third','other') NOT NULL,
        team_name varchar(150) NOT NULL,
        player_name varchar(150) DEFAULT NULL,
        jersey_number varchar(10) DEFAULT NULL,
        size enum('S','M','L','XL','XXL') NOT NULL,
        quantity smallint(5) unsigned NOT NULL DEFAULT 1,
        instructions text DEFAULT NULL,
        status enum('new','reviewing','contacted','quoted','completed','rejected')
            NOT NULL DEFAULT 'new',
        admin_notes text DEFAULT NULL,
        created_at timestamp NULL DEFAULT current_timestamp(),
        updated_at timestamp NULL DEFAULT current_timestamp()
            ON UPDATE current_timestamp(),
        PRIMARY KEY (id),
        UNIQUE KEY request_number (request_number),
        KEY fk_kj_custom_requests_user (user_id),
        KEY idx_kj_custom_requests_status (status),
        KEY idx_kj_custom_requests_created (created_at),
        CONSTRAINT fk_kj_custom_requests_user
            FOREIGN KEY (user_id) REFERENCES kj_users (id)
            ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
";

$connection->exec($sql);

echo "kj_custom_requests table is ready.\n";
