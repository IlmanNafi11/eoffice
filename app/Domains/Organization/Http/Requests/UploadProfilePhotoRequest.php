<?php

namespace App\Domains\Organization\Http\Requests;

use App\Support\Pdf\PdfImage;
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
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
                function ($attribute, $value, $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }

                    $info = @getimagesize($value->getRealPath());

                    // `getimagesize()` can return a header-only array
                    // (signature + IHDR, no IDAT) for truncated images.
                    // Without complete offsets the dimension checks below
                    // silently pass and GD later throws → 500. Reject here.
                    if (
                        ! is_array($info)
                        || ! isset($info[0], $info[1], $info['mime'])
                        || ! is_int($info[0]) || ! is_int($info[1])
                        || $info[0] < 1 || $info[1] < 1
                    ) {
                        $fail('Format foto profil tidak didukung.');

                        return;
                    }

                    if (($info[0] * $info[1]) > PdfImage::maxDecodedPixels()) {
                        $fail('Gambar terlalu besar untuk diproses.');

                        return;
                    }

                    if ($info[0] > 2000 || $info[1] > 2000) {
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
