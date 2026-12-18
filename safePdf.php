<?php
// SafePdf.php — FPDF subclass with brand header/footer + UTF-8 helper.
// Must be required AFTER fpdf.php (it extends FPDF).

class SafePdf extends FPDF {
    public $docTitle = '';
    public $docKind  = 'article';

    // Convert UTF-8 → Latin-1 (FPDF core fonts are Latin-1 only)
    public static function u($text) {
        $text = (string)$text;
        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');
        }
        return utf8_decode($text);
    }

    function Header() {
        $this->SetFillColor(45, 106, 79);
        $this->Rect(0, 0, 210, 4, 'F');
        $this->SetY(10);
        $this->SetFont('Arial', 'B', 9);
        $this->SetTextColor(45, 106, 79);
        $this->Cell(0, 5, self::u('SmartFarm Kenya'), 0, 0, 'L');
        $this->SetFont('Arial', '', 8);
        $this->SetTextColor(107, 144, 128);
        $this->Cell(0, 5, self::u('smartfarm.co.ke'), 0, 0, 'R');
        $this->Ln(8);
    }

    function Footer() {
        $this->SetY(-12);
        $this->SetFont('Arial', 'I', 8);
        $this->SetTextColor(150, 170, 160);
        $this->Cell(0, 5, self::u('Page ' . $this->PageNo() . ' of {nb}'), 0, 0, 'C');
    }
}