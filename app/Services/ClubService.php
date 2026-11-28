<?php

namespace App\Services;

use App\Models\Club;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class ClubService
{
    private const CACHE_KEY = 'clubs:list';
    private const CACHE_TTL = 600;

    public function __construct(private AuditLogService $audit, private ImageStorageService $images) {}

    public function list(?string $search = null)
    {
        if ($search === null) {
            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn () =>
                Club::with(['players', 'managers'])->orderBy('name')->get()
            );
        }

        return Club::with(['players', 'managers'])
            ->where('name', 'like', "%{$search}%")
            ->orderBy('name')
            ->get();
    }

    /** @param array<string,mixed> $files uploaded files, e.g. ['logo' => UploadedFile] */
    public function create(array $data, array $files = []): Club
    {
        $data = $this->images->apply($data, $files, ['logo' => 'logo_url'], 'clubs');
        $club = Club::create([...$data, 'slug' => $this->slug($data)]);
        $this->audit->log('created', 'clubs', 'Club created', ['club_id' => $club->id], $club);
        Cache::forget(self::CACHE_KEY);
        return $club;
    }

    private function slug(array $data): string
    {
        return \Illuminate\Support\Str::slug($data['name'] . ' ' . ($data['city'] ?? '')) . '-' . strtolower(\Illuminate\Support\Str::random(5));
    }

    /** Lightweight name search used by pickers and transfers. */
    public function lookup(string $term, int $limit = 15)
    {
        $term = trim($term);

        return Club::query()
            ->when($term !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', "%{$term}%")->orWhere('display_name', 'like', "%{$term}%")))
            ->orderBy('name')->limit($limit)
            ->get(['id', 'name', 'display_name', 'city', 'logo_url']);
    }
    public function findByIdentifier(string $identifier): ?Club
    {
        return Club::with(['players', 'managers'])
            ->where('id', $identifier)
            ->orWhere('name', $identifier)
            ->first();
    }

    public function delete(Club $club, \App\Models\User $user): void
    {
        if (! $user->isAnyAdmin() && $club->author_id !== $user->id) {
            abort(response()->json(['success' => false, 'message' => 'You can only delete clubs you own', 'data' => null], 403));
        }

        $id = $club->id;
        $club->delete();
        $this->audit->log('deleted', 'clubs', 'Club deleted', ['club_id' => $id]);
        Cache::forget(self::CACHE_KEY);
    }
}
