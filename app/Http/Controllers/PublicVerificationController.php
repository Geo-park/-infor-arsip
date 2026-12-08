<?php

namespace App\Http\Controllers;

use App\Models\Document;
use Illuminate\Http\Request;

class PublicVerificationController extends Controller
{
    /**
     * PUB-01: Verifikasi publik keabsahan dokumen via pemindaian QR Code.
     * Endpoint: GET /v/{token}
     */
    public function verify(Request $request, string $token)
    {
        // Validasi format token (harus 64 karakter hex)
        if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
            return response()->view('verification.invalid', [], 404);
        }

        $tokenHash = hash('sha256', $token);

        $document = Document::with(['documentApproval', 'application'])
            ->where('verification_token_hash', $tokenHash)
            ->first();

        if (!$document) {
            return response()->view('verification.invalid', [], 404);
        }

        return view('verification.show', compact('document'));
    }
}
