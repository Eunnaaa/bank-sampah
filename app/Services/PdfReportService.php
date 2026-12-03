<?php

namespace App\Services;

use App\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class PdfReportService
{
    private array $pages = [];

    private string $currentStream = '';

    private float $pageW = 595.28;

    private float $pageH = 841.89;

    private float $mLeft = 40.0;

    private float $mRight = 40.0;

    private float $mTop = 40.0;

    private float $mBottom = 45.0;

    private float $y = 0.0;

    private int $pageCount = 0;

    public function generateCommodityReport(
        Tenant $tenant,
        string $periodLabel,
        int|float $totalDeposit,
        int|float $totalWithdrawal,
        int $totalDepositCount,
        Collection|array $categoriesSummary,
        CarbonInterface|string $printedAt
    ): string {
        $this->reset();
        $this->newPage();

        $printedAtStr = $printedAt instanceof CarbonInterface
            ? $printedAt->format('d/m/Y H:i').' WIB'
            : (string) $printedAt;

        // Header Dokumen
        $this->drawDocumentHeader(
            title: 'LAPORAN REKAPITULASI KOMODITAS & KAS',
            tenantName: $tenant->name ?? 'Bank Sampah RT '.$tenant->rt.' / RW '.$tenant->rw,
            community: 'RT '.($tenant->rt ?? '05').' · RW '.($tenant->rw ?? '08').' · '.($tenant->city ?? 'Jakarta'),
            periodLabel: $periodLabel,
            printedAt: $printedAtStr
        );

        // Ringkasan Kartu Statistik (Cards)
        $this->drawStatCards([
            [
                'label' => 'TOTAL SETORAN WARGA',
                'value' => 'Rp '.number_format((float) $totalDeposit, 0, ',', '.'),
                'subtext' => $totalDepositCount.' transaksi penimbangan',
                'bg' => [0.91, 0.96, 0.92],
                'border' => [0.75, 0.88, 0.78],
                'text_color' => [0.08, 0.45, 0.25],
            ],
            [
                'label' => 'TOTAL PENCAIRAN TABUNGAN',
                'value' => 'Rp '.number_format((float) $totalWithdrawal, 0, ',', '.'),
                'subtext' => 'Dana tabungan ditarik nasabah',
                'bg' => [0.99, 0.94, 0.94],
                'border' => [0.95, 0.80, 0.80],
                'text_color' => [0.70, 0.15, 0.15],
            ],
        ]);

        // Section Title: Tabel Komoditas
        $this->y -= 12;
        $this->text($this->mLeft, $this->y, 'Rekapitulasi Volume & Nilai Per Komoditas', 'F2', 11, [0.10, 0.22, 0.18]);
        $this->y -= 16;

        $columns = [
            ['title' => 'No', 'width' => 35, 'align' => 'C'],
            ['title' => 'Nama Komoditas', 'width' => 200, 'align' => 'L'],
            ['title' => 'Satuan', 'width' => 60, 'align' => 'C'],
            ['title' => 'Total Terkumpul', 'width' => 100, 'align' => 'R'],
            ['title' => 'Total Nilai Rupiah', 'width' => 120, 'align' => 'R'],
        ];

        $tableRows = [];
        $grandTotalSubtotal = 0;
        $no = 1;

        foreach ($categoriesSummary as $cat) {
            $catArray = is_array($cat) ? $cat : (array) $cat;
            $name = (string) ($catArray['name'] ?? '-');
            $unit = (string) ($catArray['unit'] ?? 'kg');
            $weight = (float) ($catArray['total_weight'] ?? 0);
            $subtotal = (int) ($catArray['total_subtotal'] ?? 0);
            $grandTotalSubtotal += $subtotal;

            $tableRows[] = [
                (string) $no++,
                $name,
                $unit,
                number_format($weight, 2, ',', '.').' '.$unit,
                'Rp '.number_format($subtotal, 0, ',', '.'),
            ];
        }

        $this->drawTable($columns, $tableRows, [
            ['label' => 'TOTAL KESELURUHAN', 'col_span' => 4, 'value' => 'Rp '.number_format($grandTotalSubtotal, 0, ',', '.')],
        ]);

        // Area Pengesahan / Tanda Tangan
        $this->drawSignatureBlock($tenant);

        return $this->render();
    }

    public function generateLedgerReport(
        Tenant $tenant,
        string $periodLabel,
        iterable $transactions,
        CarbonInterface|string $printedAt
    ): string {
        $this->reset();
        $this->newPage();

        $printedAtStr = $printedAt instanceof CarbonInterface
            ? $printedAt->format('d/m/Y H:i').' WIB'
            : (string) $printedAt;

        $this->drawDocumentHeader(
            title: 'BUKU BESAR MUTASI KAS TRANSAKSI',
            tenantName: $tenant->name ?? 'Bank Sampah RT '.$tenant->rt.' / RW '.$tenant->rw,
            community: 'RT '.($tenant->rt ?? '05').' · RW '.($tenant->rw ?? '08').' · '.($tenant->city ?? 'Jakarta'),
            periodLabel: $periodLabel,
            printedAt: $printedAtStr
        );

        $this->y -= 6;
        $this->text($this->mLeft, $this->y, 'Daftar Mutasi Transaksi Masuk & Keluar', 'F2', 11, [0.10, 0.22, 0.18]);
        $this->y -= 16;

        $columns = [
            ['title' => 'Waktu', 'width' => 80, 'align' => 'L'],
            ['title' => 'Jenis', 'width' => 85, 'align' => 'L'],
            ['title' => 'Nasabah / Alamat', 'width' => 120, 'align' => 'L'],
            ['title' => 'Rincian / Catatan', 'width' => 95, 'align' => 'L'],
            ['title' => 'Nominal (Rp)', 'width' => 75, 'align' => 'R'],
            ['title' => 'Petugas', 'width' => 60, 'align' => 'L'],
        ];

        $tableRows = [];
        $totalIn = 0;
        $totalOut = 0;

        foreach ($transactions as $tx) {
            $isDeposit = $tx->isDepositCredit();
            $amount = (float) abs($tx->total_amount);
            if ($tx->type === 'deposit') {
                $totalIn += $tx->total_amount;
            } else {
                $totalOut += $tx->total_amount;
            }

            $dateStr = $tx->posted_at
                ? $tx->posted_at->timezone(config('app.business_timezone', 'Asia/Jakarta'))->format('d/m/y H:i')
                : '-';

            $typeLabel = match (true) {
                $tx->reversal_of_id !== null => 'KOREKSI',
                $isDeposit => 'SETORAN',
                default => 'TARIK '.strtoupper($tx->withdrawalChannel() ?? 'TUNAI'),
            };

            $residentName = $tx->resident?->full_name ?? '-';
            if ($tx->resident?->household_code) {
                $residentName .= ' ('.$tx->resident->household_code.')';
            }

            $itemsDesc = '';
            if ($tx->items && $tx->items->count() > 0) {
                $itemsDesc = $tx->items->map(fn ($it) => ($it->category?->name ?? 'Item').': '.$it->weight.($it->category?->unit ?? 'kg'))->implode(', ');
            } else {
                $itemsDesc = (string) ($tx->notes ?? '-');
            }

            $formattedNominal = ($tx->increasesBalance() ? '+' : '-').number_format($amount, 0, ',', '.');
            $officerName = $tx->officer?->full_name ?? '-';

            $tableRows[] = [
                $dateStr,
                $typeLabel,
                $residentName,
                $itemsDesc,
                $formattedNominal,
                $officerName,
            ];
        }

        $summaryRows = [
            ['label' => 'TOTAL SETORAN (+)', 'col_span' => 4, 'value' => ($totalIn < 0 ? '-' : '+').'Rp '.number_format(abs($totalIn), 0, ',', '.')],
            ['label' => 'TOTAL PENCAIRAN (-)', 'col_span' => 4, 'value' => '-Rp '.number_format($totalOut, 0, ',', '.')],
        ];

        $this->drawTable($columns, $tableRows, $summaryRows);

        return $this->render();
    }

    private function reset(): void
    {
        $this->pages = [];
        $this->currentStream = '';
        $this->pageCount = 0;
        $this->y = 0.0;
    }

    private function newPage(): void
    {
        if ($this->pageCount > 0) {
            $this->pages[] = $this->currentStream;
        }
        $this->pageCount++;
        $this->currentStream = '';
        $this->y = $this->pageH - $this->mTop;
    }

    private function drawDocumentHeader(
        string $title,
        string $tenantName,
        string $community,
        string $periodLabel,
        string $printedAt
    ): void {
        $usableW = $this->pageW - $this->mLeft - $this->mRight;

        // Banner atas warna Forest Green
        $bannerH = 50.0;
        $bannerY = $this->y - $bannerH;
        $this->rect($this->mLeft, $bannerY, $usableW, $bannerH, [0.09, 0.25, 0.21], null);

        // Teks dalam banner
        $this->text($this->mLeft + 14, $bannerY + 28, strtoupper($tenantName), 'F2', 12, [1.0, 1.0, 1.0]);
        $this->text($this->mLeft + 14, $bannerY + 13, $community, 'F1', 8.5, [0.82, 0.91, 0.85]);

        // Tanggal cetak di kanan banner
        $this->text($this->pageW - $this->mRight - 150, $bannerY + 20, 'Dicetak: '.$printedAt, 'F1', 8.0, [0.82, 0.91, 0.85]);

        $this->y = $bannerY - 20;

        // Judul Dokumen
        $this->text($this->mLeft, $this->y, $title, 'F2', 14, [0.09, 0.25, 0.21]);
        $this->y -= 14;

        // Periode badge text
        $this->text($this->mLeft, $this->y, 'Periode Laporan: '.$periodLabel, 'F2', 9.5, [0.40, 0.45, 0.50]);
        $this->y -= 18;

        // Garis pemisah tipis
        $this->line($this->mLeft, $this->y, $this->pageW - $this->mRight, $this->y, [0.85, 0.88, 0.90], 0.75);
        $this->y -= 14;
    }

    /**
     * @param  array<int, array{label: string, value: string, subtext: string, bg: array<float>, border: array<float>, text_color: array<float>}>  $cards
     */
    private function drawStatCards(array $cards): void
    {
        $usableW = $this->pageW - $this->mLeft - $this->mRight;
        $count = count($cards);
        $gap = 12.0;
        $cardW = ($usableW - ($gap * ($count - 1))) / $count;
        $cardH = 50.0;
        $cardY = $this->y - $cardH;

        foreach ($cards as $i => $c) {
            $cardX = $this->mLeft + ($i * ($cardW + $gap));
            $this->rect($cardX, $cardY, $cardW, $cardH, $c['bg'], $c['border'], 0.75);

            $this->text($cardX + 10, $cardY + 34, $c['label'], 'F2', 7.5, [0.40, 0.48, 0.44]);
            $this->text($cardX + 10, $cardY + 19, $c['value'], 'F2', 12.5, $c['text_color']);
            $this->text($cardX + 10, $cardY + 7, $c['subtext'], 'F1', 7.5, [0.45, 0.52, 0.48]);
        }

        $this->y = $cardY - 14;
    }

    /**
     * @param  array<int, array{title: string, width: float|int, align: string}>  $columns
     * @param  array<int, array<int, string>>  $rows
     * @param  array<int, array{label: string, col_span: int, value: string}>  $summaryRows
     */
    private function drawTable(array $columns, array $rows, array $summaryRows = []): void
    {
        $usableW = $this->pageW - $this->mLeft - $this->mRight;
        $headerH = 22.0;
        $rowH = 18.0;
        $lineH = 10.0;

        $drawHeader = function () use ($columns, $usableW, $headerH): void {
            $y = $this->y - $headerH;
            $this->rect($this->mLeft, $y, $usableW, $headerH, [0.09, 0.25, 0.21], null);

            $curX = $this->mLeft;
            foreach ($columns as $col) {
                $w = (float) $col['width'];
                $title = $col['title'];
                $align = $col['align'];

                $textX = match ($align) {
                    'R' => $curX + $w - 8,
                    'C' => $curX + ($w / 2),
                    default => $curX + 8,
                };

                $this->drawAlignedText($textX, $y + 6.5, $title, 'F2', 8.5, [1.0, 1.0, 1.0], $align);
                $curX += $w;
            }

            $this->y = $y;
        };

        $drawHeader();

        foreach ($rows as $rowIndex => $row) {
            $cells = [];
            foreach ($columns as $colIdx => $col) {
                $text = $this->sanitizeText((string) ($row[$colIdx] ?? '-'));
                $cells[$colIdx] = explode("\n", wordwrap($text, max(1, (int) ((float) $col['width'] / 4.8)), "\n", true));
            }
            $cellRowH = $rowH + (max(array_map('count', $cells)) - 1) * $lineH;

            // Cek apakah halaman berikutnya dibutuhkan
            if ($this->y - $cellRowH < $this->mBottom + 50) {
                $this->newPage();
                $this->y -= 10;
                $drawHeader();
            }

            $rowY = $this->y - $cellRowH;
            $isEven = ($rowIndex % 2 === 0);
            $bg = $isEven ? [1.0, 1.0, 1.0] : [0.97, 0.98, 0.97];

            $this->rect($this->mLeft, $rowY, $usableW, $cellRowH, $bg, [0.89, 0.92, 0.95], 0.4);

            $curX = $this->mLeft;
            foreach ($columns as $colIdx => $col) {
                $w = (float) $col['width'];
                $align = $col['align'];

                $textX = match ($align) {
                    'R' => $curX + $w - 8,
                    'C' => $curX + ($w / 2),
                    default => $curX + 8,
                };

                foreach ($cells[$colIdx] as $lineIdx => $line) {
                    $this->drawAlignedText($textX, $rowY + $cellRowH - 12.5 - $lineIdx * $lineH, $line, 'F1', 8.0, [0.15, 0.18, 0.22], $align);
                }
                $curX += $w;
            }

            $this->y = $rowY;
        }

        // Summary Rows
        foreach ($summaryRows as $sRow) {
            if ($this->y - $rowH < $this->mBottom + 40) {
                $this->newPage();
                $this->y -= 10;
                $drawHeader();
            }

            $sY = $this->y - $rowH;
            $this->rect($this->mLeft, $sY, $usableW, $rowH, [0.92, 0.96, 0.94], [0.82, 0.88, 0.85], 0.5);

            $labelSpanW = 0.0;
            $colSpan = $sRow['col_span'];
            for ($c = 0; $c < $colSpan && $c < count($columns); $c++) {
                $labelSpanW += (float) $columns[$c]['width'];
            }

            $this->drawAlignedText($this->mLeft + $labelSpanW - 10, $sY + 5.5, $sRow['label'], 'F2', 8.5, [0.09, 0.25, 0.21], 'R');
            $this->drawAlignedText($this->pageW - $this->mRight - 8, $sY + 5.5, $sRow['value'], 'F2', 9.0, [0.09, 0.35, 0.21], 'R');

            $this->y = $sY;
        }

        $this->y -= 16;
    }

    private function drawSignatureBlock(Tenant $tenant): void
    {
        if ($this->y - 70 < $this->mBottom + 20) {
            $this->newPage();
        }

        $usableW = $this->pageW - $this->mLeft - $this->mRight;
        $signY = $this->y - 65;

        // Kolom Kiri: Mengetahui Pengurus RT
        $leftX = $this->mLeft + 20;
        $this->text($leftX, $signY + 50, 'Mengetahui,', 'F1', 8.5, [0.35, 0.40, 0.45]);
        $this->text($leftX, $signY + 38, 'Pengurus RT '.($tenant->rt ?? '05').' / RW '.($tenant->rw ?? '08'), 'F2', 8.5, [0.15, 0.20, 0.25]);
        $this->line($leftX, $signY + 5, $leftX + 140, $signY + 5, [0.70, 0.75, 0.80], 0.75);
        $this->text($leftX, $signY - 5, 'Ketua RT / Administrator', 'F1', 8.0, [0.45, 0.50, 0.55]);

        // Kolom Kanan: Dibuat Petugas Bank Sampah
        $rightX = $this->pageW - $this->mRight - 160;
        $this->text($rightX, $signY + 50, 'Petugas Pelaksana,', 'F1', 8.5, [0.35, 0.40, 0.45]);
        $this->text($rightX, $signY + 38, 'Pengelola Kas & Penimbangan', 'F2', 8.5, [0.15, 0.20, 0.25]);
        $this->line($rightX, $signY + 5, $rightX + 140, $signY + 5, [0.70, 0.75, 0.80], 0.75);
        $this->text($rightX, $signY - 5, 'Petugas Bank Sampah', 'F1', 8.0, [0.45, 0.50, 0.55]);

        $this->y = $signY - 20;
    }

    private function drawAlignedText(float $x, float $y, string $text, string $font, float $size, array $rgb, string $align): void
    {
        $charWidthEst = match ($font) {
            'F2' => $size * 0.58,
            default => $size * 0.52,
        };

        $cleanText = $this->sanitizeText($text);
        $textLen = strlen($cleanText);
        $estWidth = $textLen * $charWidthEst;

        $targetX = match ($align) {
            'R' => $x - $estWidth,
            'C' => $x - ($estWidth / 2),
            default => $x,
        };

        $this->text($targetX, $y, $cleanText, $font, $size, $rgb);
    }

    private function text(float $x, float $y, string $text, string $font = 'F1', float $size = 10.0, array $rgb = [0.1, 0.1, 0.1]): void
    {
        $r = $rgb[0];
        $g = $rgb[1];
        $b = $rgb[2];
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $this->sanitizeText($text));
        $this->currentStream .= sprintf("%0.2f %0.2f %0.2f rg\nBT /%s %0.2f Tf %0.2f %0.2f Td (%s) Tj ET\n", $r, $g, $b, $font, $size, $x, $y, $escaped);
    }

    private function rect(float $x, float $y, float $w, float $h, array $fillRgb, ?array $strokeRgb = null, float $lineWidth = 0.5): void
    {
        $fr = $fillRgb[0];
        $fg = $fillRgb[1];
        $fb = $fillRgb[2];
        $this->currentStream .= sprintf("%0.2f %0.2f %0.2f rg\n%0.2f %0.2f %0.2f %0.2f re f\n", $fr, $fg, $fb, $x, $y, $w, $h);
        if ($strokeRgb !== null) {
            $sr = $strokeRgb[0];
            $sg = $strokeRgb[1];
            $sb = $strokeRgb[2];
            $this->currentStream .= sprintf("%0.2f w\n%0.2f %0.2f %0.2f RG\n%0.2f %0.2f %0.2f %0.2f re S\n", $lineWidth, $sr, $sg, $sb, $x, $y, $w, $h);
        }
    }

    private function line(float $x1, float $y1, float $x2, float $y2, array $rgb = [0.7, 0.7, 0.7], float $lineWidth = 0.5): void
    {
        $r = $rgb[0];
        $g = $rgb[1];
        $b = $rgb[2];
        $this->currentStream .= sprintf("%0.2f w\n%0.2f %0.2f %0.2f RG\n%0.2f %0.2f m %0.2f %0.2f l S\n", $lineWidth, $r, $g, $b, $x1, $y1, $x2, $y2);
    }

    private function sanitizeText(string $text): string
    {
        $replacements = [
            '·' => '-',
            '•' => '-',
            '—' => '-',
            '–' => '-',
            '“' => '"',
            '”' => '"',
            '‘' => "'",
            '’' => "'",
            '…' => '...',
        ];
        $text = Str::ascii(strtr($text, $replacements));

        return preg_replace('/[^\x20-\x7E]/', '', $text);
    }

    private function render(): string
    {
        if ($this->currentStream !== '') {
            $this->pages[] = $this->currentStream;
            $this->currentStream = '';
        }

        $total = count($this->pages);
        $w = $this->pageW;
        $h = $this->pageH;

        // Tambahkan nomor halaman di footer setiap halaman
        for ($i = 0; $i < $total; $i++) {
            $pageNo = $i + 1;
            $footerText = sprintf('Si-BankSampah  Halaman %d dari %d', $pageNo, $total);
            $footerStream = sprintf(
                "0.50 0.55 0.60 rg\nBT /F1 7.50 Tf %0.2f %0.2f Td (%s) Tj ET\n",
                $this->pageW - $this->mRight - 140,
                20.0,
                str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $footerText)
            );
            $this->pages[$i] .= $footerStream;
        }

        $out = "%PDF-1.4\n";
        $offsets = [];

        // Obj 1: Catalog
        $offsets[1] = strlen($out);
        $out .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";

        // Kids array
        $kids = [];
        for ($i = 0; $i < $total; $i++) {
            $pageObjId = 6 + ($i * 2);
            $kids[] = "$pageObjId 0 R";
        }

        // Obj 2: Pages
        $offsets[2] = strlen($out);
        $out .= "2 0 obj\n<< /Type /Pages /Kids [".implode(' ', $kids)."] /Count $total >>\nendobj\n";

        // Obj 3, 4, 5: Fonts
        $offsets[3] = strlen($out);
        $out .= "3 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";

        $offsets[4] = strlen($out);
        $out .= "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n";

        $offsets[5] = strlen($out);
        $out .= "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique >>\nendobj\n";

        // Page and Content objects
        for ($i = 0; $i < $total; $i++) {
            $pageObjId = 6 + ($i * 2);
            $contentObjId = $pageObjId + 1;

            $content = $this->pages[$i];
            $len = strlen($content);

            $offsets[$pageObjId] = strlen($out);
            $out .= "$pageObjId 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $w $h] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents $contentObjId 0 R >>\nendobj\n";

            $offsets[$contentObjId] = strlen($out);
            $out .= "$contentObjId 0 obj\n<< /Length $len >>\nstream\n".$content."endstream\nendobj\n";
        }

        $totalObjs = 5 + ($total * 2);
        $startxref = strlen($out);
        $out .= "xref\n0 ".($totalObjs + 1)."\n";
        $out .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $totalObjs; $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $out .= "trailer\n<< /Size ".($totalObjs + 1)." /Root 1 0 R >>\n";
        $out .= "startxref\n$startxref\n%%EOF";

        return $out;
    }
}
