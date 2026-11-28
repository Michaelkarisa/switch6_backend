<?php

namespace App\Services;

use App\Models\Referee;

class RefereeService
{
    public function __construct(private AuditLogService $audit, private ImageStorageService $images) {}

    public function list(?string $search = null)
    {
        return Referee::query()
            ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%"))
            ->orderBy('name')
            ->get();
    }

    public function create(array $data, array $files = []): Referee
    {
        $data = $this->images->apply($data, $files, ['profile_image' => 'profile_url'], 'referees');
        $data['slug'] = $this->slug($data);
        $referee = Referee::create($data);
        $this->audit->log('created', 'referees', 'Referee created', ['referee_id' => $referee->id], $referee);
        return $referee;
    }

    private function slug(array $data): string
    {
        return \Illuminate\Support\Str::slug($data['name']) . '-' . strtolower(\Illuminate\Support\Str::random(5));
    }

    public function delete(Referee $referee): void
    {
        $id = $referee->id;
        $referee->delete();
        $this->audit->log('deleted', 'referees', 'Referee deleted', ['referee_id' => $id]);
    }
}
