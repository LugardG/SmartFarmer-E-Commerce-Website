<?php
// get_article.php — Serve specialist articles + crop guides
// Formats: json (view) | txt (plain text download) | pdf (real PDF download)
// Uses FPDF at fpdf/fpdf19/fpdf.php and SafePdf at SafePdf.php
session_name('SMARTFARMER_SESSION');
session_set_cookie_params(['lifetime' => 7200, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
require_once 'db.php';

// ---------- OUTPUT BUFFERING ----------
// Start buffering immediately so stray notices/warnings/BOM/whitespace
// never corrupt PDF or download headers later. outputPdf() and the txt
// branches will clear this buffer before sending their own output.
ob_start();

// Log errors but do not print them (prevents "data already output" in FPDF)
ini_set('display_errors', '0');
error_reporting(E_ALL);

// ---------- PARAMS ----------
$id     = trim($_GET['id'] ?? '');
$type   = strtolower(trim($_GET['type']   ?? 'article'));
$format = strtolower(trim($_GET['format'] ?? 'json'));
$mode   = strtolower(trim($_GET['mode']   ?? ''));

if ($mode === 'download') {
    if (!in_array($format, ['txt','pdf'], true)) $format = 'pdf';
} elseif ($mode === 'view') {
    if ($format !== 'json') $format = 'json';
}

$isLoggedIn = isset($_SESSION['user_id']) || isset($_SESSION['user']);
$viewerId   = $_SESSION['user']['id']   ?? $_SESSION['user_id']   ?? 0;
$viewerRole = $_SESSION['user']['role'] ?? $_SESSION['user_role'] ?? '';
$isAdmin    = in_array($viewerRole, ['admin', 'super_admin'], true);

if ($id === '') {
    if ($format === 'json') { header('Content-Type: application/json'); echo json_encode(['error'=>'Missing id']); exit; }
    http_response_code(400); exit('Missing id');
}

// ---------- LOOKUP ----------
if ($type === 'guide') {
    $row = ctype_digit((string)$id)
        ? db_get_row("SELECT * FROM crop_guides WHERE id = ? LIMIT 1", [(int)$id])
        : db_get_row("SELECT * FROM crop_guides WHERE guide_id = ? LIMIT 1", [$id]);
    if (!$row) {
        if ($format === 'json') { header('Content-Type: application/json'); echo json_encode(['error'=>'Invalid guide ID']); exit; }
        http_response_code(404); exit('Invalid guide ID');
    }
    serveGuide($row, $format, $isLoggedIn, $viewerId, $mode);

} else {
    if (ctype_digit((string)$id)) {
        $row = db_get_row("
            SELECT a.*, u.name AS author_name, u.role AS author_role, u.verification_status,
                   (SELECT COUNT(*) FROM comments WHERE article_id = a.id AND is_approved = 1) AS comment_count
            FROM articles a JOIN users u ON a.author_id = u.id
            WHERE a.id = ? LIMIT 1
        ", [(int)$id]);
    } else {
        $row = db_get_row("
            SELECT a.*, u.name AS author_name, u.role AS author_role, u.verification_status,
                   (SELECT COUNT(*) FROM comments WHERE article_id = a.id AND is_approved = 1) AS comment_count
            FROM articles a JOIN users u ON a.author_id = u.id
            WHERE a.article_id = ? LIMIT 1
        ", [$id]);
    }
    if (!$row) {
        if ($format === 'json') { header('Content-Type: application/json'); echo json_encode(['error'=>'Invalid article ID']); exit; }
        http_response_code(404); exit('Invalid article ID');
    }

    $isOwner = ((int)($row['author_id'] ?? 0) === (int)$viewerId);
    if (empty($row['is_published']) && !$isAdmin && !$isOwner) {
        if ($format === 'json') { header('Content-Type: application/json'); echo json_encode(['error'=>'Article not available']); exit; }
        http_response_code(404); exit('Article not available');
    }

    serveArticle($row, $format, $isLoggedIn, $viewerId, $mode);
}

// =========================================================================
// SERVE ARTICLE
// =========================================================================
function serveArticle($article, $format, $isLoggedIn, $viewerId, $mode = '') {
    $viewedKey = 'viewed_article_' . $article['id'];
    if (empty($_SESSION[$viewedKey])) {
        try { db_query("UPDATE articles SET views_count = views_count + 1 WHERE id = ?", [$article['id']]); } catch (Exception $e) {}
        $_SESSION[$viewedKey] = true;
    }
    try {
        db_insert('audit_logs', [
            'log_id'      => 'LOG' . date('YmdHis') . rand(100, 999),
            'user_id'     => $viewerId,
            'action'      => 'article_' . ($format === 'json' ? 'viewed' : 'downloaded'),
            'entity_type' => 'article',
            'entity_id'   => $article['id'],
            'details'     => "Served article as {$format}: " . $article['title'],
            'ip_address'  => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            'created_at'  => date('Y-m-d H:i:s')
        ]);
    } catch (Exception $e) {}

    if ($format === 'json') {
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/json');
        echo json_encode([
            'id'              => $article['id'],
            'article_id'      => $article['article_id'] ?? '',
            'title'           => htmlspecialchars($article['title']),
            'category'        => ucfirst($article['category'] ?? 'General'),
            'content'         => nl2br(htmlspecialchars($article['content'])),
            'raw_content'     => $article['content'],
            'author'          => htmlspecialchars($article['author_name'] ?? 'Unknown'),
            'author_role'     => ucfirst($article['author_role'] ?? ''),
            'author_verified' => (($article['verification_status'] ?? '') === 'verified'),
            'views'           => ($article['views_count'] ?? 0),
            'comments'        => (int)($article['comment_count'] ?? 0),
            'date'            => date('F j, Y', strtotime($article['published_at'] ?? $article['created_at'] ?? 'now')),
            'read_time'       => max(1, ceil(str_word_count(strip_tags($article['content'] ?? '')) / 200)) . ' min read',
            'excerpt'         => htmlspecialchars($article['excerpt'] ?? ''),
            'can_download'    => $isLoggedIn
        ]);
        exit;
    }

    $title    = $article['title'] ?? 'Article';
    $author   = $article['author_name'] ?? 'Unknown';
    $category = ucfirst($article['category'] ?? 'General');
    $date     = date('F j, Y', strtotime($article['published_at'] ?? $article['created_at'] ?? 'now'));
    $content  = $article['content'] ?? '';
    $excerpt  = $article['excerpt'] ?? '';
    $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', substr($title, 0, 80));
    if ($filename === '') $filename = 'article';

    if ($format === 'pdf') {
        outputPdf([
            'kind'     => 'article',
            'title'    => $title,
            'author'   => $author,
            'category' => $category,
            'date'     => $date,
            'excerpt'  => $excerpt,
            'content'  => $content,
            'filename' => $filename,
        ], $mode);   // 'view' or 'download'
        exit;
    }

    // ---------- TXT ----------
    while (ob_get_level() > 0) ob_end_clean();
    $body  = str_repeat('=', 60) . "\n" . $title . "\n" . str_repeat('=', 60) . "\n\n";
    $body .= "Category: {$category}\nAuthor:   {$author}\nDate:     {$date}\n";
    $body .= "Exported: " . date('F j, Y g:i A') . "\n\n";
    if (strip_tags($excerpt) !== '') {
        $body .= "SUMMARY\n" . str_repeat('-', 60) . "\n" . wordwrap(strip_tags($excerpt), 78) . "\n\n";
    }
    $body .= "ARTICLE\n" . str_repeat('-', 60) . "\n" . wordwrap(strip_tags($content), 78) . "\n\n";
    $body .= str_repeat('-', 60) . "\n© " . date('Y') . " SmartFarm Technologies\n";

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: ' . strlen($body));
    header('Content-Disposition: attachment; filename="' . $filename . '.txt"');
    echo $body;
    exit;
}

// =========================================================================
// SERVE GUIDE
// =========================================================================
function serveGuide($guide, $format, $isLoggedIn, $viewerId, $mode = '') {
    try {
        db_insert('audit_logs', [
            'log_id'      => 'LOG' . date('YmdHis') . rand(100, 999),
            'user_id'     => $viewerId,
            'action'      => 'guide_' . ($format === 'json' ? 'viewed' : 'downloaded'),
            'entity_type' => 'crop_guide',
            'entity_id'   => $guide['id'],
            'details'     => "Served guide as {$format}: " . $guide['title'],
            'ip_address'  => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            'created_at'  => date('Y-m-d H:i:s')
        ]);
    } catch (Exception $e) {}

    if ($format === 'json') {
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/json');
        echo json_encode([
            'id'       => $guide['id'],
            'guide_id' => $guide['guide_id'] ?? '',
            'title'    => htmlspecialchars($guide['title']),
            'crop'     => $guide['crop_name'] ?? '',
            'content'  => nl2br(htmlspecialchars($guide['content'] ?? '')),
            'growing_season' => $guide['growing_season'] ?? '',
            'soil_requirements' => $guide['soil_requirements'] ?? '',
            'climate_requirements' => $guide['climate_requirements'] ?? '',
            'planting_guide' => $guide['planting_guide'] ?? '',
            'fertilizer' => $guide['fertilizer'] ?? '',
        ]);
        exit;
    }

    $title    = $guide['title'] ?? 'Crop Guide';
    $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', substr($title, 0, 80));
    if ($filename === '') $filename = 'guide';

    if ($format === 'pdf') {
        outputPdf([
            'kind'    => 'guide',
            'title'   => $title,
            'crop'    => $guide['crop_name']      ?? '',
            'season'  => $guide['growing_season'] ?? '',
            'sections' => [
                'Soil Requirements'    => $guide['soil_requirements']    ?? '',
                'Climate Requirements' => $guide['climate_requirements'] ?? '',
                'Planting Guide'       => $guide['planting_guide']       ?? '',
                'Fertilizer'           => $guide['fertilizer']           ?? '',
                'Full Guide'           => $guide['content']              ?? '',
            ],
            'filename' => $filename,
        ], $mode);   // 'view' or 'download'
        exit;
    }

    // ---------- TXT ----------
    while (ob_get_level() > 0) ob_end_clean();
    $body = str_repeat('=', 60) . "\n" . $title . "\n" . str_repeat('=', 60) . "\n\n";
    $body .= "Crop:     " . ($guide['crop_name'] ?? '—') . "\n";
    $body .= "Season:   " . ($guide['growing_season'] ?? '—') . "\n";
    $body .= "Exported: " . date('F j, Y g:i A') . "\n\n";
    foreach ([
        'SOIL REQUIREMENTS'    => 'soil_requirements',
        'CLIMATE REQUIREMENTS' => 'climate_requirements',
        'PLANTING GUIDE'       => 'planting_guide',
        'FERTILIZER'           => 'fertilizer',
        'FULL GUIDE'           => 'content',
    ] as $label => $col) {
        if (!empty($guide[$col])) {
            $body .= $label . "\n" . str_repeat('-', 60) . "\n" . wordwrap(strip_tags($guide[$col]), 78) . "\n\n";
        }
    }
    $body .= str_repeat('-', 60) . "\n© " . date('Y') . " SmartFarm Technologies\n";

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: ' . strlen($body));
    header('Content-Disposition: attachment; filename="' . $filename . '.txt"');
    echo $body;
    exit;
}

// =========================================================================
// PDF OUTPUT — uses FPDF + SafePdf
// =========================================================================
function outputPdf($data, $mode = 'download') {
    // ----- Discard ANY stray output (BOM, whitespace, notices, echoes) -----
    // This MUST happen before FPDF::Output() runs its _checkoutput() guard.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $fpdfPath    = __DIR__ . '/fpdf/fpdf19/fpdf.php';
    $safePdfPath = __DIR__ . '/SafePdf.php';

    // Fallback: if either library is missing, deliver plain text
    if (!file_exists($fpdfPath) || !file_exists($safePdfPath)) {
        error_log("get_article.php: FPDF missing ({$fpdfPath}) or SafePdf missing ({$safePdfPath}). Falling back to txt.");
        $title    = $data['title'] ?? 'Document';
        $filename = $data['filename'] ?? 'document';
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '.txt"');
        echo "PDF library missing on this server.\n\n" . strip_tags($title) . "\n\n";
        if (($data['kind'] ?? '') === 'article') {
            echo strip_tags($data['content'] ?? '');
        } else {
            foreach (($data['sections'] ?? []) as $label => $val) {
                if ($val) echo "\n{$label}\n" . strip_tags($val) . "\n";
            }
        }
        exit;
    }

    // Order matters: FPDF first, then SafePdf (which extends it)
    require_once $fpdfPath;
    require_once $safePdfPath;

    $pdf = new SafePdf();
    $pdf->docTitle = $data['title'] ?? 'SmartFarm';
    $pdf->docKind  = $data['kind'] ?? 'article';
    $pdf->AliasNbPages();
    $pdf->SetAutoPageBreak(true, 22);
    $pdf->SetMargins(15, 22, 15);
    $pdf->SetTitle($pdf->docTitle);
    $pdf->SetAuthor('SmartFarm Kenya');
    $pdf->SetCreator('SmartFarm');
    $pdf->AddPage();

    $pdf->SetFont('Arial', 'B', 20);
    $pdf->SetTextColor(27, 67, 50);
    $pdf->MultiCell(0, 9, SafePdf::u($pdf->docTitle), 0, 'L');
    $pdf->Ln(1);

    $pdf->SetFont('Arial', '', 10);
    $pdf->SetTextColor(107, 144, 128);
    if (($data['kind'] ?? '') === 'article') {
        $meta = "By " . ($data['author'] ?? 'Unknown')
              . "  ·  " . ($data['category'] ?? 'General')
              . "  ·  " . ($data['date'] ?? '');
        $pdf->Cell(0, 6, SafePdf::u($meta), 0, 1, 'L');
    } else {
        $meta = "Crop: " . ($data['crop'] ?? '—')
              . "   |   Season: " . ($data['season'] ?? '—');
        $pdf->Cell(0, 6, SafePdf::u($meta), 0, 1, 'L');
    }
    $pdf->Ln(2);

    $pdf->SetDrawColor(45, 106, 79);
    $pdf->SetLineWidth(0.6);
    $y = $pdf->GetY();
    $pdf->Line(15, $y, 195, $y);
    $pdf->Ln(4);

    if (($data['kind'] ?? '') === 'article') {
        if (trim(strip_tags($data['excerpt'] ?? '')) !== '') {
            $pdf->SetFont('Arial', 'B', 11);
            $pdf->SetTextColor(45, 106, 79);
            $pdf->Cell(0, 6, 'SUMMARY', 0, 1, 'L');
            $pdf->SetFont('Arial', 'I', 10);
            $pdf->SetTextColor(60, 90, 75);
            $pdf->MultiCell(0, 5.5, SafePdf::u(trim(strip_tags($data['excerpt']))), 0, 'L');
            $pdf->Ln(3);
        }
        $pdf->SetFont('Arial', '', 11);
        $pdf->SetTextColor(27, 67, 50);
        $pdf->MultiCell(0, 6, SafePdf::u(strip_tags($data['content'] ?? '')), 0, 'L');
    } else {
        foreach (($data['sections'] ?? []) as $label => $val) {
            if (trim(strip_tags((string)$val)) === '') continue;
            $pdf->SetFont('Arial', 'B', 12);
            $pdf->SetTextColor(45, 106, 79);
            $pdf->Cell(0, 7, strtoupper($label), 0, 1, 'L');
            $pdf->SetDrawColor(82, 183, 136);
            $pdf->SetLineWidth(0.2);
            $y = $pdf->GetY();
            $pdf->Line(15, $y, 90, $y);
            $pdf->Ln(2);
            $pdf->SetFont('Arial', '', 10.5);
            $pdf->SetTextColor(27, 67, 50);
            $pdf->MultiCell(0, 5.5, SafePdf::u(strip_tags((string)$val)), 0, 'L');
            $pdf->Ln(3);
        }
    }

    $pdf->SetY(-18);
    $pdf->SetFont('Arial', 'I', 8);
    $pdf->SetTextColor(107, 144, 128);
    $pdf->Cell(0, 5, SafePdf::u('Downloaded from SmartFarm Kenya - smartfarm.co.ke'), 0, 1, 'C');
    $pdf->Cell(0, 5, SafePdf::u('© ' . date('Y') . ' SmartFarm Technologies'), 0, 1, 'C');

    $filename = ($data['filename'] ?? 'smartfarm') . '.pdf';
    if ($filename === '.pdf') $filename = 'smartfarm.pdf';

    // 'I' = inline (browser renders it in a new tab / iframe)
    // 'D' = attachment (force download)
    $disposition = ($mode === 'view') ? 'I' : 'D';

    // Final safety: make sure nothing is buffered before Output()
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $pdf->Output($disposition, $filename);
    exit;
}
// NOTE: SafePdf class moved to SafePdf.php