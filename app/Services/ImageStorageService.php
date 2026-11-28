<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Anything that used to ask for a URL (logos, profile photos) now takes an uploaded image. Files go to the
 * public disk under a folder per kind; the model keeps the resulting URL in its existing *_url column, so
 * nothing that reads those columns changes.
 */
class ImageStorageService
{
    /** Validation rule shared by every image upload field (5 MB). */
    public const RULE = ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'];

    public function store(UploadedFile $file, string $folder): string
    {
        return Storage::disk('public')->url($file->store($folder, 'public'));
    }

    /** Delete a file we stored earlier. URLs pointing anywhere else (seed data, old links) are left alone. */
    public function delete(?string $url): void
    {
        if (! $url) {
            return;
        }

        $base = rtrim(Storage::disk('public')->url(''), '/');
        if (str_starts_with($url, $base)) {
            Storage::disk('public')->delete(ltrim(substr($url, strlen($base)), '/'));
        }
    }

    /**
     * Turn uploaded files into column values.
     *
     * @param  array<string,mixed>  $data   validated input
     * @param  array<string,mixed>  $files  $request->allFiles()
     * @param  array<string,string> $map    upload field => column, e.g. ['logo' => 'logo_url']
     * @return array<string,mixed>          $data with the columns set (client-sent URL strings are ignored)
     */
    public function apply(array $data, array $files, array $map, string $folder, ?Model $existing = null): array
    {
        foreach ($map as $field => $column) {
            unset($data[$column]);                       // a client can no longer type a URL in
            $remove = ! empty($data["remove_{$field}"]);
            unset($data["remove_{$field}"], $data[$field]);

            $file = $files[$field] ?? null;

            if ($file instanceof UploadedFile) {
                $this->delete($existing?->{$column});
                $data[$column] = $this->store($file, $folder);
            } elseif ($remove) {
                $this->delete($existing?->{$column});
                $data[$column] = null;
            }
        }

        return $data;
    }
}
