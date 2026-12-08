<?php

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class DocumentStorageService
{
    /**
     * Get the private disk instance.
     */
    public function disk()
    {
        return Storage::disk('private');
    }

    /**
     * Resolve the absolute path of a relative path within private storage.
     * Prevents directory traversal attacks.
     */
    public function getAbsolutePath(string $relativePath): string
    {
        // Sanitize path against directory traversal
        if (str_contains($relativePath, '..') || str_contains($relativePath, "\0")) {
            throw new InvalidArgumentException('Akses jalur berkas tidak valid: manipulasi path terdeteksi.');
        }

        $basePath = realpath(storage_path('app/private'));
        if ($basePath === false) {
            $basePath = storage_path('app/private');
        }

        $fullPath = storage_path('app/private/' . ltrim($relativePath, '/\\'));

        return $fullPath;
    }

    /**
     * Generate safe relative staging path for an issuance attempt.
     */
    public function getStagingPath(string $attemptId): string
    {
        $safeId = preg_replace('/[^a-zA-Z0-9_\-]/', '', $attemptId);
        return "staging/{$safeId}.pdf";
    }

    /**
     * Generate safe relative final path for an issued document.
     */
    public function getFinalDocumentPath(string $documentId): string
    {
        $safeId = preg_replace('/[^a-zA-Z0-9_\-]/', '', $documentId);
        return "documents/final/{$safeId}.pdf";
    }

    /**
     * Store temporary preliminary PDF into staging.
     */
    public function storeStagingPdf(string $attemptId, string $binaryContents): string
    {
        $path = $this->getStagingPath($attemptId);
        $this->disk()->put($path, $binaryContents);

        return $path;
    }

    /**
     * Store official final PDF into persistent private documents storage.
     */
    public function storeFinalPdf(string $documentId, string $binaryContents): string
    {
        $path = $this->getFinalDocumentPath($documentId);
        $this->disk()->put($path, $binaryContents);

        return $path;
    }

    /**
     * Delete temporary staging file.
     */
    public function deleteStagingPdf(string $attemptId): bool
    {
        $path = $this->getStagingPath($attemptId);
        if ($this->disk()->exists($path)) {
            return $this->disk()->delete($path);
        }

        return false;
    }

    /**
     * Check if a file exists in private storage.
     */
    public function exists(string $relativePath): bool
    {
        return $this->disk()->exists($relativePath);
    }

    /**
     * Calculate SHA-256 hash of a file in private storage.
     */
    public function calculateSha256(string $relativePath): string
    {
        $absolutePath = $this->getAbsolutePath($relativePath);
        if (!file_exists($absolutePath)) {
            throw new DomainException("Berkas fisik tidak ditemukan di private storage: {$relativePath}");
        }

        return hash_file('sha256', $absolutePath);
    }
}
