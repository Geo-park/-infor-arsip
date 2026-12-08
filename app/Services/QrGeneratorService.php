<?php

namespace App\Services;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

class QrGeneratorService
{
    /**
     * Menghasilkan biner gambar PNG dari QR Code.
     *
     * @param string $data Teks atau URL yang akan dikodekan ke dalam QR Code
     * @param int $scale Skala piksel per modul (default: 6)
     * @return string Biner gambar PNG
     */
    public function renderPng(string $data, int $scale = 6): string
    {
        $options = new QROptions([

            'outputInterface' => QRGdImagePNG::class,
            'eccLevel'    => EccLevel::M,
            'scale'       => $scale,
            'outputBase64' => false,
        ]);

        return (new QRCode($options))->render($data);
    }
}

