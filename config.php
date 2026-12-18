<?php
// config.php — PRIVATE CONFIGURATION
// DO NOT SHARE THIS FILE. ADD TO .gitignore
// NEVER COMMIT THIS TO VERSION CONTROL.

// ============ PLATFORM SETTLEMENT CONFIGURATION ============
// Replace these with your actual bank details.
// These are placeholders — update with your real values.
$platformBankAccount = [
    'bank_name' => 'Cooperative Bank of Kenya',           // e.g., 'Cooperative Bank of Kenya'
    'account_name' => 'George Mburu Macharia',     // e.g., 'SmartFarm Technologies Ltd'
    'account_number' => '01102156990001', // e.g., '01102156990001'
    'branch' => 'Kutus Branch',            // e.g., 'Kutus Branch'
    'swift_code' => 'EQBLKENA'          // e.g., 'EQBLKENA'
];

// Settlement window in hours. Funds are held for this period before being sent to the bank.
$settlementWindowHours = 8;

// ============ GOOGLE MAPS API KEY ============
// Move this here for security instead of hardcoding in the dashboard.
$googleMapsApiKey = 'deef1945a0e4c76facca81d1eb62ed87';