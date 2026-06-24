<?php
$DB_HOST = 'localhost';
$DB_USER = 'root';
$DB_PASS = 'MIS_1990';        // <-- put your real MySQL root password here if one is set
$DB_NAME = 'slitting_calc_db';

$conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);

if ($conn->connect_error) {
    die('Database connection failed: ' . $conn->connect_error);
}

$conn->set_charset('utf8mb4');