<?php

namespace App\Domains\Organization\Http\Requests;

use App\Support\ProfilePhoto\ImageStructure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class UploadSignatureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'signature' => [
                // `bail` before every other rule: the pre-decode guard reads
                // the whole upload again, and its message on top of the size
                // one only buries the single thing the user must fix (ship
                // review #44 Low).
                'bail',
                'required',
                'image',
                'mimes:png,jpg,jpeg',
                'max:2048',
                function ($attribute, $value, $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }

                    // Shared pre-decode guard (ship review #41, M-Sec): a
                    // hostile header or truncated stream must never reach
                    // Intervention Image. The service maps residual decode
                    // failures to 422 as a second line.
                    $guard = ImageStructure::preDecodeGuard($value->getRealPath());

                    if (is_string($guard)) {
                        $fail($guard === 'too-large'
                            ? 'Gambar terlalu besar untuk diproses.'
                            : 'Format tanda tangan tidak didukung.');

                        return;
                    }

                    if ($guard[0] > 2000 || $guard[1] > 2000) {
                        $fail('Dimensi gambar maksimal 2000x2000 pixel.');
                    }
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'signature.required' => 'File tanda tangan wajib diunggah.',
            'signature.image' => 'File harus berupa gambar.',
            'signature.mimes' => 'Format file harus PNG, JPG, atau JPEG.',
            'signature.max' => 'Ukuran file maksimal 2MB.',
        ];
    }
}
