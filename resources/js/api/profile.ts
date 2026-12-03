/**
 * Modul API profile (frontend-phase1).
 * GET/PUT /profile memakai `UserResource` yang sama dengan auth (ProfileData = AuthUser).
 * Upload signature memakai FormData — axios menyetel header multipart otomatis;
 * jangan set `Content-Type` manual (perlu boundary yang dibuat browser).
 */

import { api, httpClient, Messaged, requireData } from "@/api/client";
import type { ProfileData, UpdateProfileRequest } from "@/api/types";

/** `#/components/schemas/SignatureUploadResponse` */
export interface SignatureUploadResponse {
  signature_url: string;
}

/**
 * `#/components/schemas/ProfilePhotoUploadResponse` (data).
 * `photo_url` selalu URL absolute dari server (baseURL axios `/api` sudah
 * dihapus), bukan path relatif.
 */
export interface ProfilePhotoUploadResponse {
  photo_url: string;
}

/** POST /profile/photo — FormData multipart opsional; backend memvalidasi foto. */
export async function uploadProfilePhoto(photo: FormData): Promise<Messaged<ProfilePhotoUploadResponse>> {
  const res = await api.postForm<ProfilePhotoUploadResponse>("/profile/photo", photo);
  return { ...requireData(res.data, "profile/photo"), message: res.message ?? "" };
}

/**
 * DELETE /profile/photo — idempoten. Backend selalu mengembalikan
 * `{ photo_url: null }` (bukan `data: null`) meski foto sudah terhapus.
 */
export async function deleteProfilePhoto(): Promise<Messaged<{ photo_url: null }>> {
  const res = await api.del<{ photo_url: null }>("/profile/photo");
  return { ...requireData(res.data, "profile/photo"), message: res.message ?? "" };
}

/** PUT /profile — field opsional; `null` untuk mengosongkan. */
export async function updateProfile(input: UpdateProfileRequest): Promise<Messaged<ProfileData>> {
  const res = await api.put<ProfileData>("/profile", input);
  return { ...requireData(res.data, "profile"), message: res.message ?? "" };
}

/** POST /profile/signature — PNG/JPG/JPEG, max 2MB / 2000x2000px (divalidasi backend). */
export async function uploadSignature(signature: FormData): Promise<Messaged<SignatureUploadResponse>> {
  const res = await api.postForm<SignatureUploadResponse>("/profile/signature", signature);
  return { ...requireData(res.data, "profile/signature"), message: res.message ?? "" };
}

/**
 * DELETE /profile/signature — idempoten. Backend selalu mengembalikan
 * `{ signature_url: null }` (bukan `data: null`) meski tanda tangan sudah terhapus.
 */
export async function deleteSignature(): Promise<Messaged<{ signature_url: null }>> {
  const res = await api.del<{ signature_url: null }>("/profile/signature");
  return { ...requireData(res.data, "profile/signature"), message: res.message ?? "" };
}

/**
 * Ambil bytes tanda tangan lewat client ber-otorisasi, lalu jadikan object URL.
 *
 * `signature_url` menunjuk `/api/signatures/{user}` yang wajib bearer token.
 * `<img src={signature_url}>` TIDAK membawa header `Authorization`, jadi
 * permintaan itu dijawab 401 dan preview tampil kosong. Karena itu bytes diambil
 * lewat axios (interceptor menempelkan token), bukan dengan mengandalkan
 * elemen gambar.
 */
export async function fetchSignatureObjectUrl(url: string): Promise<string> {
  const res = await httpClient.get<Blob>(url, { responseType: "blob" });
  return URL.createObjectURL(res.data);
}
