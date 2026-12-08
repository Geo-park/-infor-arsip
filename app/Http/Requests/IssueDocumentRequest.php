<?php

namespace App\Http\Requests;

use App\Enums\DocumentType;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Str;

class IssueDocumentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Prepare data for validation, including Idempotency-Key validation.
     */
    protected function prepareForValidation(): void
    {
        $idempotencyKey = $this->header('Idempotency-Key');

        if (blank($idempotencyKey) || !Str::isUuid($idempotencyKey)) {
            throw new HttpResponseException(response()->json([
                'error' => 'ERR_BAD_REQUEST',
                'message' => 'Header Idempotency-Key (UUIDv4) wajib disertakan dan harus berupa UUID yang valid.',
            ], 400));
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $maxSizeKb = (int) config('infor_arsip.max_pdf_size_kb', 10240);

        return [
            'file' => ['required', 'file', 'mimes:pdf', "max:{$maxSizeKb}"],
            'source_document_id' => ['required', 'string', 'max:100'],
            'approval_ref' => ['required', 'string', 'max:100'],
            'preliminary_pdf_hash' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
            'document_number' => ['required', 'string', 'max:100'],
            'document_type' => ['required', 'string', 'in:' . DocumentType::SURAT_MAGANG->value],
            'applicant_name' => ['required', 'string', 'max:255'],
            'applicant_reference' => ['nullable', 'string', 'max:100'],
            'approver_name' => ['required', 'string', 'max:255'],
            'approver_title' => ['required', 'string', 'max:255'],
            'organization' => ['required', 'string', 'max:255'],
            'department' => ['required', 'string', 'max:255'],
            'approved_at' => ['required', 'date'],
        ];
    }

    /**
     * Handle a failed validation attempt.
     */
    protected function failedValidation(Validator $validator): void
    {
        $errors = $validator->errors();

        if ($errors->has('document_type')) {
            throw new HttpResponseException(response()->json([
                'error' => 'ERR_INVALID_DOCUMENT_TYPE',
                'message' => 'Hanya jenis dokumen surat_magang yang didukung.',
            ], 422));
        }

        if ($errors->has('file')) {
            $fileError = $errors->first('file');
            $code = str_contains($fileError, 'kilobytes') || str_contains($fileError, 'besar')
                ? 'ERR_FILE_TOO_LARGE'
                : 'ERR_INVALID_PDF';

            throw new HttpResponseException(response()->json([
                'error' => $code,
                'message' => $fileError,
            ], 422));
        }

        throw new HttpResponseException(response()->json([
            'error' => 'ERR_VALIDATION_FAILED',
            'message' => $errors->first(),
            'errors' => $errors->messages(),
        ], 422));
    }
}
