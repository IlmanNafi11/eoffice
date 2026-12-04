<?php

namespace App\Domains\Organization\Http\Requests;

use App\Support\ProfilePhoto\ImageStructure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class UploadProfilePhotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'photo' => [
                // `bail` before every other rule: the pre-decode guard reads
                // the whole upload again, and its message on top of the size
                // one only buries the single thing the user must fix (ship
                // review #44 Low). The size/dimension rules still run first,
                // so an oversized file never reaches the custom rule.
                'bail',
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
                function ($attribute, $value, $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }

                    // Shared pre-decode guard (declared pixel bombs and
                    // truncated streams, #26/#30) — one predicate for every
                    // upload path so the copies cannot drift apart.
                    $guard = ImageStructure::preDecodeGuard($value->getRealPath());

                    if (is_string($guard)) {
                        $fail($guard === 'too-large'
                            ? 'Gambar terlalu besar untuk diproses.'
                            : 'Format foto profil tidak didukung.');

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
            'photo.required' => 'File foto profil wajib diunggah.',
            'photo.image' => 'File harus berupa gambar.',
            'photo.mimes' => 'Format foto profil harus JPG, JPEG, PNG, atau WebP.',
            'photo.max' => 'Ukuran file maksimal 2MB.',
        ];
    }
}
