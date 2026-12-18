<?php
// bootstrap.php - Loads the .env file so PHP can read it

$envFile = __DIR__ . '/.env';

if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        // Skip comments and empty lines
        if ($line === '' || str_starts_with($line, '#')) continue;
        
        // Split into KEY and VALUE
        if (str_contains($line, '=')) {
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value, " \t\n\r\0\x0B\"'"); // trims spaces and quotes
            $_ENV[$key] = $value;
        }
    }
} else {
    die("Error: .env file is missing. Please create one from .env.example");
}