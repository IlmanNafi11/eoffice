<?php

namespace App\Domains\Organization\Http\Requests;

use App\Support\Pdf\PdfImage;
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
                'required',
                'image',
                'mimes:png,jpg,jpeg',
                'max:2048',
                function ($attribute, $value, $fail): void {
                    // Mirror the photo path: reject declared pixel bombs and
                    // truncated byte streams before the service hands bytes
                    // to Intervention Image (ship review #41, M-Sec). The
                    // service maps residual decode failures to 422 as a
                    // second line, but a hostile header must never reach it.
                    if (! $value instanceof UploadedFile) {
                        return;
                    }

                    $info = @getimagesize($value->getRealPath());

                    if (
                        is_array($info)
                        && isset($info[0], $info[1])
                        && is_int($info[0]) && is_int($info[1])
                        && ($info[0] * $info[1]) > PdfImage::maxDecodedPixels()
                    ) {
                        $fail('Gambar terlalu besar untuk diproses.');

                        return;
                    }

                    if (! ImageStructure::isComplete((string) file_get_contents($value->getRealPath()))) {
                        $fail('Format tanda tangan tidak didukung.');

                        return;
                    }

                    if (
                        ! is_array($info)
                        || ! isset($info[0], $info[1], $info['mime'])
                        || ! is_int($info[0]) || ! is_int($info[1])
                        || $info[0] < 1 || $info[1] < 1
                    ) {
                        $fail('Format tanda tangan tidak didukung.');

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
            'signature.required' => 'File tanda tangan wajib diunggah.',
            'signature.image' => 'File harus berupa gambar.',
            'signature.mimes' => 'Format file harus PNG, JPG, atau JPEG.',
            'signature.max' => 'Ukuran file maksimal 2MB.',
        ];
    }
}
