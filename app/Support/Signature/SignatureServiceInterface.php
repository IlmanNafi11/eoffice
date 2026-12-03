<?php

namespace App\Support\Signature;

interface SignatureServiceInterface
{
    /**
     * Normalize an uploaded signature image: trim whitespace,
     * apply alpha threshold to reduce noise, resize to template dimensions.
     *
     * @param  string  $sourcePath  Temporary upload path
     * @param  int  $userId  User ID for output filename
     * @return string Relative storage path, unique per upload
     *                (`signatures/{userId}-{uniqid}.png` since ship review
     *                #40). The name changes on every upload — callers must
     *                persist the returned value and never derive it from
     *                the user id.
     */
    public function normalize(string $sourcePath, int $userId): string;
}
