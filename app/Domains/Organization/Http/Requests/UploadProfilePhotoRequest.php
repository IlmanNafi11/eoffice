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

                    $info = @getimagesizefromstring((string) file_get_contents($value->getRealPath()));

                    if (! is_array($info)) {
                        return;
                    }

                    if (($info[0] * $info[1]) > PdfImage::maxDecodedPixels()) {
                        $fail('Gambar terlalu besar untuk diproses.');

                        return;
                    }

                    if ($info[0] > 2000 || $info[1] > 2000) {
                        $fail('Dimensi gambar maksimal 2000x2000 pixel.');

                        return;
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
