<?php

namespace App\Services;

use RuntimeException;
use setasign\Fpdi\Fpdi;

class PdfStampingService
{
    /**
     * Stempel QR Code ke berkas PDF awal pada area tanda tangan Kaprodi.
     *
     * @param string $sourcePdfPath Path biner PDF awal (preliminary draft)
     * @param string $qrPngBinary Biner gambar QR Code (format PNG)
     * @param float $x Koordinat X (mm)
     * @param float $y Koordinat Y (mm)
     * @param float $w Lebar QR Code (mm)
     * @param float $h Tinggi QR Code (mm)
     * @return string Biner dokumen PDF final bertanda tangan QR resmi
     */
    public function stampQr(
        string $sourcePdfPath,
        string $qrPngBinary,
        float $x = 144.0,
        float $y = 210.0,
        float $w = 26.0,
        float $h = 26.0
    ): string {
        if (!file_exists($sourcePdfPath)) {
            throw new RuntimeException("Berkas sumber PDF awal tidak ditemukan pada: {$sourcePdfPath}");
        }

        $tempQrPath = tempnam(sys_get_temp_dir(), 'ia_qr_');
        file_put_contents($tempQrPath, $qrPngBinary);

        try {
            $pdf = new class extends Fpdi {
                public function signatureArea(int $page): ?array
                {
                    $links = $this->getPdfReader($this->currentReaderId)->getPage($page)->getExternalLinks();
                    foreach ($links as $link) {
                        if ($link['uri'] === 'https://lintas.invalid/pdf/kaprodi-signature') {
                            $rect = $link['rect'];
                            return [
                                $rect->getLlx() / $this->k,
                                $this->GetPageHeight() - $rect->getUry() / $this->k,
                                min($rect->getWidth(), $rect->getHeight()) / $this->k,
                            ];
                        }
                    }

                    return null;
                }
            };
            $pageCount = $pdf->setSourceFile($sourcePdfPath);

            $stamped = false;
            for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                $templateId = $pdf->importPage($pageNo);
                $size = $pdf->getTemplateSize($templateId);

                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($templateId);

                $area = $pdf->signatureArea($pageNo);
                if ($area !== null) {
                    [$left, $top, $size] = $area;
                    $pdf->Image($tempQrPath, $left, $top, $size, $size, 'PNG');
                    $stamped = true;
                } elseif ($pageNo === $pageCount && !$stamped) {
                    // Kompatibilitas untuk PDF awal yang dibuat sebelum penanda tersedia.
                    $pdf->Image($tempQrPath, $x, $y, $w, $h, 'PNG');
                }
            }

            return $pdf->Output('S');
        } finally {
            if (file_exists($tempQrPath)) {
                @unlink($tempQrPath);
            }
        }
    }
}
