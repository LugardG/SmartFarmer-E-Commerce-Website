<?php
// logout.php - Complete session destruction
session_name('SMARTFARMER_SESSION');
session_start();
$_SESSION = [];
session_destroy();
header('Location: index.php?page=login');
exit;