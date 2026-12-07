<?php
// Database configuration for XAMPP (Apache + MariaDB/MySQL)
$db_host = "localhost";
$db_user = "root";
$db_pass = "";
$db_name = "ckapsave_db";
$db_port = 3306; // Change to 3307 if your XAMPP MySQL runs on port 3307

$conn = new mysqli($db_host, $db_user, $db_pass, $db_name, $db_port);

if ($conn->connect_error) {
    die("Database connection failed: " . $conn->connect_error);
}

$conn->set_charset("utf8mb4");
?>